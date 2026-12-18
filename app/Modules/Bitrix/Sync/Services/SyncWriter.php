<?php

namespace App\Modules\Bitrix\Sync\Services;

use App\Modules\Bitrix\Sync\Exceptions\SyncConfirmException;
use App\Modules\Bitrix\Sync\Exceptions\SyncException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Замена содержимого таблицы зеркала Битрикс24 данными из дампа (patch v54).
 *
 * Дамп сначала разбирается целиком, потом пишется одной транзакцией: до её конца портал
 * видит прежние данные, при любой ошибке или обрыве они остаются.
 */
class SyncWriter
{
    /** Строк в одном INSERT */
    private const CHUNK = 200;

    /** Предел параметров в одном запросе MySQL — 65535 */
    private const MAX_BINDINGS = 60000;

    /** Доля от текущего числа строк, ниже которой просим подтверждение */
    private const MIN_SHARE = 0.9;

    /**
     * Таблицы зеркала, которые можно обновлять
     *
     * @return string[]
     */
    public static function tables(): array
    {
        return array_map(
            fn($table) => (string) array_values((array) $table)[0],
            DB::connection('bitrix')->select('SHOW TABLES')
        );
    }

    /**
     * Заменить данные таблицы
     *
     * @param string $table
     * @param string $dump вставленный текст
     * @param bool $confirmed пользователь подтвердил, что строк станет меньше
     * @return int число записей в таблице
     * @throws SyncException отказ, данные не тронуты
     */
    public function replace(string $table, string $dump, bool $confirmed = false): int
    {
        if (!in_array($table, self::tables(), true)) {
            throw new SyncException("Таблицы «{$table}» нет в базе Битрикс24");
        }

        $connection = DB::connection('bitrix');
        ['columns' => $columns, 'rows' => $rows] = (new SyncDumpParser())
            ->parse($dump, $table, $this->columns($connection, $table));

        return $this->locked($connection, $table, function () use ($connection, $table, $columns, $rows, $confirmed) {
            $current = $connection->table($table)->count();
            if (!$confirmed && count($rows) < $current * self::MIN_SHARE) {
                throw new SyncConfirmException($current, count($rows));
            }

            try {
                return $connection->transaction(function () use ($connection, $table, $columns, $rows) {
                    // не TRUNCATE: он завершает транзакцию, и откатить его нельзя
                    $connection->table($table)->delete();

                    $size = max(1, min(self::CHUNK, intdiv(self::MAX_BINDINGS, count($columns))));
                    foreach (array_chunk($rows, $size) as $chunk) {
                        $this->insert($connection, $table, $columns, $chunk);
                    }

                    return $connection->table($table)->count();
                });
            } catch (QueryException $e) {
                // без текста запроса: в нём все вставленные данные
                $reason = $e->getPrevious()?->getMessage() ?? 'ошибка базы данных';
                logger()->error("Синхронизация {$table}: {$reason}");

                throw new SyncException("База не приняла данные, прежние остались на месте. Причина: {$reason}");
            }
        });
    }

    /**
     * Выполнить под блокировкой таблицы. Блокировка держится на соединении с MySQL:
     * если запрос оборвётся, она снимется сама
     *
     * @param Connection $connection
     * @param string $table
     * @param \Closure $callback
     * @return int
     * @throws SyncException
     */
    private function locked(Connection $connection, string $table, \Closure $callback): int
    {
        $name = 'bitrix_sync:' . $table;

        // именно записывающее соединение: блокировка и транзакция — в одной сессии
        $lock = $connection->selectOne('SELECT GET_LOCK(?, 0) AS locked', [$name], false);
        if ((int) $lock->locked !== 1) {
            throw new SyncException("Таблица «{$table}» уже синхронизируется. Дождитесь окончания и повторите");
        }

        try {
            return $callback();
        } finally {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$name], false);
        }
    }

    /**
     * Вставить пачку строк одним INSERT
     *
     * @param Connection $connection
     * @param string $table
     * @param string[] $columns
     * @param array $rows
     */
    private function insert(Connection $connection, string $table, array $columns, array $rows): void
    {
        $bindings = [];
        $values = [];

        foreach ($rows as $row) {
            $marks = [];
            foreach ($row as $value) {
                if ($value instanceof SyncNumber) {
                    $marks[] = $value->literal;
                } elseif ($value === null) {
                    $marks[] = 'NULL';
                } else {
                    $marks[] = '?';
                    $bindings[] = $value;
                }
            }
            $values[] = '(' . implode(', ', $marks) . ')';
        }

        $connection->insert(
            "INSERT INTO `{$table}` (`" . implode('`, `', $columns) . '`) VALUES ' . implode(', ', $values),
            $bindings
        );
    }

    /**
     * Колонки таблицы
     *
     * @param Connection $connection
     * @param string $table имя уже сверено со списком таблиц
     * @return array<string, array{nullable: bool}>
     */
    private function columns(Connection $connection, string $table): array
    {
        $columns = [];
        foreach ($connection->select("SHOW COLUMNS FROM `{$table}`") as $column) {
            $columns[$column->Field] = ['nullable' => strtoupper($column->Null) === 'YES'];
        }

        return $columns;
    }
}
