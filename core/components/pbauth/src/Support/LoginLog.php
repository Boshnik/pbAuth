<?php

namespace Boshnik\PbAuth\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Единственное место, которое читает и пишет журнал входов `pba_login_log`.
 *
 * Пишется только то, что касается существующего пользователя: удачный вход
 * любым путём (и ключом доступа), неверный пароль, неверный код второго фактора, вход менеджера
 * под пользователем, смена пароля, «выйти на всех устройствах», устройство
 * добавлено в доверенные и доверенные забыты, ключ доступа добавлен и
 * удалён. Попытки с
 * несуществующим логином не пишутся — это шум ботов, а не история аккаунта.
 *
 * Запись не должна ломать вход: таблицы может не быть (файлы залиты, миграция
 * ещё нет), база может отказать — тогда строка в лог MODX, и вход идёт дальше.
 *
 * Мимо моделей, через построитель запросов, по той же причине, что UserState:
 * запись идёт на каждом входе, а BaseModel PageBlocks сбрасывает кэш ответов.
 *
 * Чистка — без крона: удачный вход с вероятностью 1 из 100 удаляет строки
 * старше `login_log_days` одним DELETE по индексу `created_at`, не больше
 * PRUNE_LIMIT за раз. Отставший хвост дочистят следующие входы.
 */
class LoginLog
{
    public const TABLE = 'pba_login_log';

    public const LOGIN = 'login';
    public const LOGIN_FAILED = 'login_failed';
    public const TWO_FACTOR_FAILED = 'two_factor_failed';
    public const IMPERSONATE = 'impersonate';
    public const PASSWORD_CHANGED = 'password_changed';
    public const LOGOUT_EVERYWHERE = 'logout_everywhere';
    public const TRUSTED_DEVICE_ADDED = 'trusted_device_added';
    public const TRUSTED_DEVICES_FORGOTTEN = 'trusted_devices_forgotten';
    public const PASSKEY_ADDED = 'passkey_added';
    public const PASSKEY_REMOVED = 'passkey_removed';

    public const METHOD_PASSWORD = 'password';
    public const METHOD_TWO_FACTOR = 'two_factor';
    public const METHOD_VERIFY_EMAIL = 'verify_email';
    public const METHOD_RESET_PASSWORD = 'reset_password';
    public const METHOD_PROFILE = 'profile';
    public const METHOD_SOCIAL = 'social:';
    /** Шаг кода пропущен: вход с доверенного устройства (Support\TrustedDevices). */
    public const METHOD_TRUSTED_DEVICE = 'trusted_device';
    /** Вход из письма (Support\EmailLogin): ссылкой. */
    public const METHOD_EMAIL_LINK = 'email_link';
    /** Вход из письма, завершённый кодом второго фактора. */
    public const METHOD_EMAIL_LINK_TWO_FACTOR = 'email_link_two_factor';
    /** Вход из письма: кодом. */
    public const METHOD_EMAIL_CODE = 'email_code';
    /** Вход кодом из письма, завершённый кодом второго фактора. */
    public const METHOD_EMAIL_CODE_TWO_FACTOR = 'email_code_two_factor';
    /** Вход ключом доступа (Support\Passkeys). */
    public const METHOD_PASSKEY = 'passkey';
    /** Вход ключом доступа, завершённый кодом второго фактора (`passkey_two_factor`). */
    public const METHOD_PASSKEY_TWO_FACTOR = 'passkey_two_factor';

    public const IP_LENGTH = 45;
    public const USER_AGENT_LENGTH = 255;
    public const METHOD_LENGTH = 64;
    public const PRUNE_CHANCE = 100;
    public const PRUNE_LIMIT = 1000;
    public const DEFAULT_DAYS = 90;

    public static function enabled(): bool
    {
        return (bool)Config::get('login_log_enabled', true);
    }

    /**
     * Способ входа, завершённого шагом кода второго фактора. `$first` —
     * чем человек прошёл первый шаг (запоминается в ожидании кода): у входа
     * из письма свой способ, у пароля и прочих — `two_factor`, как прежде.
     */
    public static function afterTwoFactor(string $first): string
    {
        $map = [
            static::METHOD_EMAIL_LINK => static::METHOD_EMAIL_LINK_TWO_FACTOR,
            static::METHOD_EMAIL_CODE => static::METHOD_EMAIL_CODE_TWO_FACTOR,
            static::METHOD_PASSKEY => static::METHOD_PASSKEY_TWO_FACTOR,
        ];

        if (str_starts_with($first, static::METHOD_SOCIAL)) {
            return $first;
        }

        return $map[$first] ?? static::METHOD_TWO_FACTOR;
    }

    /**
     * Вход из письма — способ, который доверенное устройство не перекрывает
     * (AuthController::recordLogin()): «ссылка из письма» говорит о входе
     * больше, чем «доверенное устройство».
     */
    public static function isEmailMethod(string $method): bool
    {
        return str_starts_with($method, 'email_');
    }

    /**
     * То же для ключа доступа: «ключ доступа» доверенное устройство тоже не
     * перекрывает (шаг кода после ключа бывает при `passkey_two_factor`).
     */
    public static function isPasskeyMethod(string $method): bool
    {
        return $method === static::METHOD_PASSKEY || $method === static::METHOD_PASSKEY_TWO_FACTOR;
    }

    public static function days(): int
    {
        return max(0, (int)Config::get('login_log_days', static::DEFAULT_DAYS));
    }

    /**
     * Пишет событие. IP и User-Agent по умолчанию — текущего запроса.
     */
    public static function record(int $userId, string $event, string $method = '', ?string $ip = null, ?string $userAgent = null): void
    {
        if ($userId <= 0 || !static::enabled()) {
            return;
        }

        try {
            $now = time();
            static::query()->insert(static::row(
                $userId,
                $event,
                $method,
                $ip ?? SecurityNotice::clientIp(),
                $userAgent ?? (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
                $now
            ));

            if ($event === static::LOGIN && random_int(1, static::PRUNE_CHANCE) === 1) {
                static::prune(static::days(), $now);
            }
        } catch (\Throwable $e) {
            static::log("[pbAuth] Журнал входов: событие {$event} пользователя {$userId} не записано: " . $e->getMessage());
        }
    }

    /**
     * Строка таблицы. Всё, что пришло от клиента, обрезается по ширине
     * колонки: User-Agent бывает и на несколько килобайт.
     */
    public static function row(int $userId, string $event, string $method, string $ip, string $userAgent, int $time): array
    {
        return [
            'user_id' => $userId,
            'event' => static::clip($event, 32),
            'method' => static::clip($method, static::METHOD_LENGTH),
            'ip' => static::cleanIp($ip),
            'user_agent' => static::clip($userAgent, static::USER_AGENT_LENGTH),
            'created_at' => max(0, $time),
        ];
    }

    /**
     * Без управляющих символов и не длиннее `$length` знаков (не байт:
     * ширина колонки в utf8mb4 — в знаках). Битый UTF-8 вычищается.
     */
    public static function clip(string $value, int $length): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }

        $value = trim((string)preg_replace('~[\x00-\x1F\x7F]+~u', ' ', $value));

        return mb_substr($value, 0, max(0, $length), 'UTF-8');
    }

    /**
     * Валидный IP или пустая строка. `Request::ip()` и так отдаёт только
     * валидный, но адрес можно передать и руками.
     */
    public static function cleanIp(string $ip): string
    {
        $ip = trim($ip);

        return filter_var($ip, FILTER_VALIDATE_IP) && strlen($ip) <= static::IP_LENGTH ? $ip : '';
    }

    /**
     * Граница срока: строки раньше неё удаляются. 0 — хранить вечно.
     */
    public static function cutoff(int $days, int $now): int
    {
        return $days > 0 ? max(0, $now - $days * 86400) : 0;
    }

    /**
     * Удаляет строки старше срока, не больше `$limit` за раз. Сколько удалено.
     */
    public static function prune(int $days, int $now, int $limit = self::PRUNE_LIMIT): int
    {
        $cutoff = static::cutoff($days, $now);
        if ($cutoff <= 0) {
            return 0;
        }

        return (int)static::query()
            ->where('created_at', '<', $cutoff)
            ->limit(max(1, $limit))
            ->delete();
    }

    /**
     * Последние записи пользователя, новые сверху.
     */
    public static function recent(int $userId, int $limit = 20): array
    {
        if ($userId <= 0) {
            return [];
        }

        try {
            $rows = static::query()
                ->where('user_id', $userId)
                ->orderBy('created_at', 'desc')
                ->orderBy('id', 'desc')
                ->limit(max(1, $limit))
                ->get();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Журнал входов пользователя {$userId} не прочитан: " . $e->getMessage());

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = (array)$row;
        }

        return $result;
    }

    /**
     * Удаляет журнал пользователя: после удаления аккаунта.
     */
    public static function forget(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            static::query()->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Журнал входов пользователя {$userId} не удалён: " . $e->getMessage());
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
