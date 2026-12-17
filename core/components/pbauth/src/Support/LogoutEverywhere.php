<?php

namespace Boshnik\PbAuth\Support;

/**
 * «Выйти на всех устройствах» — без таблицы сессий.
 *
 * У пользователя хранится момент `sessions_valid_after` (Support\UserState):
 * сессии, вошедшие раньше него, недействительны. Каждая сессия при входе
 * запоминает у себя, кто и когда вошёл (`$_SESSION[STARTED]`), а проверка на
 * каждом запросе сайта (Events\OnHandleRequest) сравнивает одно с другим и
 * закрывает устаревшую сессию так же, как SingleSession. Дотягиваться до
 * чужой сессии не нужно — работает с любым хранилищем сессий.
 *
 * Сессия без метки (вошла до обновления или мимо pbAuth) считается вошедшей
 * в момент 0: «выйти везде» закрывает и её. Пока кнопку никто не нажимал и
 * пароль не меняли (`sessions_valid_after = 0`), никого не выкидывает.
 *
 * Метка помнит id пользователя: вход другого пользователя в той же сессии
 * мимо pbAuth не унаследует чужое время входа.
 */
class LogoutEverywhere
{
    /** Метка сессии: ['user' => id, 'time' => unix-время входа]. */
    public const STARTED = 'pbauth.session_started';

    /** Флаг для страницы входа: «сессию закрыли с другого устройства». */
    public const REVOKED = 'pbauth.sessions_revoked';

    public static function enabled(): bool
    {
        return (bool)Config::get('logout_everywhere', true);
    }

    /**
     * Закрывать ли остальные сессии при смене и сбросе пароля.
     */
    public static function onPasswordChange(): bool
    {
        return static::enabled() && (bool)Config::get('logout_others_on_password_change', true);
    }

    /**
     * Решение без MODX: закрыть ли сессию, вошедшую в `$started` (null —
     * метки нет), если пользователь объявил недействительными сессии раньше
     * `$validAfter`. Сессия, вошедшая в ту же секунду, остаётся: так живёт
     * та, из которой нажали кнопку.
     */
    public static function shouldClose(?int $started, int $validAfter, bool $exempt): bool
    {
        if ($exempt || $validAfter <= 0) {
            return false;
        }

        return ($started ?? 0) < $validAfter;
    }

    /**
     * Запоминает в текущей сессии время входа пользователя.
     */
    public static function stamp(int $userId, ?int $time = null): void
    {
        if ($userId <= 0) {
            return;
        }

        $_SESSION[static::STARTED] = ['user' => $userId, 'time' => $time ?? time()];
    }

    /**
     * Время входа этого пользователя в текущей сессии или null.
     */
    public static function startedAt(int $userId): ?int
    {
        $stamp = $_SESSION[static::STARTED] ?? null;

        if (!is_array($stamp) || (int)($stamp['user'] ?? 0) !== $userId) {
            return null;
        }

        return (int)($stamp['time'] ?? 0);
    }

    /**
     * Объявляет недействительными все сессии пользователя, кроме текущей:
     * ей время входа обновляется тем же моментом.
     */
    public static function revoke(int $userId, ?int $now = null): void
    {
        if ($userId <= 0) {
            return;
        }

        $now = $now ?? time();
        UserState::revokeSessions($userId, $now);
        static::stamp($userId, $now);
    }

    /**
     * Объявляет недействительными абсолютно все сессии пользователя (включая
     * вошедшие в текущую секунду), не трогая $_SESSION вызывающего. Используется
     * для принудительного завершения сессий из менеджера MODX.
     */
    public static function revokeAll(int $userId, ?int $now = null): void
    {
        if ($userId <= 0) {
            return;
        }

        UserState::revokeSessions($userId, ($now ?? time()) + 1);
    }

    /**
     * Проверка на каждом запросе сайта. Строку `pba_user_state` читает через
     * память UserState — тот же запрос, что у SingleSession.
     */
    public static function check(\modX $modx): void
    {
        if (!static::enabled() || SingleSession::isExempt()) {
            return;
        }

        $context = $modx->context->key ?? 'web';
        if ($context === 'mgr') {
            return;
        }

        $user = $modx->user ?? null;
        if (!$user || empty($user->id) || !$user->isAuthenticated($context)) {
            return;
        }

        $userId = (int)$user->get('id');
        if (!static::shouldClose(static::startedAt($userId), UserState::sessionsValidAfter($userId), false)) {
            return;
        }

        SingleSession::endSiteSession($user, $modx);
        unset($_SESSION[static::STARTED]);
        $_SESSION[static::REVOKED] = true;
    }
}
