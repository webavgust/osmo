<?php

namespace App\Modules\Bitrix\Sync\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Bitrix\Sync\Exceptions\SyncConfirmException;
use App\Modules\Bitrix\Sync\Exceptions\SyncException;
use App\Modules\Bitrix\Sync\Services\SyncWriter;
use App\Modules\Pub\Constant\ConstantService;
use Illuminate\Http\Request as HttpRequest;


class ApiSyncController extends Controller
{
    /**
     * Заменить данные таблицы зеркала Битрикс24 вставленным дампом (patch v54)
     *
     * @param string $table
     * @param HttpRequest $request data — дамп, confirmed — согласие на уменьшение числа строк
     * @param SyncWriter $writer
     * @return array result: success, error или confirm (нужно подтверждение, данные не тронуты)
     */
    public function refresh(string $table, HttpRequest $request, SyncWriter $writer)
    {
        try {
            $count = $writer->replace($table, (string) $request->input('data'), $request->boolean('confirmed'));
        } catch (SyncConfirmException $e) {
            return ['result' => 'confirm', 'answer' => $e->getMessage()];
        } catch (SyncException $e) {
            return ['result' => 'error', 'answer' => $e->getMessage()];
        }

        ConstantService::setBitrixSyncTime($table, now());

        return [
            'result' => 'success',
            'count' => $count,
            'date' => now()->format('d.m.Y H:i'),
            'answer' => 'Перенесена ' . tools()->num_rus($count, ["записи", "запись", "записей"], 1)
        ];
    }
}
