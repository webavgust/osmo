<?php

use App\Modules\Bitrix\Sync\Policies\SyncPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * patch v54: право bitrix_sync на синхронизацию с Битрикс24.
 * Пункт меню «Синхронизация Битрикс24» переводится с general_access на это право.
 */
return new class extends Migration
{
    private const CODE = 'bitrix_sync';
    private const MENU_URL = '/bitrix/sync';

    public function up()
    {
        DB::transaction(function () {
            if (!DB::table('accesses')->where('code', self::CODE)->exists()) {
                DB::table('accesses')->insert([
                    'access_group_id' => DB::table('accesses')->where('code', 'general_access')->value('access_group_id') ?? 1,
                    'protected' => 0,
                    'name' => 'Синхронизация Битрикс24',
                    'code' => self::CODE,
                    'description' => 'Обновление копии данных Битрикс24: страница синхронизации и запись таблиц',
                    'sort' => 620,
                    'class' => SyncPolicy::class,
                    'method' => 'bitrix_sync',
                    'admin_invert' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->relinkMenu('general_access', self::CODE);
        });

        $this->forgetCache();
    }

    public function down()
    {
        DB::transaction(function () {
            $this->relinkMenu(self::CODE, 'general_access');

            $access_id = DB::table('accesses')->where('code', self::CODE)->value('id');
            DB::table('access_user')->where('access_id', $access_id)->delete();
            DB::table('accesses')->where('id', $access_id)->delete();
        });

        $this->forgetCache();
    }

    /** Перевести пункт меню синхронизации с одного права на другое */
    private function relinkMenu(string $from, string $to): void
    {
        $from_id = DB::table('accesses')->where('code', $from)->value('id');
        $to_id = DB::table('accesses')->where('code', $to)->value('id');

        foreach (DB::table('menus')->where('url', self::MENU_URL)->pluck('id') as $menu_id) {
            DB::table('access_menu')->where(['menu_id' => $menu_id, 'access_id' => $from_id])->delete();
            DB::table('access_menu')->updateOrInsert(['menu_id' => $menu_id, 'access_id' => $to_id]);
        }
    }

    /** Список прав пользователя закэширован навсегда — без сброса новое право не появится */
    private function forgetCache(): void
    {
        foreach (DB::table('users')->pluck('id') as $id) {
            cache()->forget('can_do_' . $id);
        }
    }
};
