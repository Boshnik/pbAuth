<?php

namespace Boshnik\PbAuth\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Единственное место, которое читает и пишет `pba_user_state`.
 *
 * Здесь лежит служебное состояние pbAuth у пользователя: второй фактор,
 * закреплённая сессия, признак «вошёл только соцсетью», момент «выйти на
 * всех устройствах», отпечаток пароля, проверенного по базе утечек,
 * идентификатор пользователя для ключей доступа. Раньше
 * всё это жило в `modx_user_attributes.extended` под ключом `pbauth`, было видно в
 * менеджере и откатывалось сохранением давно открытой формы пользователя.
 * Переносит миграция `10000000000001_create_pba_user_state_table`.
 *
 * Мимо моделей, через построитель запросов: строка пишется при каждом входе,
 * а BaseModel PageBlocks на каждой записи сбрасывает кэш ответов.
 *
 * Изменения, где важна гонка, — условные: интервал TOTP и резервный код
 * принимаются, только если строка в базе всё ещё такая, какой её прочитали.
 * Иначе два параллельных запроса с одним и тем же кодом прошли бы оба.
 *
 * Прочитанная строка запоминается до конца процесса: страница второго фактора
 * и проверка кода спрашивают её по три-четыре раза, а «один вход» — на каждом
 * запросе сайта. Любая запись через этот класс запись пользователя забывает,
 * в том числе условная, которая ничего не изменила. Решение о приёме кода
 * по-прежнему принимает условный UPDATE, а не запомненное значение. Между
 * запросами ничего не хранится; долгим процессам (крон) — flush().
 */
class UserState
{
    public const TABLE = 'pba_user_state';

    /** @var array<int, array|false> строка или false — строки нет */
    protected static $rows = [];

    /** Таблица недоступна (миграция не прошла) — избегаем лишних обращений. */
    protected static bool $unavailable = false;

    public static function available(): bool
    {
        return !static::$unavailable;
    }

    /**
     * Строка состояния или null, если её нет.
     */
    public static function row(int $userId): ?array
    {
        if ($userId <= 0 || static::$unavailable) {
            return null;
        }

        if (!array_key_exists($userId, static::$rows)) {
            try {
                $row = static::query()->where('user_id', $userId)->first();
                static::$rows[$userId] = $row ? (array)$row : false;
            } catch (\Throwable $e) {
                static::$unavailable = true;
                static::log("[pbAuth] Состояние пользователя {$userId} не прочитано: " . $e->getMessage());

                return null;
            }
        }

        return static::$rows[$userId] ?: null;
    }

    /**
     * Забывает прочитанное: одного пользователя или всех.
     */
    public static function flush(?int $userId = null): void
    {
        if ($userId === null) {
            static::$rows = [];
            static::$unavailable = false;

            return;
        }

        unset(static::$rows[$userId]);
    }

    /* ------------------------------------------------------------------ */
    /* Второй фактор                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Состояние TOTP в прежнем виде (`secret`, `enabled`, `confirmed_at`,
     * `last_counter`, `backup`) или пустой массив.
     */
    public static function totp(int $userId): array
    {
        $row = static::row($userId);
        if (!$row || empty($row['totp_secret'])) {
            return [];
        }

        return [
            'secret' => (string)$row['totp_secret'],
            'enabled' => (bool)$row['totp_enabled'],
            'confirmed_at' => (int)$row['totp_confirmed_at'],
            'last_counter' => (int)$row['totp_last_counter'],
            'backup' => static::decodeCodes($row['backup_codes'] ?? null),
        ];
    }

    /**
     * Записывает состояние TOTP целиком; null — выключить и забыть секрет.
     */
    public static function saveTotp(int $userId, ?array $state): void
    {
        if ($state === null) {
            // Выключать нечего — строку ради этого не заводим.
            static::updateExisting($userId, [
                'totp_secret' => null,
                'totp_enabled' => 0,
                'totp_confirmed_at' => 0,
                'totp_last_counter' => 0,
                'backup_codes' => null,
            ]);

            return;
        }

        static::update($userId, [
            'totp_secret' => (string)($state['secret'] ?? ''),
            'totp_enabled' => !empty($state['enabled']) ? 1 : 0,
            'totp_confirmed_at' => max(0, (int)($state['confirmed_at'] ?? 0)),
            'totp_last_counter' => max(0, (int)($state['last_counter'] ?? 0)),
            'backup_codes' => static::encodeCodes((array)($state['backup'] ?? [])),
        ]);
    }

    /**
     * Принимает интервал TOTP, только если он новее записанного. true — этот
     * запрос интервал и занял; false — его уже принял кто-то другой.
     */
    public static function advanceCounter(int $userId, int $counter): bool
    {
        static::flush($userId);

        return static::query()
            ->where('user_id', $userId)
            ->whereNotNull('totp_secret')
            ->where('totp_last_counter', '<', $counter)
            ->update(['totp_last_counter' => $counter]) === 1;
    }

    /**
     * Заменяет список резервных кодов, только если в базе всё ещё `$expected`.
     * true — замена прошла: использованный код вычеркнул именно этот запрос.
     */
    public static function replaceCodes(int $userId, array $expected, array $codes): bool
    {
        static::flush($userId);

        return static::query()
            ->where('user_id', $userId)
            ->whereNotNull('totp_secret')
            ->where('backup_codes', static::encodeCodes($expected))
            ->update(['backup_codes' => static::encodeCodes($codes)]) === 1;
    }

    /**
     * Новый список резервных кодов взамен прежнего, только если проверка
     * включена. Остальное состояние не трогается: записанное целиком из
     * прочитанного, оно вернуло бы интервал TOTP, принятый с тех пор другим
     * запросом, или включило бы проверку, выключенную тем временем.
     */
    public static function resetCodes(int $userId, array $codes): bool
    {
        static::flush($userId);

        return static::query()
            ->where('user_id', $userId)
            ->whereNotNull('totp_secret')
            ->update(['backup_codes' => static::encodeCodes($codes)]) === 1;
    }

    /* ------------------------------------------------------------------ */
    /* Один вход на учётную запись                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Хеш закреплённой сессии или пустая строка.
     */
    public static function sessionHash(int $userId): string
    {
        return (string)(static::row($userId)['session_hash'] ?? '');
    }

    /**
     * Закрепляет сессию. В базе — sha256 идентификатора: сам идентификатор —
     * это ключ к чужой сессии, хранить его рядом с пользователем незачем.
     */
    public static function claimSession(int $userId, string $sessionId): void
    {
        static::update($userId, ['session_hash' => $sessionId !== '' ? static::hashSession($sessionId) : null]);
    }

    public static function hashSession(string $sessionId): string
    {
        return hash('sha256', $sessionId);
    }

    /**
     * Совпадает ли сессия с закреплённой хешем.
     */
    public static function sessionMatches(string $storedHash, string $sessionId): bool
    {
        return $storedHash !== '' && $sessionId !== '' && hash_equals($storedHash, static::hashSession($sessionId));
    }

    /* ------------------------------------------------------------------ */
    /* Выйти на всех устройствах                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Момент, раньше которого сессии пользователя недействительны; 0 — нет.
     * Без строки и без колонки (миграция ещё не прошла) — 0.
     */
    public static function sessionsValidAfter(int $userId): int
    {
        return (int)(static::row($userId)['sessions_valid_after'] ?? 0);
    }

    public static function revokeSessions(int $userId, int $time): void
    {
        static::update($userId, ['sessions_valid_after' => max(0, $time)]);
    }

    /* ------------------------------------------------------------------ */
    /* Вход только через соцсеть                                           */
    /* ------------------------------------------------------------------ */

    public static function socialOnly(int $userId): bool
    {
        return !empty(static::row($userId)['social_only']);
    }

    public static function setSocialOnly(int $userId, bool $value): void
    {
        if (!$value) {
            static::updateExisting($userId, ['social_only' => 0]);

            return;
        }

        static::update($userId, ['social_only' => 1]);
    }

    /* ------------------------------------------------------------------ */
    /* Смена почты                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Откладывает новый адрес до подтверждения. Прежний запрос, если был,
     * заменяется: годна только последняя ссылка.
     */
    public static function requestEmailChange(int $userId, string $email, string $tokenHash, int $expires): void
    {
        static::update($userId, [
            'pending_email' => $email,
            'pending_email_token' => $tokenHash,
            'pending_email_expires' => max(0, $expires),
        ]);
    }

    public static function cancelEmailChange(int $userId): void
    {
        static::updateExisting($userId, static::noPendingEmail());
    }

    /**
     * Строка, ожидающая подтверждения по этому хешу, или null.
     */
    public static function findEmailChange(string $tokenHash): ?array
    {
        if ($tokenHash === '') {
            return null;
        }

        try {
            $row = static::query()->where('pending_email_token', $tokenHash)->first();

            return $row ? (array)$row : null;
        } catch (\Throwable $e) {
            static::log('[pbAuth] Запрос смены почты не прочитан: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Снимает запрос, только если в базе всё ещё этот токен. true — запрос
     * забрал именно этот вызов: два перехода по одной ссылке не применят
     * смену дважды, а новая ссылка, выданная тем временем, не пропадёт.
     */
    public static function takeEmailChange(int $userId, string $tokenHash): bool
    {
        static::flush($userId);

        return $userId > 0 && $tokenHash !== '' && static::query()
            ->where('user_id', $userId)
            ->where('pending_email_token', $tokenHash)
            ->update(static::noPendingEmail()) === 1;
    }

    protected static function noPendingEmail(): array
    {
        return [
            'pending_email' => null,
            'pending_email_token' => null,
            'pending_email_expires' => 0,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Пароль из утечек                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Отпечаток пароля, проверенного при входе (Support\PasswordLeak), или
     * пустая строка. Без строки и без колонки (миграция ещё не прошла) — пусто.
     */
    public static function passwordLeakFingerprint(int $userId): string
    {
        return (string)(static::row($userId)['password_leak_fingerprint'] ?? '');
    }

    /**
     * Результат проверки: `fingerprint` (пусто — не проверяли) и `leaked`.
     */
    public static function passwordLeak(int $userId): array
    {
        $row = static::row($userId);

        return [
            'fingerprint' => (string)($row['password_leak_fingerprint'] ?? ''),
            'leaked' => !empty($row['password_leaked']),
        ];
    }

    public static function savePasswordLeak(int $userId, string $fingerprint, bool $leaked): void
    {
        static::update($userId, [
            'password_leak_fingerprint' => $fingerprint !== '' ? $fingerprint : null,
            'password_leaked' => $leaked ? 1 : 0,
        ]);
    }

    /**
     * Снять отметку: пароль сменён или сброшен. Строки нет — нечего снимать.
     */
    public static function clearPasswordLeak(int $userId): void
    {
        static::updateExisting($userId, [
            'password_leak_fingerprint' => null,
            'password_leaked' => 0,
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Ключи доступа                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Идентификатор пользователя для WebAuthn (Support\Passkeys), base64url,
     * или пустая строка. Без строки и без колонки — пусто.
     */
    public static function passkeyHandle(int $userId): string
    {
        return (string)(static::row($userId)['passkey_handle'] ?? '');
    }

    /**
     * Записывает идентификатор, только если его ещё нет: из двух
     * параллельных первых записей остаётся одна.
     */
    public static function claimPasskeyHandle(int $userId, string $handle): void
    {
        if ($userId <= 0 || $handle === '') {
            return;
        }

        static::flush($userId);
        static::query()->insertOrIgnore(['user_id' => $userId]);
        static::query()->where('user_id', $userId)->whereNull('passkey_handle')->update(['passkey_handle' => $handle]);
    }

    /* ------------------------------------------------------------------ */

    /**
     * Удаляет строку пользователя: после удаления аккаунта.
     */
    public static function forget(int $userId): void
    {
        static::flush($userId);

        if ($userId > 0) {
            try {
                static::query()->where('user_id', $userId)->delete();
            } catch (\Throwable $e) {
                static::log("[pbAuth] Состояние пользователя {$userId} не удалено: " . $e->getMessage());
            }
        }
    }

    public static function encodeCodes(array $codes): string
    {
        return json_encode(array_values(array_filter($codes, 'is_string')));
    }

    public static function decodeCodes($value): array
    {
        $codes = is_string($value) ? json_decode($value, true) : null;

        return is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [];
    }

    /**
     * Строка создаётся или обновляется одним запросом (`upsert`).
     */
    protected static function update(int $userId, array $values): void
    {
        if ($userId <= 0) {
            return;
        }

        static::flush($userId);

        try {
            $query = static::query();
            if (method_exists($query, 'upsert')) {
                $query->upsert(
                    [array_merge(['user_id' => $userId], $values)],
                    ['user_id'],
                    array_keys($values)
                );

                return;
            }

            $query->insertOrIgnore(['user_id' => $userId]);
            static::query()->where('user_id', $userId)->update($values);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Состояние пользователя {$userId} не записано: " . $e->getMessage());
        }
    }

    /**
     * Запись только в существующую строку: нет строки — нечего и менять.
     * Без чтения перед записью — его ответ мог устареть.
     */
    protected static function updateExisting(int $userId, array $values): void
    {
        if ($userId <= 0) {
            return;
        }

        static::flush($userId);

        try {
            static::query()->where('user_id', $userId)->update($values);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Состояние пользователя {$userId} не обновлено: " . $e->getMessage());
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
