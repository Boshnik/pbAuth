<?php

namespace Boshnik\PbAuth\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * «Не спрашивать код на этом устройстве N дней» — единственное место, которое
 * читает и пишет `pba_trusted_devices` и cookie доверенного устройства.
 *
 * После верного кода из приложения с отмеченным флажком браузер получает
 * cookie со случайным токеном (как Support\Token), в базе остаётся его
 * sha256. При следующем входе — паролем, соцсетью, после сброса пароля —
 * токен из cookie ищется по уникальному индексу хеша: найден, этого
 * пользователя и не истёк — шаг кода пропускается. Чужой или просроченный
 * шаг не пропускает и cookie гасит.
 *
 * Резервный код доверия не даёт: им входят, когда телефона нет под рукой,
 * часто на чужом устройстве.
 *
 * Работа с базой не должна ломать вход: таблицы может не быть (файлы залиты,
 * миграция ещё нет) — тогда строка в лог MODX, устройство не запоминается и
 * не узнаётся, код спрашивается как обычно.
 *
 * Мимо моделей, через построитель запросов, по той же причине, что LoginLog:
 * BaseModel PageBlocks на каждой записи сбрасывает кэш ответов.
 *
 * Решения (verdict(), mayTrust()) и параметры cookie (cookieOptions()) — без
 * MODX: их проверяет tests/trusted-devices.php.
 */
class TrustedDevices
{
    public const TABLE = 'pba_trusted_devices';

    public const DEFAULT_DAYS = 30;
    public const DEFAULT_LIMIT = 10;
    public const DEFAULT_COOKIE = 'pbauth_trusted_device';
    public const PRUNE_LIMIT = 1000;

    /** Пропустить шаг кода. */
    public const SKIP = 'skip';
    /** Спросить код. */
    public const ASK = 'ask';
    /** Спросить код и погасить cookie: токен чужой, просроченный или забытый. */
    public const DISCARD = 'discard';

    /* ------------------------------------------------------------------ */
    /* Настройки                                                           */
    /* ------------------------------------------------------------------ */

    public static function days(): int
    {
        return max(0, (int)Config::get('two_factor_trust_days', static::DEFAULT_DAYS));
    }

    /**
     * Включена ли возможность: второй фактор вообще и срок доверия не 0.
     */
    public static function enabled(): bool
    {
        return (bool)Config::get('two_factor_enabled', true) && static::days() > 0;
    }

    public static function limit(): int
    {
        return max(1, (int)Config::get('two_factor_trust_limit', static::DEFAULT_LIMIT));
    }

    /**
     * Разрешено ли доверие пользователю: обязанным держать второй фактор
     * (`two_factor_required_groups`) — по `two_factor_trust_for_required`.
     */
    public static function allowedFor(bool $required): bool
    {
        return !$required || (bool)Config::get('two_factor_trust_for_required', true);
    }

    public static function cookieName(): string
    {
        $name = (string)preg_replace('~[^A-Za-z0-9_\-]~', '', (string)Config::get('two_factor_trust_cookie', static::DEFAULT_COOKIE));

        return $name !== '' ? $name : static::DEFAULT_COOKIE;
    }

    /* ------------------------------------------------------------------ */
    /* Решения без MODX                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Пропустить ли шаг кода. `$row` — строка по хешу токена из cookie или
     * null. Выключено или не разрешено — cookie даже не читается.
     */
    public static function verdict(bool $enabled, bool $allowed, string $token, ?array $row, int $userId, int $now): string
    {
        if (!$enabled || !$allowed || $token === '') {
            return static::ASK;
        }

        if ($row === null
            || $userId <= 0
            || (int)($row['user_id'] ?? 0) !== $userId
            || (int)($row['expires_at'] ?? 0) <= $now
        ) {
            return static::DISCARD;
        }

        return static::SKIP;
    }

    /**
     * Запомнить ли устройство после верного кода: флажок отмечен, возможность
     * включена и разрешена, а код — из приложения, не резервный.
     */
    public static function mayTrust(bool $enabled, bool $allowed, bool $requested, bool $backupCode): bool
    {
        return $enabled && $allowed && $requested && !$backupCode;
    }

    /**
     * Параметры setcookie(): HttpOnly, SameSite=Lax, путь `/`, Secure на https.
     * `$expires` 0 и меньше — погасить.
     */
    public static function cookieOptions(int $expires, bool $secure): array
    {
        return [
            'expires' => $expires > 0 ? $expires : 1,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Вход                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Строка доверенного устройства, если текущий браузер — доверенное
     * устройство этого пользователя, иначе null (тогда спрашиваем код).
     * Негодный токен гасит cookie. Время использования не трогает: его
     * обновляет touch(), когда вход действительно состоялся.
     */
    public static function recognize(int $userId, bool $required, ?int $now = null): ?array
    {
        $enabled = static::enabled();
        $allowed = static::allowedFor($required);
        if (!$enabled || !$allowed) {
            return null;
        }

        $token = static::cookieToken();
        if ($token === '') {
            return null;
        }

        $now = $now ?? time();
        $row = static::find($token);
        $verdict = static::verdict($enabled, $allowed, $token, $row, $userId, $now);

        if ($verdict === static::SKIP) {
            return $row;
        }

        if ($verdict === static::DISCARD) {
            static::clearCookie();
        }

        return null;
    }

    /**
     * Запоминает устройство: строка в базе и cookie в браузере. true — вышло.
     */
    public static function trust(int $userId, ?int $now = null): bool
    {
        $now = $now ?? time();
        $expires = $now + static::days() * 86400;

        $token = static::issue(
            $userId,
            (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
            SecurityNotice::clientIp(),
            $now,
            $expires
        );

        if ($token === null) {
            return false;
        }

        static::setCookie($token, $expires);

        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Таблица                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Строка по токену — поиском по уникальному индексу хеша.
     */
    public static function find(string $token): ?array
    {
        if (!Token::wellFormed($token)) {
            return null;
        }

        try {
            $row = static::query()->where('token_hash', Token::hash($token))->first();

            return $row ? (array)$row : null;
        } catch (\Throwable $e) {
            static::log('[pbAuth] Доверенное устройство не прочитано: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Новая строка: сначала чистка просроченных (не больше PRUNE_LIMIT за
     * раз), потом запись, потом вытеснение самых старых сверх лимита.
     * Возвращает токен для cookie или null.
     */
    public static function issue(int $userId, string $userAgent, string $ip, int $now, int $expires): ?string
    {
        if ($userId <= 0 || $expires <= $now) {
            return null;
        }

        $token = Token::generate();

        try {
            static::prune($now);
            static::query()->insert([
                'user_id' => $userId,
                'token_hash' => Token::hash($token),
                'user_agent' => LoginLog::clip($userAgent, LoginLog::USER_AGENT_LENGTH),
                'ip' => LoginLog::cleanIp($ip),
                'created_at' => $now,
                'last_used_at' => $now,
                'expires_at' => $expires,
            ]);
            static::enforceLimit($userId, static::limit());
        } catch (\Throwable $e) {
            static::log("[pbAuth] Доверенное устройство пользователя {$userId} не записано: " . $e->getMessage());

            return null;
        }

        return $token;
    }

    /**
     * Удаляет просроченные строки всех пользователей, не больше `$limit`.
     */
    public static function prune(int $now, int $limit = self::PRUNE_LIMIT): int
    {
        return (int)static::query()
            ->where('expires_at', '<', $now)
            ->limit(max(1, $limit))
            ->delete();
    }

    /**
     * Оставляет пользователю не больше `$limit` строк: лишние — самые старые
     * по дате добавления. Удаляет одним запросом `whereIn`. Сколько удалено.
     */
    public static function enforceLimit(int $userId, int $limit): int
    {
        $rows = static::query()
            ->where('user_id', $userId)
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();

        $extra = count($rows) - max(1, $limit);
        if ($extra <= 0) {
            return 0;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (count($ids) >= $extra) {
                break;
            }
            $ids[] = (int)$row->id;
        }

        return (int)static::query()->whereIn('id', $ids)->delete();
    }

    /**
     * Забывает одно доверенное устройство пользователя (только своё).
     * Возвращает удалённую строку или null.
     */
    public static function remove(int $userId, int $id): ?array
    {
        if ($userId <= 0 || $id <= 0) {
            return null;
        }

        try {
            $row = static::query()->where('id', $id)->where('user_id', $userId)->first();
            if (!$row || static::query()->where('id', $id)->where('user_id', $userId)->delete() < 1) {
                return null;
            }

            return (array)$row;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Доверенное устройство {$id} пользователя {$userId} не удалено: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Вход с этого устройства состоялся: обновляет время использования.
     */
    public static function touch(int $id, ?int $now = null): void
    {
        if ($id <= 0) {
            return;
        }

        try {
            static::query()->where('id', $id)->update(['last_used_at' => $now ?? time()]);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Доверенное устройство {$id} не обновлено: " . $e->getMessage());
        }
    }

    /**
     * Действующие устройства пользователя, недавно использованные сверху.
     */
    public static function listFor(int $userId, ?int $now = null): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = static::query()
                ->where('user_id', $userId)
                ->where('expires_at', '>', $now ?? time())
                ->orderBy('last_used_at', 'desc')
                ->orderBy('id', 'desc')
                ->get();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Доверенные устройства пользователя {$userId} не прочитаны: " . $e->getMessage());

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = (array)$row;
        }

        return $result;
    }

    /**
     * Забывает все устройства пользователя. Сколько было.
     */
    public static function forgetAll(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        try {
            return (int)static::query()->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Доверенные устройства пользователя {$userId} не забыты: " . $e->getMessage());

            return 0;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Cookie                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Токен из cookie, если он нашего вида, иначе пустая строка.
     */
    public static function cookieToken(): string
    {
        $value = $_COOKIE[static::cookieName()] ?? '';

        return Token::wellFormed($value) ? $value : '';
    }

    /**
     * Хеш токена из cookie — отметить текущее устройство в списке.
     */
    public static function currentHash(): string
    {
        $token = static::cookieToken();

        return $token !== '' ? Token::hash($token) : '';
    }

    public static function setCookie(string $token, int $expires): void
    {
        if (!headers_sent()) {
            setcookie(static::cookieName(), $token, static::cookieOptions($expires, static::secure()));
        }
        $_COOKIE[static::cookieName()] = $token;
    }

    public static function clearCookie(): void
    {
        $name = static::cookieName();
        if (!isset($_COOKIE[$name])) {
            return;
        }

        if (!headers_sent()) {
            setcookie($name, '', static::cookieOptions(0, static::secure()));
        }
        unset($_COOKIE[$name]);
    }

    protected static function secure(): bool
    {
        $request = '\\Boshnik\\PageBlocks\\Http\\Request';
        if (class_exists($request)) {
            try {
                return (bool)$request::getInstance()->isSecure();
            } catch (\Throwable $e) {
            }
        }

        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));

        return $https !== '' && $https !== 'off';
    }

    protected static function query()
    {
        return DB::table(static::TABLE);
    }

    protected static function log(string $message): void
    {
        if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX) {
            $GLOBALS['modx']->log(\modX::LOG_LEVEL_ERROR, $message);
        }
    }
}
