<?php

namespace Boshnik\PbAuth\Support;

/**
 * Режим «менеджер под пользователем» — единственное место, которое знает, что
 * сессия сайта открыта менеджером, а не самим пользователем.
 *
 * Менеджер и фронт делят одну PHP-сессию: контекст `mgr` остаётся за
 * менеджером, контекст сайта переходит к пользователю. Запись в `$_SESSION`
 * помнит, кто под кем и с какого момента; режим действует, только пока всё
 * это сходится (isActive()). Разошлось — менеджер вышел из панели, срок вышел,
 * на сайте уже другой — и проверка на каждом запросе сайта (check()) закрывает
 * сессию сайта под пользователем. Без этого забытая вкладка оставалась бы под
 * чужой учётной записью сколько угодно, в том числе после выхода из панели.
 *
 * Решение (isActive(), statusFor()) — без MODX: его проверяет
 * tests/impersonation.php.
 */
class Impersonation
{
    /** Запись режима: ['manager' => id, 'user' => id, 'started' => unix-время]. */
    public const KEY = 'pbauth.impersonation';

    /**
     * Открывает режим. Повторный вход под другим пользователем запись
     * заменяет.
     */
    public static function start(int $managerId, int $userId, ?int $time = null): void
    {
        $_SESSION[static::KEY] = [
            'manager' => $managerId,
            'user' => $userId,
            'started' => $time ?? time(),
        ];
    }

    /**
     * Снимает запись и вместе с ней пометку SingleSession::EXEMPT: пометку
     * ставит только этот режим, и пережить его она не должна.
     */
    public static function forget(): void
    {
        unset($_SESSION[static::KEY]);
        SingleSession::release();
    }

    /**
     * Запись из сессии в проверенном виде или null.
     */
    public static function record(): ?array
    {
        return static::normalize($_SESSION[static::KEY] ?? null);
    }

    public static function normalize($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }

        $record = [
            'manager' => (int)($raw['manager'] ?? 0),
            'user' => (int)($raw['user'] ?? 0),
            'started' => (int)($raw['started'] ?? 0),
        ];

        if ($record['manager'] <= 0 || $record['user'] <= 0 || $record['started'] <= 0) {
            return null;
        }

        return $record;
    }

    /**
     * Срок режима в секундах, 0 — без срока.
     */
    public static function ttl(): int
    {
        return max(0, (int)Config::get('impersonate_ttl', 7200));
    }

    /**
     * Решение без MODX: действует ли режим.
     *
     * `$siteUserId` — кто вошёл на сайте в текущем контексте, `$managerId` —
     * чей токен у контекста `mgr` (0 — менеджер из панели вышел).
     */
    public static function isActive(?array $record, int $siteUserId, int $managerId, int $ttl, int $now): bool
    {
        $record = static::normalize($record);
        if ($record === null) {
            return false;
        }

        if ($siteUserId <= 0 || $siteUserId !== $record['user']) {
            return false;
        }

        if ($managerId <= 0 || $managerId !== $record['manager']) {
            return false;
        }

        return $ttl <= 0 || $now < $record['started'] + $ttl;
    }

    /**
     * Действует ли режим в этом запросе. Читает только `$_SESSION`.
     */
    public static function active(?\modX $modx = null): bool
    {
        return static::isActive(
            static::record(),
            static::siteUserId(static::contextKey($modx)),
            static::managerId(),
            static::ttl(),
            time()
        );
    }

    /**
     * Проверка на каждом запросе сайта, без запросов к базе. Запись есть, а
     * режим недействителен — сессию сайта под пользователем из записи
     * закрываем (контекст `mgr` не трогаем), запись и пометку снимаем.
     */
    public static function check(\modX $modx): void
    {
        if (!isset($_SESSION[static::KEY])) {
            return;
        }

        $context = static::contextKey($modx);
        if ($context === 'mgr') {
            return;
        }

        $record = static::record();
        $siteUserId = static::siteUserId($context);

        if (static::isActive($record, $siteUserId, static::managerId(), static::ttl(), time())) {
            return;
        }

        $user = $modx->user ?? null;
        if ($record !== null
            && $user
            && $siteUserId === $record['user']
            && (int)$user->get('id') === $record['user']
        ) {
            SingleSession::endSiteSession($user, $modx);
        }

        static::forget();
    }

    /**
     * Данные для плашки на сайте. Без MODX — statusFor().
     */
    public static function status(?\modX $modx = null): array
    {
        $modx = $modx ?? ($GLOBALS['modx'] ?? null);
        $record = static::record();
        $active = static::active($modx);

        $username = '';
        $user = $modx->user ?? null;
        if ($active && $user && (int)$user->get('id') === (int)$record['user']) {
            $username = (string)$user->get('username');
        } else {
            $active = false;
        }

        return static::statusFor($record, $active, $username, $active ? static::stopUrl() : '', static::ttl());
    }

    /**
     * Массив для шаблона: `active`, `id` и `username` пользователя, `manager_id`,
     * `started`, `expires` (unix-время, 0 — без срока), `action` — адрес формы
     * возврата в админку. Недействующий режим — всё пустое.
     */
    public static function statusFor(?array $record, bool $active, string $username, string $action, int $ttl): array
    {
        $record = static::normalize($record);

        if (!$active || $record === null) {
            return [
                'active' => false,
                'id' => 0,
                'username' => '',
                'manager_id' => 0,
                'started' => 0,
                'expires' => 0,
                'action' => '',
            ];
        }

        return [
            'active' => true,
            'id' => $record['user'],
            'username' => $username,
            'manager_id' => $record['manager'],
            'started' => $record['started'],
            'expires' => $ttl > 0 ? $record['started'] + $ttl : 0,
            'action' => $action,
        ];
    }

    /**
     * Кто вошёл на сайте в этом контексте — по токенам сессии MODX, а не по
     * `$modx->user`: у вошедшего в панель MODX подставляет менеджера и туда,
     * где на сайте он гость.
     */
    public static function siteUserId(string $context): int
    {
        if ($context === '' || $context === 'mgr') {
            return 0;
        }

        return (int)($_SESSION['modx.user.contextTokens'][$context] ?? 0);
    }

    public static function managerId(): int
    {
        return (int)($_SESSION['modx.user.contextTokens']['mgr'] ?? 0);
    }

    protected static function contextKey(?\modX $modx): string
    {
        $modx = $modx ?? ($GLOBALS['modx'] ?? null);

        return (string)($modx->context->key ?? 'web');
    }

    protected static function stopUrl(): string
    {
        if (!function_exists('route')) {
            return '';
        }

        try {
            return (string)route('impersonateStop');
        } catch (\Throwable $e) {
            return '';
        }
    }
}
