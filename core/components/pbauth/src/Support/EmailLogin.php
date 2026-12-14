<?php

namespace Boshnik\PbAuth\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Вход из письма — единственное место, которое читает и пишет
 * `pba_email_logins`.
 *
 * Человек вводит почту и получает письмо со ссылкой и шестизначным кодом.
 * Это две дороги к одной строке таблицы: сработала одна — вторая мертва.
 * В базе нет ни того ни другого: токен ссылки лежит хешем (как
 * Support\Token), код — HMAC на этом хеше, то есть утёкший дамп не даёт ни
 * войти, ни перебрать код без токена.
 *
 * Строка тратится условным UPDATE (`used_at IS NULL AND expires_at > now`):
 * два параллельных запроса с одной ссылкой или одним кодом дают один вход.
 * Промахи кода считаются тем же способом, до сверки, — параллельные запросы
 * не проскочат предел. Новый запрос, смена и сброс пароля, «выйти на всех
 * устройствах» и удаление пользователя удаляют его строки.
 *
 * Работа с базой не должна ломать сайт: таблицы может не быть (файлы залиты,
 * миграция ещё нет) — тогда строка в лог MODX, письмо не уходит, ответ тот же,
 * что для незнакомой почты.
 *
 * Мимо моделей, через построитель запросов, по той же причине, что LoginLog:
 * BaseModel PageBlocks на каждой записи сбрасывает кэш ответов.
 *
 * Решения (pending(), linkVerdict()) — без MODX: их проверяет tests/email-login.php.
 */
class EmailLogin
{
    public const TABLE = 'pba_email_logins';

    public const DEFAULT_TTL = 900;
    public const DEFAULT_LIMIT = 3;
    public const DEFAULT_IP_LIMIT = 10;
    public const DEFAULT_ATTEMPTS = 5;
    public const PRUNE_LIMIT = 1000;
    public const CODE_LENGTH = 6;

    /** Войти: ссылка или код годны. */
    public const LOGIN = 'login';
    /** Ссылка годна, но открыта не в том браузере: спросить кнопкой. */
    public const CONFIRM = 'confirm';
    /** Ссылки нет, она просрочена или использована. */
    public const INVALID = 'invalid';

    /* ------------------------------------------------------------------ */
    /* Настройки                                                           */
    /* ------------------------------------------------------------------ */

    public static function enabled(): bool
    {
        return (bool)Config::get('email_login_enabled', false);
    }

    /**
     * Сколько секунд живут ссылка и код; меньше минуты не бывает.
     */
    public static function ttl(): int
    {
        return max(60, (int)Config::get('email_login_ttl', static::DEFAULT_TTL));
    }

    /* ------------------------------------------------------------------ */
    /* Решения без MODX                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Шестизначный код из random_int, с ведущими нулями.
     */
    public static function generateCode(): string
    {
        return str_pad((string)random_int(0, 10 ** static::CODE_LENGTH - 1), static::CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Что лежит в базе вместо кода: HMAC на хеше токена этой же строки.
     */
    public static function codeHash(string $code, string $tokenHash): string
    {
        return hash_hmac('sha256', $code, $tokenHash);
    }

    /**
     * Запись запроса в сессии браузера, который его сделал. Одной формы для
     * знакомой и незнакомой почты: у незнакомой (и у той, кому письмо не
     * положено) `id` — 0, остальное то же, и страница кода ведёт себя так же.
     * Промахи пустышки считаются здесь же, в `attempts`.
     */
    public static function pending(int $id, string $email, string $redirect, int $expires): array
    {
        return [
            'id' => max(0, $id),
            'email' => $email,
            'redirect' => $redirect,
            'expires' => $expires,
            'attempts' => 0,
        ];
    }

    /**
     * Запись из сессии, если она есть и не истекла.
     */
    public static function livePending($pending, int $now): ?array
    {
        if (!is_array($pending) || (int)($pending['expires'] ?? 0) <= $now) {
            return null;
        }

        return $pending;
    }

    /**
     * Жива ли строка: есть, не использована и не истекла.
     */
    public static function usable(?array $row, int $now): bool
    {
        return $row !== null
            && (int)($row['id'] ?? 0) > 0
            && ($row['used_at'] ?? null) === null
            && (int)($row['expires_at'] ?? 0) > $now;
    }

    /**
     * Что делать со ссылкой. `$row` — строка по хешу токена или null,
     * `$sessionId` — id запроса из сессии этого браузера (0 — нет).
     *
     * Неизвестная, просроченная и использованная ссылка — одно и то же
     * INVALID: страница не говорит, существовала ли она. Свой браузер — вход
     * сразу; чужой — страница с кнопкой: одного GET мало, иначе почтовый
     * сканер ссылок сжигал бы одноразовый вход, не дойдя до человека.
     */
    public static function linkVerdict(?array $row, int $sessionId, int $now): string
    {
        if (!static::usable($row, $now)) {
            return static::INVALID;
        }

        return $sessionId > 0 && $sessionId === (int)$row['id'] ? static::LOGIN : static::CONFIRM;
    }

    /* ------------------------------------------------------------------ */
    /* Таблица                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Строка по токену ссылки — поиском по уникальному индексу хеша.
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
            static::log('[pbAuth] Запрос входа из письма не прочитан: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Тратит строку: true — этот вызов её и потратил. Условный UPDATE, так что
     * из двух параллельных запросов с одним токеном вход получает один.
     */
    public static function consume(int $id, int $now): bool
    {
        if ($id <= 0) {
            return false;
        }

        try {
            return (int)static::query()
                ->where('id', $id)
                ->whereNull('used_at')
                ->where('expires_at', '>', $now)
                ->update(['used_at' => $now]) === 1;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Запрос входа из письма {$id} не потрачен: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Новый запрос: чистка просроченных (не больше PRUNE_LIMIT за раз),
     * удаление прежних запросов пользователя, запись. Возвращает
     * ['id', 'token', 'code'] для письма и сессии или null.
     */
    public static function issue(int $userId, string $userAgent, string $ip, int $now, int $expires): ?array
    {
        if ($userId <= 0 || $expires <= $now) {
            return null;
        }

        $token = Token::generate();
        $code = static::generateCode();
        $tokenHash = Token::hash($token);

        try {
            static::prune($now);
            static::query()->where('user_id', $userId)->delete();
            $id = (int)static::query()->insertGetId([
                'user_id' => $userId,
                'token_hash' => $tokenHash,
                'code_hash' => static::codeHash($code, $tokenHash),
                'attempts' => 0,
                'ip' => LoginLog::cleanIp($ip),
                'user_agent' => LoginLog::clip($userAgent, LoginLog::USER_AGENT_LENGTH),
                'created_at' => $now,
                'expires_at' => $expires,
                'used_at' => null,
            ]);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Запрос входа из письма пользователя {$userId} не записан: " . $e->getMessage());

            return null;
        }

        return $id > 0 ? ['id' => $id, 'token' => $token, 'code' => $code] : null;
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
     * Гасит все запросы пользователя. Сколько было. Возможность выключена —
     * таблица не трогается.
     */
    public static function forgetAll(int $userId): int
    {
        if ($userId <= 0 || !static::enabled()) {
            return 0;
        }

        try {
            return (int)static::query()->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Запросы входа из письма пользователя {$userId} не погашены: " . $e->getMessage());

            return 0;
        }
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
