<?php

namespace Boshnik\PbAuth\Support;

/**
 * Проверка пароля по базе утечек Pwned Passwords — диапазонным запросом.
 *
 * Наружу уходят только первые пять знаков SHA-1 пароля (k-анонимность):
 * сервис отвечает списком хвостов всех хешей с этим началом, и совпадение
 * ищется здесь. Ни пароль, ни полный хеш никуда не отправляются и нигде не
 * пишутся — ни в базу, ни в лог. `Add-Padding: true` добивает ответ
 * строками с нулём, чтобы его размер не выдавал начало хеша; такие строки
 * находкой не считаются.
 *
 * Сбой сервиса никому не мешает (fail-open): count() отвечает null, и пароль
 * принимается. После сбоя проверки на PAUSE секунд пропускаются без похода
 * наружу (кэш MODX), чтобы каждая регистрация и каждый вход не ждали
 * таймаут. Сбой — одна строка в лог MODX, без пароля, хеша и адреса запроса.
 *
 * Новый пароль (регистрация, сброс, смена) проверяет
 * AuthController::passwordLeakError(). Уже заданный — при входе паролем
 * (`password_leak_check_on_login`), один раз на пароль: в `pba_user_state`
 * лежит отпечаток сохранённого хеша (fingerprint()) и результат. Отпечаток
 * совпал — наружу не ходим; сменили пароль хоть менеджером — отпечаток
 * разошёлся, и следующий вход проверит снова.
 *
 * Транспорт подменяется через `$transport` — так тесты не ходят в сеть.
 */
class PasswordLeak
{
    public const DEFAULT_ENDPOINT = 'https://api.pwnedpasswords.com/range/';
    public const DEFAULT_THRESHOLD = 1;
    public const DEFAULT_TIMEOUT = 2;
    public const PREFIX_LENGTH = 5;
    /** Сколько секунд после сбоя не ходить наружу. */
    public const PAUSE = 300;
    public const CACHE_KEY = 'pbauth/password_leak_pause';
    public const USER_AGENT = 'pbAuth-password-check';

    /**
     * Подмена запроса: `fn(string $url, array $headers, int $timeout): ?array`,
     * ответ — `['status' => int, 'body' => string]` или null при сбое сети.
     *
     * @var callable|null
     */
    public static $transport = null;

    /** Пауза до этого момента, прочитанная в этом процессе; null — не читали. */
    protected static ?int $pausedUntil = null;

    /* ------------------------------------------------------------------ */
    /* Настройки                                                           */
    /* ------------------------------------------------------------------ */

    public static function enabled(): bool
    {
        return (bool)Config::get('password_leak_check', false);
    }

    /**
     * Проверка при входе — только вместе с основной настройкой.
     */
    public static function onLoginEnabled(): bool
    {
        return static::enabled() && (bool)Config::get('password_leak_check_on_login', false);
    }

    /**
     * С какого числа вхождений пароль слит; меньше одного не бывает.
     */
    public static function threshold(): int
    {
        return max(1, (int)Config::get('password_leak_threshold', static::DEFAULT_THRESHOLD));
    }

    /**
     * Секунды на соединение и на весь ответ, от одной до десяти.
     */
    public static function timeout(): int
    {
        return min(10, max(1, (int)Config::get('password_leak_timeout', static::DEFAULT_TIMEOUT)));
    }

    public static function endpoint(): string
    {
        $endpoint = trim((string)Config::get('password_leak_endpoint', static::DEFAULT_ENDPOINT));

        return $endpoint !== '' ? $endpoint : static::DEFAULT_ENDPOINT;
    }

    /* ------------------------------------------------------------------ */
    /* Решения без MODX                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Первые пять знаков SHA-1 — то, что уходит наружу.
     */
    public static function prefix(string $password): string
    {
        return substr(strtoupper(sha1($password)), 0, static::PREFIX_LENGTH);
    }

    /**
     * Адрес диапазона: `endpoint` плюс пять знаков.
     */
    public static function url(string $prefix): string
    {
        return rtrim(static::endpoint(), '/') . '/' . $prefix;
    }

    /**
     * Разбор ответа: сколько раз встречается хеш с этим хвостом. 0 — нет в
     * базе (или только строкой набивки); null — ответ не разобрался: пустой
     * или с чужой строкой (страница ошибки, обрезанный ответ).
     */
    public static function parse(string $body, string $suffix): ?int
    {
        $suffix = strtoupper($suffix);
        $found = 0;
        $lines = 0;

        foreach (preg_split('/\r\n|\n|\r/', $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (!preg_match('/^([0-9A-Fa-f]{35}):(\d+)$/', $line, $m)) {
                return null;
            }

            $lines++;
            if (strtoupper($m[1]) === $suffix) {
                $found = max($found, (int)$m[2]);
            }
        }

        return $lines > 0 ? $found : null;
    }

    /**
     * Слит ли пароль с таким числом вхождений.
     */
    public static function leaked(?int $count, int $threshold): bool
    {
        return $count !== null && $count >= max(1, $threshold);
    }

    /**
     * Отпечаток сохранённого пароля: sha256 от колонок `password` и `salt`
     * пользователя MODX. Не пароль и не его SHA-1 — из него ничего не узнать,
     * а сменился пароль — сменился и отпечаток.
     */
    public static function fingerprint(string $hash, string $salt = ''): string
    {
        return hash('sha256', $hash . "\0" . $salt);
    }

    /* ------------------------------------------------------------------ */
    /* Запрос                                                              */
    /* ------------------------------------------------------------------ */

    /**
     * Сколько раз пароль встречается в утечках; null — узнать не удалось
     * (сервис не ответил, ответил не 200, ответ не разобрался, идёт пауза
     * после сбоя). Настройку не смотрит — это делают вызывающие.
     */
    public static function count(string $password): ?int
    {
        if ($password === '' || static::paused()) {
            return null;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, static::PREFIX_LENGTH);

        try {
            $response = static::fetch(static::url($prefix), [
                'Add-Padding: true',
                'User-Agent: ' . static::USER_AGENT,
            ], static::timeout());
        } catch (\Throwable $e) {
            $response = null;
        }

        if (!is_array($response)) {
            static::fail('нет ответа');

            return null;
        }

        $status = (int)($response['status'] ?? 0);
        if ($status !== 200) {
            static::fail('HTTP ' . $status);

            return null;
        }

        $count = static::parse((string)($response['body'] ?? ''), substr($hash, static::PREFIX_LENGTH));
        if ($count === null) {
            static::fail('ответ не разобран');
        }

        return $count;
    }

    /**
     * Новый пароль отклонить: проверка включена и пароль точно слит. Сбой
     * сервиса — false.
     */
    public static function rejects(string $password): bool
    {
        return static::enabled() && static::leaked(static::count($password), static::threshold());
    }

    /* ------------------------------------------------------------------ */
    /* Проверка при входе                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * После того как пароль сверен: проверить его, если этот пароль ещё не
     * проверяли. Сервис не ответил — ничего не пишем, следующий вход
     * попробует снова. Сбой базы (миграция ещё не прошла) вход не ломает.
     */
    public static function checkOnLogin($user, string $password): void
    {
        if (!static::onLoginEnabled() || !$user || $password === '') {
            return;
        }

        $userId = (int)$user->get('id');
        if ($userId <= 0) {
            return;
        }

        try {
            $fingerprint = static::fingerprint((string)$user->get('password'), (string)$user->get('salt'));
            if (UserState::passwordLeakFingerprint($userId) === $fingerprint || !UserState::available()) {
                return;
            }

            $count = static::count($password);
            if ($count === null) {
                return;
            }

            UserState::savePasswordLeak($userId, $fingerprint, static::leaked($count, static::threshold()));
        } catch (\Throwable $e) {
            static::log('[pbAuth] Не записан результат проверки пароля по базе утечек у пользователя ' . $userId . ': ' . $e->getMessage());
        }
    }

    /**
     * Показать ли предупреждение: при входе этот самый пароль нашёлся в
     * утечках. Отпечаток сверяется с текущим хешем — пароль, сменённый мимо
     * pbAuth, предупреждения не держит.
     */
    public static function flagged($user): bool
    {
        if (!static::onLoginEnabled() || !$user) {
            return false;
        }

        $userId = (int)$user->get('id');
        if ($userId <= 0) {
            return false;
        }

        try {
            $state = UserState::passwordLeak($userId);
        } catch (\Throwable $e) {
            return false;
        }

        return $state['leaked']
            && $state['fingerprint'] !== ''
            && hash_equals($state['fingerprint'], static::fingerprint((string)$user->get('password'), (string)$user->get('salt')));
    }

    /**
     * Пароль сменён или сброшен через pbAuth: отметка снимается.
     */
    public static function forget(int $userId): void
    {
        // Выключенная проверка отметку не показывает, а включённая заново
        // сверит отпечаток: снимать нечего, базу не трогаем.
        if (!static::onLoginEnabled()) {
            return;
        }

        try {
            UserState::clearPasswordLeak($userId);
        } catch (\Throwable $e) {
            static::log('[pbAuth] Не снята отметка проверки пароля по базе утечек у пользователя ' . $userId . ': ' . $e->getMessage());
        }
    }

    /* ------------------------------------------------------------------ */
    /* Предохранитель и транспорт                                          */
    /* ------------------------------------------------------------------ */

    /**
     * Идёт ли пауза после сбоя.
     */
    public static function paused(?int $now = null): bool
    {
        $now = $now ?? time();

        if (static::$pausedUntil === null) {
            $cached = static::cache()?->get(static::CACHE_KEY);
            static::$pausedUntil = is_numeric($cached) ? (int)$cached : 0;
        }

        return static::$pausedUntil > $now;
    }

    /**
     * Сбой: строка в лог и пауза.
     */
    protected static function fail(string $reason): void
    {
        static::$pausedUntil = time() + static::PAUSE;
        static::cache()?->set(static::CACHE_KEY, static::$pausedUntil, static::PAUSE);

        $host = (string)parse_url(static::endpoint(), PHP_URL_HOST);
        static::log('[pbAuth] Проверка пароля по базе утечек недоступна (' . $host . ': ' . $reason . '), следующие ' . static::PAUSE . ' с пароли принимаются без проверки');
    }

    /**
     * Забывает паузу, прочитанную в этом процессе (тесты, долгие процессы).
     */
    public static function flush(): void
    {
        static::$pausedUntil = null;
    }

    protected static function fetch(string $url, array $headers, int $timeout): ?array
    {
        if (static::$transport !== null) {
            return (static::$transport)($url, $headers, $timeout);
        }

        if (!function_exists('curl_init')) {
            return null;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if (!is_string($body)) {
            return null;
        }

        return ['status' => $status, 'body' => $body];
    }

    protected static function cache(): ?object
    {
        if (!isset($GLOBALS['modx']) || !$GLOBALS['modx'] instanceof \modX) {
            return null;
        }

        $cache = $GLOBALS['modx']->getCacheManager();

        return is_object($cache) ? $cache : null;
    }

    protected static function log(string $message): void
    {
        if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX) {
            $GLOBALS['modx']->log(\modX::LOG_LEVEL_ERROR, $message);
        }
    }
}
