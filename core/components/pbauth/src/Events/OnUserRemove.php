<?php

namespace Boshnik\PbAuth\Events;

use Boshnik\PbAuth\Support\AccountCleanup;

/**
 * Пользователь удалён — убираем то, что pbAuth хранит о нём в своих таблицах:
 * строку `pba_user_state` и привязки `pba_social_accounts`.
 *
 * Пользователя, профиль и группы MODX удаляет сам, а про наши таблицы не
 * знает. Осиротевшая привязка навсегда запирала вход этой соцсетью: пара
 * (провайдер, id) занята, а пользователя за ней нет, и вход отвечал «служба не
 * подтвердила вашу личность».
 *
 * MODX зовёт событие из modUser::remove() и тогда, когда удаление не прошло,
 * поэтому сперва убеждаемся, что пользователя в базе действительно нет.
 */
class OnUserRemove extends Event
{
    public function run(): void
    {
        $user = $this->property('user');
        $id = is_object($user) ? (int)$user->get('id') : (int)$this->property('id', 0);

        if ($id <= 0 || $this->modx->getCount(\modUser::class, ['id' => $id]) > 0) {
            return;
        }

        AccountCleanup::forget($id);
    }
}
