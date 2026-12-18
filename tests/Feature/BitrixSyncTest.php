<?php

namespace Tests\Feature;

use App\Modules\Bitrix\Sync\Exceptions\SyncConfirmException;
use App\Modules\Bitrix\Sync\Exceptions\SyncException;
use App\Modules\Bitrix\Sync\Services\SyncWriter;
use App\Modules\Pub\Constant\ConstantService;
use App\Modules\Pub\User\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Синхронизация с Битрикс24 (patch v54).
 *
 * Таблицы очищаются и пишутся, поэтому нужен отдельный MySQL, рабочая avgbitrix не годится:
 *   BITRIX_TEST_PORT=33999 php vendor/bin/phpunit tests/Feature/BitrixSyncTest.php
 * Вход root без пароля, база bitrix_sync_test создаётся сама. Без переменной тесты пропускаются.
 */
class BitrixSyncTest extends TestCase
{
    use DatabaseTransactions;

    private const DATABASE = 'bitrix_sync_test';

    protected function setUp(): void
    {
        parent::setUp();

        $port = getenv('BITRIX_TEST_PORT');
        if (!$port) {
            $this->markTestSkipped('Нужен отдельный MySQL: BITRIX_TEST_PORT');
        }

        config(['database.connections.bitrix' => array_merge(config('database.connections.bitrix'), [
            'host' => '127.0.0.1', 'port' => $port, 'username' => 'root', 'password' => '', 'database' => null,
        ])]);
        DB::purge('bitrix');
        DB::connection('bitrix')->statement('CREATE DATABASE IF NOT EXISTS ' . self::DATABASE . ' CHARACTER SET utf8mb4');
        config(['database.connections.bitrix.database' => self::DATABASE]);
        DB::purge('bitrix');

        $db = DB::connection('bitrix');
        $db->statement('DROP TABLE IF EXISTS deal, other');
        $db->statement('CREATE TABLE deal (id BIGINT NOT NULL PRIMARY KEY, title VARCHAR(200) NULL, note MEDIUMTEXT NULL,
            amount DOUBLE NULL, created TIMESTAMP NULL, extra JSON NULL) ENGINE=InnoDB');
        $db->statement('CREATE TABLE other (id BIGINT NOT NULL PRIMARY KEY, title VARCHAR(200) NULL) ENGINE=InnoDB');
        $db->insert("INSERT INTO deal (id, title) VALUES (1, 'старая 1'), (2, 'старая 2')");
        $db->insert("INSERT INTO other (id, title) VALUES (7, 'чужая')");
    }

    /** Строка дампа в формате generateQuery() */
    private function row(int $id, string $title = '"т"', string $note = 'NULL', string $amount = 'NULL', string $created = 'NULL'): string
    {
        return "INSERT INTO deal (id, title, note, amount, created) VALUES ({$id}, {$title}, {$note}, {$amount}, {$created});";
    }

    private function replace(string $dump, bool $confirmed = false, string $table = 'deal'): int
    {
        return app(SyncWriter::class)->replace($table, $dump, $confirmed);
    }

    private function assertRefused(string $dump, string $message, string $table = 'deal'): void
    {
        try {
            $this->replace($dump, true, $table);
        } catch (SyncException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertUntouched();

            return;
        }

        $this->fail('Ожидался отказ: ' . $message);
    }

    private function assertUntouched(): void
    {
        $this->assertSame(['старая 1', 'старая 2'], DB::connection('bitrix')->table('deal')->orderBy('id')->pluck('title')->all());
        $this->assertSame(1, DB::connection('bitrix')->table('other')->count());
        $this->assertSame(0, DB::connection('bitrix')->transactionLevel());
    }

    public function test_usual_dump_with_header_numbers_and_null(): void
    {
        $count = $this->replace("complete_dump\n" . $this->row(1, '"А"', '"б"', '1234.5', '"2026-12-18 10:00:00.000"')
            . '\n' . $this->row(2, 'NULL', 'NULL', '-1.0E7') . "\r\n" . $this->row(3, '""', '"NULL"', '0'));

        $rows = DB::connection('bitrix')->table('deal')->orderBy('id')->get();
        $this->assertSame(3, $count);
        $this->assertSame(['А', 'б', 1234.5, '2026-12-18 10:00:00'], [$rows[0]->title, $rows[0]->note, $rows[0]->amount, $rows[0]->created]);
        $this->assertNull($rows[1]->title);
        $this->assertEquals(-10000000, $rows[1]->amount);
        $this->assertSame(['', 'NULL'], [$rows[2]->title, $rows[2]->note]);
        $this->assertEquals(0, $rows[2]->amount);
        $this->assertNull($rows[2]->created);
        $this->assertNull($rows[2]->extra);
    }

    public function test_special_characters_are_kept(): void
    {
        $texts = [
            'до); после', 'до);\nINSERT INTO deal (id) VALUES (9);', 'буквальный \n внутри', "перевод\nстроки и\tтабуляция",
            "ООО 'Ромашка'", 'C:\temp\new\\', '\\', 'complete_dump', '? :id %s', '😀 «ёлочки»', '1, 2, NULL',
        ];
        $dump = implode('\n', array_map(fn($i) => $this->row($i + 1, '"т"', '"' . $texts[$i] . '"'), array_keys($texts)));

        $this->replace($dump);
        $this->assertSame($texts, DB::connection('bitrix')->table('deal')->orderBy('id')->pluck('note')->all());
    }

    public function test_many_rows_go_in_chunks(): void
    {
        $this->assertSame(1551, $this->replace(implode('\n', array_map(fn($i) => $this->row($i), range(1, 1551)))));
        $this->assertSame(1551, (int) DB::connection('bitrix')->table('deal')->max('id'));
    }

    public function test_error_in_the_middle_keeps_old_data(): void
    {
        // повтор ключа в третьей пачке: первые две уже вставлены внутри транзакции
        $rows = array_map(fn($i) => $this->row($i), range(10, 509));
        $this->assertRefused(implode('\n', [...$rows, $this->row(10)]), 'База не приняла данные');
        // блокировка снята, следующая попытка проходит
        $this->assertSame(500, $this->replace(implode('\n', $rows)));
    }

    public function test_truncated_dump_is_refused(): void
    {
        $dump = $this->row(1) . '\n' . $this->row(2, '"текст"', '"ещё"', '5');
        foreach ([2, 4, 12, 30, 90] as $cut) {
            $this->assertRefused(substr($dump, 0, -$cut), 'Строка 2');
        }
    }

    public function test_foreign_sql_is_refused(): void
    {
        $ok = $this->row(1) . '\n';
        $this->assertRefused('DROP TABLE deal;', 'Строка 1');
        $this->assertRefused($ok . 'DROP TABLE deal;', 'Строка 2');
        $this->assertRefused($ok . 'UPDATE deal SET title = "x";', 'Строка 2');
        $this->assertRefused($ok . 'INSERT INTO other (id, title) VALUES (8, "deal");', 'данные для таблицы «other»');
        $this->assertRefused($this->row(1) . ' -- deal', 'Строка 2');
        $this->assertRefused($this->row(1, '(SELECT 1)'), 'непонятное значение');
        $this->assertRefused($this->row(1, 'SLEEP(5)'), 'непонятное значение');
        $this->assertRefused($this->row(1, '1 OR 1=1'), 'ожидалась запятая');
        $this->assertRefused($this->row(1, "'одинарные'"), 'непонятное значение');
        $this->assertRefused('INSERT INTO deal (id) VALUES (1), (2);', 'ожидалась запятая');
        $this->assertRefused('INSERT INTO deal (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 2;', 'ожидалась запятая');
        $this->assertRefused('INSERT INTO deal SELECT * FROM deal;', 'Строка 1');
        $this->assertRefused('INSERT INTO nope (id) VALUES (1);', 'нет в базе', 'nope');
        $this->assertRefused($ok, 'нет в базе', 'deal` WHERE 1=1 -- ');
    }

    public function test_columns_are_checked(): void
    {
        $this->assertRefused('INSERT INTO deal (id, nope) VALUES (1, 2);', 'нет колонок: nope');
        $this->assertRefused('INSERT INTO deal (id, id) VALUES (1, 2);', 'повторы');
        $this->assertRefused('INSERT INTO deal (title) VALUES ("a");', 'обязательных колонок: id');
        $this->assertRefused('INSERT INTO deal (id, title) VALUES (1);', 'колонок 2, а значений 1');
        $this->assertRefused('INSERT INTO deal (id) VALUES (NULL);', 'обязательной колонке «id»');
        $this->assertRefused($this->row(1) . '\nINSERT INTO deal (id) VALUES (2);', 'отличается от первой');
    }

    public function test_empty_result_and_message_are_refused(): void
    {
        foreach (['', "  \n", 'complete_dump', "complete_dump\nNULL", 'null', '""'] as $dump) {
            $this->assertRefused($dump, 'пустой');
        }
        $this->assertRefused("complete_dump\nне хватает полей на локали: uf_a,uf_b", 'не хватает полей на локали: uf_a,uf_b');
    }

    public function test_fewer_rows_need_confirmation(): void
    {
        try {
            $this->replace($this->row(5));
            $this->fail('Ожидался вопрос');
        } catch (SyncConfirmException $e) {
            $this->assertSame([2, 1], [$e->current, $e->incoming]);
        }
        $this->assertUntouched();
        $this->assertSame(1, $this->replace($this->row(5), true));
    }

    public function test_second_sync_of_the_same_table_is_refused(): void
    {
        config(['database.connections.bitrix_second' => config('database.connections.bitrix')]);
        $second = DB::connection('bitrix_second');
        $second->select("SELECT GET_LOCK('bitrix_sync:deal', 0)");

        $this->assertRefused($this->row(1), 'уже синхронизируется');
        // обрыв соединения снимает блокировку сам
        DB::purge('bitrix_second');
        unset($second);
        usleep(300000);
        $this->assertSame(1, $this->replace($this->row(1), true));
    }

    public function test_readers_see_old_data_until_commit(): void
    {
        config(['database.connections.bitrix_second' => config('database.connections.bitrix')]);
        $seen = [];
        DB::connection('bitrix')->listen(function ($query) use (&$seen) {
            if ($query->connectionName === 'bitrix' && str_starts_with($query->sql, 'INSERT INTO')) {
                $seen[] = DB::connection('bitrix_second')->table('deal')->count();
            }
        });

        $this->replace(implode('\n', array_map(fn($i) => $this->row($i), range(1, 450))));
        $this->assertSame([2, 2, 2], $seen);
    }

    public function test_route_rights_and_response(): void
    {
        $admin = User::where('is_admin', 1)->firstOrFail();
        $other = User::where('is_admin', 0)->where('active', 1)->get()->first(fn($user) => !$user->isAdmin());
        foreach ([$admin, $other] as $user) {
            $user->forceFill(['ajax_token' => 'test-token-' . $user->id])->save();
        }
        Gate::define('bitrix_sync', [\App\Modules\Bitrix\Sync\Policies\SyncPolicy::class, 'bitrix_sync']);
        $url = fn($user, $table = 'deal') => "/api/sync/refresh/{$table}?_token=" . ($user->ajax_token ?? 'x');

        $this->postJson($url(null), ['data' => $this->row(1)])->assertJson(['error' => 'auth']);
        $this->actingAs($other)->postJson($url($other), ['data' => $this->row(1), 'confirmed' => 1])->assertForbidden();
        $this->get('/bitrix/sync/box/refresh/deal')->assertForbidden();
        $this->assertUntouched();

        $this->actingAs($admin);
        $this->get('/bitrix/sync/box/refresh/deal')->assertOk();
        $this->get('/bitrix/sync/box/refresh/nope')->assertNotFound();
        $before = ConstantService::getBitrixSyncTime('deal');
        $this->postJson($url($admin), ['data' => ''])->assertOk()->assertJson(['result' => 'error']);
        $this->postJson($url($admin), ['data' => $this->row(1)])->assertOk()->assertJson(['result' => 'confirm']);
        $this->assertEquals($before, ConstantService::getBitrixSyncTime('deal'));
        $this->postJson($url($admin), ['data' => $this->row(1) . '\n' . $this->row(2)])
            ->assertOk()->assertJson(['result' => 'success', 'count' => 2])
            ->assertJsonStructure(['result', 'count', 'date', 'answer']);
        $this->assertNotNull(ConstantService::getBitrixSyncTime('deal'));
    }
}
