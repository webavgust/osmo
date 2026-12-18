<?php
/*
 * Сравнение старого и нового способа записи таблицы зеркала Битрикс24 (patch v54).
 *
 * Только отдельный тестовый MySQL (root без пароля), рабочие базы не трогает. В базу src на нём
 * заранее заливается копия avgbitrix. Дамп собирается из src в формате SyncService::generateQuery(),
 * пишется старым способом в old_{таблица} и новым в new_{таблица}, результаты сравниваются построчно.
 *
 *   php patches/patch-v54/tools/compare.php 33999 crm_deal           — данные как есть
 *   php patches/patch-v54/tools/compare.php 33999 crm_deal --nasty   — плюс строки со спецсимволами
 */
$root = dirname(__DIR__, 3);
require $root . '/vendor/autoload.php';
$app = require_once $root . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Modules\Bitrix\Sync\Services\SyncWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

[, $port, $table] = $argv;
$nasty = in_array('--nasty', $argv, true);

$use = function (string $database) use ($port) {
    config(['database.connections.bitrix' => array_merge(config('database.connections.bitrix'), [
        'host' => '127.0.0.1', 'port' => $port, 'username' => 'root', 'password' => '', 'database' => $database,
    ])]);
    DB::purge('bitrix');
    return DB::connection('bitrix');
};

/** Старый ApiSyncController::refresh() до v54, без изменений в логике */
$old = function (string $table, string $query) {
    $query = Str::replace('\n', '', $query);
    $query = Str::replace('complete_dump', '', $query);
    $arQueries = collect(explode(");", $query))->map(fn($query) => trim($query));
    DB::connection('bitrix')->table($table)->truncate();
    $arQueries->each(function ($query) {
        if (!$query) return;
        DB::connection('bitrix')->insert($query . ');');
    });
};

// дамп из src: числа без кавычек, NULL, остальное в двойных кавычках, " → апостроф, JSON пропущен
$src = $use('src');
$columns = array_values(array_filter($src->select("SHOW COLUMNS FROM `{$table}`"), fn($c) => $c->Type !== 'json'));
$names = array_map(fn($c) => $c->Field, $columns);
$make = fn(array $values) => "INSERT INTO {$table} (" . implode(', ', $names) . ') VALUES (' . implode(', ', $values) . ');';

$lines = [];
foreach ($src->table($table)->get() as $row) {
    $lines[] = $make(array_map(function ($c) use ($row) {
        $value = $row->{$c->Field};
        if ($value === null) return 'NULL';
        if (preg_match('/^(double|float)/', $c->Type)) return json_encode((float) $value, JSON_PRESERVE_ZERO_FRACTION);
        if (preg_match('/int|decimal/', $c->Type)) return (string) $value;
        return '"' . str_replace('"', "'", $value) . '"';
    }, $columns));
}

if ($nasty) {
    $text = array_key_last(array_filter($columns, fn($c) => preg_match('/text|varchar/', $c->Type)));
    $cases = ['буквальный \n внутри', 'C:\temp\new', 'процент \% и \_', "перевод\nстроки", "ООО 'Ромашка'", 'complete_dump внутри'];
    foreach ($cases as $i => $case) {
        $values = array_fill(0, count($columns), 'NULL');
        $values[0] = 990000001 + $i;
        $values[$text] = '"' . $case . '"';
        $lines[] = $make($values);
    }
}
$dump = "complete_dump\n" . implode('\n', $lines);

$result = [];
foreach (['old', 'new'] as $way) {
    $db = $use('src');
    $db->statement("DROP DATABASE IF EXISTS `{$way}_{$table}`");
    $db->statement("CREATE DATABASE `{$way}_{$table}`");
    $db->statement("CREATE TABLE `{$way}_{$table}`.`{$table}` LIKE src.`{$table}`");
    $db = $use("{$way}_{$table}");

    $started = microtime(true);
    $way === 'old' ? $old($table, $dump) : (new SyncWriter())->replace($table, $dump);
    $time = microtime(true) - $started;

    $key = $names[0];
    $result[$way] = $db->table($table)->get()->keyBy($key)->map(fn($row) => (array) $row)->all();
    printf("%s %s: %d строк, %.2f с\n", $table, $way, count($result[$way]), $time);
}

$different = 0;
foreach ($result['old'] + $result['new'] as $id => $unused) {
    foreach (array_keys($unused) as $column) {
        $a = $result['old'][$id][$column] ?? null;
        $b = $result['new'][$id][$column] ?? null;
        if ($a !== $b) {
            $different++;
            if ($different <= 20) echo "  {$id}.{$column}: старый " . json_encode($a, 256) . ' → новый ' . json_encode($b, 256) . "\n";
        }
    }
}
printf("%s: расхождений %d, строк поровну: %s\n", $table, $different, count($result['old']) === count($result['new']) ? 'да' : 'НЕТ');
