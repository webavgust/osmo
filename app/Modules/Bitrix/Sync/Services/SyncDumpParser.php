<?php

namespace App\Modules\Bitrix\Sync\Services;

use App\Modules\Bitrix\Sync\Exceptions\SyncException;

/**
 * Разбор вставленного дампа Битрикс24 (patch v54).
 *
 * Дамп собирает запрос SyncService::generateQuery(): строки вида
 * INSERT INTO таблица (колонки) VALUES (значения); через буквальные символы \n.
 * Присланный текст как SQL не выполняется: из него достаются только значения.
 *
 * Двойную кавычку внутри текста generateQuery() заменяет на апостроф, а остальное
 * отдаёт как есть. Поэтому текст заканчивается на первой же двойной кавычке, а «);»,
 * «\n» и обратный слэш внутри него — просто данные.
 */
class SyncDumpParser
{
    /** Между запросами: буквальные \n и \r, переводы строк, пробелы */
    private const SEPARATOR = '/\G(?:\\\\[nr]|\s)+/';

    /**
     * Разобрать дамп целиком. Любое отклонение от формата — исключение с текстом для пользователя
     *
     * @param string $dump вставленный текст
     * @param string $table таблица, для которой ждём данные
     * @param array<string, array{nullable: bool}> $columns колонки таблицы: имя => свойства
     * @return array{columns: string[], rows: array<int, array<int, string|int|null|SyncNumber>>}
     * @throws SyncException
     */
    public function parse(string $dump, string $table, array $columns): array
    {
        $dump = preg_replace('/^(?:\xEF\xBB\xBF|\s)*(?:complete_dump)?/', '', $dump);
        $position = $this->skipSeparator($dump, 0);
        $this->assertNotMessage(substr($dump, $position));

        $length = strlen($dump);
        $rowColumns = null;
        $rows = [];

        while ($position < $length) {
            $number = count($rows) + 1;
            $names = $this->readHead($dump, $position, $table, $number);

            if ($rowColumns === null) {
                $this->assertColumns($names, $columns, $table);
                $rowColumns = $names;
            } elseif ($names !== $rowColumns) {
                throw new SyncException("Строка {$number}: набор колонок отличается от первой строки");
            }

            $rows[] = $this->readValues($dump, $position, $rowColumns, $columns, $number);
            $position = $this->skipSeparator($dump, $position);
        }

        return ['columns' => $rowColumns, 'rows' => $rows];
    }

    /**
     * Пустой результат и сообщение самого запроса («не хватает полей на локали: …») — не данные
     *
     * @param string $body
     * @throws SyncException
     */
    private function assertNotMessage(string $body): void
    {
        $body = trim($body);

        if ($body === '' || in_array(mb_strtolower(trim($body, '"')), ['', 'null', 'none'], true)) {
            throw new SyncException('Результат запроса пустой: в нём нет ни одной строки');
        }

        if (preg_match('/^"?(не хватает полей на локали:.*?)"?$/us', $body, $match)) {
            throw new SyncException(mb_substr(trim($match[1]), 0, 1000));
        }
    }

    /**
     * Начало запроса: INSERT INTO таблица (колонки) VALUES (
     *
     * @param string $dump
     * @param int $position сдвигается за открывающую скобку значений
     * @param string $table
     * @param int $number номер строки данных
     * @return string[] имена колонок
     * @throws SyncException
     */
    private function readHead(string $dump, int &$position, string $table, int $number): array
    {
        $pattern = '/\GINSERT\s+INTO\s+`?(\w+)`?\s*\(([\w`,\s]+)\)\s*VALUES\s*\(\s*/i';

        if (!preg_match($pattern, $dump, $match, 0, $position)) {
            throw new SyncException("Строка {$number}: ожидался запрос «INSERT INTO {$table} (…) VALUES (…);», а пришло: "
                . $this->snippet($dump, $position));
        }

        if ($match[1] !== $table) {
            throw new SyncException("Строка {$number}: данные для таблицы «{$match[1]}», а обновляется «{$table}»");
        }

        $position += strlen($match[0]);

        return array_map(fn($name) => trim($name, "` \t\r\n"), explode(',', $match[2]));
    }

    /**
     * Колонки дампа должны быть в таблице и не повторяться; обязательные колонки — присутствовать
     *
     * @param string[] $names
     * @param array<string, array{nullable: bool}> $columns
     * @param string $table
     * @throws SyncException
     */
    private function assertColumns(array $names, array $columns, string $table): void
    {
        $unknown = array_filter($names, fn($name) => !isset($columns[$name]));
        if ($unknown) {
            throw new SyncException("В таблице «{$table}» нет колонок: " . implode(', ', $unknown));
        }

        if (count($names) !== count(array_unique($names))) {
            throw new SyncException('В списке колонок есть повторы');
        }

        $required = array_keys(array_filter($columns, fn($column) => !$column['nullable']));
        $missing = array_diff($required, $names);
        if ($missing) {
            throw new SyncException('В данных нет обязательных колонок: ' . implode(', ', $missing));
        }
    }

    /**
     * Значения одной строки до закрывающей «);» включительно
     *
     * @param string $dump
     * @param int $position сдвигается за точку с запятой
     * @param string[] $names
     * @param array<string, array{nullable: bool}> $columns
     * @param int $number
     * @return array<int, string|null|SyncNumber>
     * @throws SyncException
     */
    private function readValues(string $dump, int &$position, array $names, array $columns, int $number): array
    {
        $values = [];

        while (true) {
            $values[] = $this->readValue($dump, $position, $number);

            if (!preg_match('/\G\s*(,|\)\s*;)\s*/', $dump, $match, 0, $position)) {
                throw new SyncException("Строка {$number}: после значения " . count($values)
                    . ' ожидалась запятая или конец запроса, а пришло: ' . $this->snippet($dump, $position));
            }

            if ($match[1] === ',') {
                $position += strlen($match[0]);
                continue;
            }

            $position += strlen($match[0]);
            break;
        }

        if (count($values) !== count($names)) {
            throw new SyncException("Строка {$number}: колонок " . count($names) . ', а значений ' . count($values));
        }

        foreach ($names as $index => $name) {
            // многострочный INSERT в нестрогом режиме молча подставил бы 0 вместо NULL
            if ($values[$index] === null && !$columns[$name]['nullable']) {
                throw new SyncException("Строка {$number}: пустое значение в обязательной колонке «{$name}»");
            }
        }

        return $values;
    }

    /**
     * Одно значение: текст в двойных кавычках, число или NULL
     *
     * @param string $dump
     * @param int $position
     * @param int $number
     * @return string|null|SyncNumber
     * @throws SyncException
     */
    private function readValue(string $dump, int &$position, int $number): string|null|SyncNumber
    {
        if (($dump[$position] ?? '') === '"') {
            $end = strpos($dump, '"', $position + 1);
            if ($end === false) {
                throw new SyncException("Строка {$number}: текст не закрыт кавычкой — похоже, результат скопирован не полностью");
            }

            $value = substr($dump, $position + 1, $end - $position - 1);
            $position = $end + 1;

            return $value;
        }

        if (preg_match('/\G(?:(NULL)|(-?\d+(?:\.\d+)?(?:E[+-]?\d+)?))(?=[\s,)])/i', $dump, $match, 0, $position)) {
            $position += strlen($match[0]);

            return $match[1] !== '' ? null : new SyncNumber($match[2]);
        }

        throw new SyncException("Строка {$number}: непонятное значение: " . $this->snippet($dump, $position));
    }

    /**
     * Пропустить разделители между запросами
     *
     * @param string $dump
     * @param int $position
     * @return int новая позиция
     */
    private function skipSeparator(string $dump, int $position): int
    {
        return preg_match(self::SEPARATOR, $dump, $match, 0, $position)
            ? $position + strlen($match[0])
            : $position;
    }

    /**
     * Кусочек текста для сообщения об ошибке
     *
     * @param string $dump
     * @param int $position
     * @return string
     */
    private function snippet(string $dump, int $position): string
    {
        $text = trim(mb_strcut($dump, $position, 160, 'UTF-8'));

        return $text === '' ? 'конец текста (похоже, результат скопирован не полностью)' : '«' . mb_substr($text, 0, 60) . '»';
    }
}
