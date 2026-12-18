<?php

namespace App\Modules\Bitrix\Sync\Exceptions;

/**
 * Новых строк заметно меньше, чем в таблице: нужно подтверждение (patch v54). Данные не тронуты
 */
class SyncConfirmException extends SyncException
{
    public function __construct(public readonly int $current, public readonly int $incoming)
    {
        parent::__construct("Сейчас в таблице строк: {$current}, а во вставленном результате: {$incoming}. "
            . 'Возможно, он скопирован не полностью.');
    }
}
