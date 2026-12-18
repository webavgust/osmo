<?php

namespace App\Modules\Bitrix\Sync\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Bitrix\Sync\Services\SyncService;
use App\Modules\Bitrix\Sync\Services\SyncWriter;
use Illuminate\Support\Facades\View;

class SyncBoxController extends Controller
{

    public function refresh(string $table)
    {
        // имя таблицы уходит в SQL как есть — только из списка таблиц зеркала (patch v54)
        if(!in_array($table, SyncWriter::tables(), true)) abort(404);

        $query = SyncService::generateQuery($table);

        return View::make('bitrix.sync.box.refresh', [
            'title' => 'Обновление данных в таблице',
            'table' => $table,
            'query' => $query,
        ]);
    }
}
