<?php

namespace App\Modules\Bitrix\Sync\Policies;

use App\Modules\Pub\User\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class SyncPolicy
{
    use HandlesAuthorization;

    /**
     * Доступ к синхронизации данных Битрикс24 (patch v54): страница, окно и запись
     *
     * @param User $user Пользователь
     * @return bool
     */
    static public function bitrix_sync(User $user)
    {
        return $user->isAdmin() || $user->can_do('bitrix_sync');
    }
}
