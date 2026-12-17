<?php

namespace Boshnik\PbAuth\Support;

use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\DriverRegistry;

/**
 * Публичный фасад pbAuth для сниппетов, REST/API-контроллеров, ботов и CLI.
 *
 * Собирает типовые операции и проверки состояния пользователя в один компактный
 * интерфейс без необходимости дублировать логику контроллеров.
 */
class Auth
{
    /**
     * Текущий авторизованный пользователь сайта (`web`/текущий контекст) или null.
     *
     * @return \modUser|null
     */
    public static function user(?\modX $modx = null)
    {
        $modx = static::modx($modx);
        if (!$modx || !isset($modx->user) || !$modx->user) {
            return null;
        }

        $context = $modx->context ? (string)$modx->context->key : 'web';
        if ($context === '' || $context === 'mgr') {
            $context = 'web';
        }

        if ((int)$modx->user->get('id') <= 0 || !$modx->user->isAuthenticated($context)) {
            return null;
        }

        return $modx->user;
    }

    public static function check(?\modX $modx = null): bool
    {
        return static::user($modx) !== null;
    }

    public static function id(?\modX $modx = null): int
    {
        $user = static::user($modx);

        return $user ? (int)$user->get('id') : 0;
    }

    public static function isImpersonating(?\modX $modx = null): bool
    {
        $modx = static::modx($modx);

        return $modx ? Impersonation::active($modx) : false;
    }

    public static function hasTwoFactor($user = null, ?\modX $modx = null): bool
    {
        $user = $user ?? static::user($modx);

        return $user ? TwoFactor::isEnabled($user) : false;
    }

    /**
     * Настроенные провайдеры соцсетей (ключ => драйвер).
     *
     * @return array<string, \Boshnik\PbAuth\Social\SocialDriver>
     */
    public static function providers(): array
    {
        return DriverRegistry::available();
    }

    /**
     * Корректно завершает сессию текущего пользователя на сайте, не затрагивая
     * менеджерский контекст `mgr`.
     */
    public static function signOut(?\modX $modx = null): void
    {
        $modx = static::modx($modx);
        $user = static::user($modx);
        if (!$user || !$modx) {
            return;
        }

        SingleSession::endSiteSession($user, $modx);
        Impersonation::forget();
        TrustedDevices::clearCookie();

        Dispatcher::fire(Dispatcher::AFTER_LOGOUT, ['user' => $user]);
    }

    /**
     * Завершает сессии пользователя на других устройствах (или на всех, если
     * `$keepCurrent === false`), забывает доверенные устройства и гасит коды
     * входа из писем.
     */
    public static function logoutEverywhere(int $userId, bool $keepCurrent = false): void
    {
        if ($userId <= 0) {
            return;
        }

        if ($keepCurrent) {
            LogoutEverywhere::revoke($userId);
        } else {
            LogoutEverywhere::revokeAll($userId);
        }

        TrustedDevices::forgetAll($userId);
        EmailLogin::forgetAll($userId, true);
    }

    /**
     * Сбрасывает двухфакторную проверку у пользователя и забывает его
     * доверенные устройства.
     */
    public static function resetTwoFactor($user): void
    {
        if (!$user) {
            return;
        }

        $userId = (int)$user->get('id');
        if ($userId <= 0) {
            return;
        }

        TwoFactor::disable($user);
        TrustedDevices::forgetAll($userId);
    }

    /**
     * Адрес страницы входа (с опциональным безопасным `?redirect=`).
     */
    public static function loginUrl(string $redirect = ''): string
    {
        $url = function_exists('route') ? (string)route('pageLogin') : '/login';
        $param = (string)Config::get('login_redirect_param', 'redirect');

        if ($redirect !== '' && $param !== '' && str_starts_with($redirect, '/') && !str_starts_with($redirect, '//')) {
            $sep = strpos($url, '?') === false ? '?' : '&';
            $url .= $sep . rawurlencode($param) . '=' . rawurlencode($redirect);
        }

        return $url;
    }

    protected static function modx(?\modX $modx = null): ?\modX
    {
        if ($modx instanceof \modX) {
            return $modx;
        }

        return isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX ? $GLOBALS['modx'] : null;
    }
}
