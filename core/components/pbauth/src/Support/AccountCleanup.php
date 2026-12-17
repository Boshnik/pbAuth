<?php

namespace Boshnik\PbAuth\Support;

use Boshnik\PbAuth\Models\PbaSocialAccount;

/**
 * Всё, что pbAuth хранит о пользователе вне таблиц MODX.
 *
 * Строки MODX (пользователь, профиль, группы) удаляет сам MODX, а свои таблицы
 * (`pba_social_accounts`, `pba_user_state`, `pba_login_log`,
 * `pba_trusted_devices`, `pba_email_logins`, `pba_passkeys`) он не знает. Оставшаяся привязка соцсети навсегда запирала бы вход этой
 * соцсетью: пара (провайдер, id) занята, а пользователя за ней нет.
 */
class AccountCleanup
{
    public static function forget(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            PbaSocialAccount::query()->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX) {
                $GLOBALS['modx']->log(\modX::LOG_LEVEL_ERROR, "[pbAuth] Привязки соцсетей пользователя {$userId} не удалены: " . $e->getMessage());
            }
        }

        UserState::forget($userId);
        LoginLog::forget($userId);
        TrustedDevices::forgetAll($userId);
        EmailLogin::forgetAll($userId, true);
        Passkeys::forgetAll($userId);

        if (defined('MODX_BASE_PATH')) {
            Avatar::removeUserDir((string)Config::get('avatar_path', ''), $userId, MODX_BASE_PATH);
        }
    }
}
