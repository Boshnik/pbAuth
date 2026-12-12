<?php

namespace Boshnik\PbAuth\Support;

/**
 * Годится ли `remote_key` пользователя как токен сброса пароля.
 *
 * `remote_key` у MODX один на два случая: ссылка подтверждения почты и ссылка
 * сброса. Отличает их `remote_data`: сброс кладёт туда срок `expires`, а
 * подтверждение почты оставляет пустым. Токен без срока — не токен сброса.
 */
class ResetToken
{
    public static function expires($remoteData): int
    {
        if (is_string($remoteData)) {
            $remoteData = json_decode($remoteData, true);
        }

        return is_array($remoteData) ? (int)($remoteData['expires'] ?? 0) : 0;
    }

    public static function usable(bool $active, $remoteData, int $now): bool
    {
        $expires = static::expires($remoteData);

        return $active && $expires > 0 && $expires >= $now;
    }
}
