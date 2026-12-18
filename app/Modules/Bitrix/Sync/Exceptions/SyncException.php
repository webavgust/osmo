<?php

namespace App\Modules\Bitrix\Sync\Exceptions;

/**
 * Отказ в синхронизации с понятным пользователю текстом (patch v54). Данные таблицы не тронуты
 */
class SyncException extends \RuntimeException
{
}
