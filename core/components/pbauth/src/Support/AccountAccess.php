<?php

namespace Boshnik\PbAuth\Support;

/**
 * Можно ли открыть пользователю сессию.
 *
 * Процессор входа MODX проверяет это сам (`checkIsBlocked()`), но pbAuth
 * открывает сессию и мимо него — после подтверждения почты, второго фактора,
 * входа через соцсеть и входа менеджера под пользователем. Здесь те же условия:
 * аккаунт активен, не заблокирован вручную, срок `blockeduntil` не идёт и дата
 * `blockedafter` не наступила.
 *
 * Флаг `blocked` с истёкшим `blockeduntil` — временная блокировка за перебор
 * пароля, которая уже прошла: такой пользователь допускается.
 */
class AccountAccess
{
    public const INACTIVE = 'inactive';
    public const BLOCKED = 'blocked';

    public static function denial(
        bool $active,
        bool $blocked,
        int $blockedUntil,
        int $blockedAfter,
        int $now,
        bool $requireActive = true
    ): ?string {
        if ($blockedAfter > 0 && $blockedAfter < $now) {
            return static::BLOCKED;
        }

        if ($blockedUntil > $now) {
            return static::BLOCKED;
        }

        if ($blocked && $blockedUntil <= 0) {
            return static::BLOCKED;
        }

        if ($requireActive && !$active) {
            return static::INACTIVE;
        }

        return null;
    }

    /**
     * null — можно, иначе причина отказа: INACTIVE или BLOCKED.
     */
    public static function check($user, bool $requireActive = true): ?string
    {
        if (!$user || empty($user->id)) {
            return static::INACTIVE;
        }

        $profile = $user->getOne('Profile');

        return static::denial(
            (bool)$user->get('active'),
            $profile ? (bool)$profile->get('blocked') : false,
            $profile ? (int)$profile->get('blockeduntil') : 0,
            $profile ? (int)$profile->get('blockedafter') : 0,
            time(),
            $requireActive
        );
    }
}
