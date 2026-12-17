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
 * Решения (pending(), linkVerdict(), codeVerdict()) — без MODX: их проверяет tests/email-login.php.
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
    /** Ссылки нет, она просрочена или использована; код неверный. */
    public const INVALID = 'invalid';
    /** Промахов кода набралось на предел: запрос погашен. */
    public const TOO_MANY = 'too_many';
    /** Запроса для кода нет, он просрочен или потрачен. */
    public const EXPIRED = 'expired';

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

    /**
     * Код как его ввели: без пробелов и дефисов. Шесть цифр — или пустая
     * строка (не наш код; промах считается так же).
     */
    public static function normalizeCode(string $code): string
    {
        $code = (string)preg_replace('~[\s\-]+~u', '', $code);

        return preg_match('~^\d{' . static::CODE_LENGTH . '}\z~', $code) === 1 ? $code : '';
    }

    public static function codeMatches(?array $row, string $code): bool
    {
        $code = static::normalizeCode($code);
        $hash = (string)($row['code_hash'] ?? '');
        $tokenHash = (string)($row['token_hash'] ?? '');

        return $code !== '' && $hash !== '' && $tokenHash !== ''
            && hash_equals($hash, static::codeHash($code, $tokenHash));
    }

    /**
     * Строка-пустышка для запроса незнакомой почты: живёт столько же, сколько
     * запись в сессии, промахи берёт оттуда, код не подходит никакой. С ней
     * codeVerdict() отвечает так же, как на настоящий запрос с неверным
     * кодом, вплоть до предела промахов.
     */
    public static function dummyRow(array $pending): array
    {
        return [
            'id' => -1,
            'token_hash' => '',
            'code_hash' => '',
            'attempts' => max(0, (int)($pending['attempts'] ?? 0)),
            'expires_at' => (int)($pending['expires'] ?? 0),
            'used_at' => null,
        ];
    }

    /**
     * Что делать с кодом. `$row` — строка запроса этого браузера (или
     * dummyRow()), `attempts` — промахи до этой попытки.
     *
     * INVALID — промах; TOO_MANY — промахов набралось `$max` (этот был
     * последним или предел уже выбран): запрос гасится целиком, вместе со
     * ссылкой; EXPIRED — запроса нет, он просрочен или потрачен; LOGIN — код
     * верный. `$max` 0 — без предела.
     */
    public static function codeVerdict(?array $row, string $code, int $now, int $max): string
    {
        $live = $row !== null
            && (int)($row['id'] ?? 0) !== 0
            && ($row['used_at'] ?? null) === null
            && (int)($row['expires_at'] ?? 0) > $now;

        if (!$live) {
            return static::EXPIRED;
        }

        $attempts = (int)($row['attempts'] ?? 0);
        if ($max > 0 && $attempts >= $max) {
            return static::TOO_MANY;
        }

        if (static::codeMatches($row, $code)) {
            return static::LOGIN;
        }

        return $max > 0 && $attempts + 1 >= $max ? static::TOO_MANY : static::INVALID;
    }

    public static function attempts(): int
    {
        return max(0, (int)Config::get('email_login_attempts', static::DEFAULT_ATTEMPTS));
    }

    /* ------------------------------------------------------------------ */
    /* Таблица                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Строка по id — запрос, который запомнила сессия.
     */
    public static function findById(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        try {
            $row = static::query()->where('id', $id)->first();

            return $row ? (array)$row : null;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Запрос входа из письма {$id} не прочитан: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Попытка кода по запросу `$id`: [вердикт codeVerdict(), строка или null].
     *
     * Попытка засчитывается до сверки условным UPDATE (`attempts < $max` и
     * запрос жив) — параллельные запросы не проскочат предел, сверок не будет
     * больше `$max`. Верный код тратит строку тем же условным UPDATE, что и
     * ссылка; промах, выбравший предел, гасит её — ссылка тоже умирает.
     */
    public static function useCode(int $id, string $code, int $max, int $now): array
    {
        $row = static::findById($id);
        $verdict = static::codeVerdict($row, $code, $now, $max);

        if ($verdict === static::EXPIRED) {
            return [static::EXPIRED, null];
        }

        if ($max > 0 && (int)$row['attempts'] >= $max) {
            static::kill($id, $now);

            return [static::TOO_MANY, null];
        }

        if (!static::countAttempt($id, $now, $max)) {
            $again = static::findById($id);
            $state = static::codeVerdict($again, '', $now, $max);
            if ($state !== static::EXPIRED) {
                static::kill($id, $now);
                $state = static::TOO_MANY;
            }

            return [$state, null];
        }

        if ($verdict === static::LOGIN) {
            return static::consume($id, $now) ? [static::LOGIN, $row] : [static::EXPIRED, null];
        }

        if ($verdict === static::TOO_MANY) {
            static::kill($id, $now);
        }

        return [$verdict, null];
    }

    /**
     * Засчитывает попытку кода: true — засчитана, запрос жив и предел не
     * выбран.
     */
    public static function countAttempt(int $id, int $now, int $max): bool
    {
        try {
            $query = static::query()
                ->where('id', $id)
                ->whereNull('used_at')
                ->where('expires_at', '>', $now);

            if ($max > 0) {
                $query->where('attempts', '<', $max);
            }

            return (int)$query->increment('attempts') === 1;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Попытка кода входа из письма {$id} не засчитана: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Гасит запрос: ни ссылка, ни код больше не сработают.
     */
    public static function kill(int $id, int $now): void
    {
        try {
            static::query()->where('id', $id)->whereNull('used_at')->update(['used_at' => $now]);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Запрос входа из письма {$id} не погашен: " . $e->getMessage());
        }
    }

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
     * Гасит все запросы пользователя. Сколько было. При `$force = true`
     * (удаление аккаунта) чистит таблицу, даже если возможность выключена.
     */
    public static function forgetAll(int $userId, bool $force = false): int
    {
        if ($userId <= 0 || (!$force && !static::enabled())) {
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
