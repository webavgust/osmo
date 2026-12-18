<?php

namespace App\Modules\Bitrix\Sync\Services;

/**
 * Число из дампа Битрикс24 (patch v54).
 *
 * Хранится текстом, как пришло: в запрос оно идёт без кавычек, чтобы MySQL приводил его
 * к типу колонки так же, как раньше. Формат проверяет SyncDumpParser.
 */
class SyncNumber
{
    public function __construct(public readonly string $literal)
    {
    }
}
