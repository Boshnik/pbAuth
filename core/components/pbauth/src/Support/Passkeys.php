<?php

namespace Boshnik\PbAuth\Support;

use Illuminate\Database\Capsule\Manager as DB;

/**
 * Ключи доступа (passkeys, WebAuthn): настройки, одноразовый challenge в
 * сессии, параметры для браузера и единственное место, которое читает и
 * пишет `pba_passkeys`.
 *
 * Проверку ответа браузера делает Support\WebAuthn, здесь — то, что вокруг:
 *
 * - challenge — 32 случайных байта в сессии вместе с назначением (добавление
 *   ключа или вход), пользователем и сроком (`passkey_timeout`). Гасится
 *   первой же проверкой, удачной или нет: повторить ответ браузера нельзя;
 * - `rpId` — хост запроса или `passkey_rp_id`; разрешённые origin —
 *   `https://<хост>` или `passkey_origins`. Ключ привязан к rpId, и строка
 *   его запоминает: ключ, заведённый под одним rpId, под другим не входит;
 * - идентификатор пользователя для WebAuthn (`user.id`, при входе —
 *   `userHandle`) — случайные 32 байта, по одному на пользователя, в
 *   `pba_user_state.passkey_handle`. Не id и не логин: браузер и менеджер
 *   паролей хранят его открыто, и по нему не должно быть видно, кто это.
 *
 * Ключи не зависят от пароля: смена и сброс пароля, «выйти на всех
 * устройствах», включение и выключение второго фактора их не трогают.
 * Удаляет ключ только сам человек — и AccountCleanup вместе с пользователем.
 *
 * Мимо моделей, через построитель запросов, как TrustedDevices: таблицы может
 * не быть (файлы залиты, миграция ещё нет) — строка в лог, ключей нет, вход
 * по ключу отвечает общим отказом. Выключено (`passkeys_enabled`) — таблица
 * не читается вовсе.
 */
class Passkeys
{
    public const TABLE = 'pba_passkeys';

    public const DEFAULT_LIMIT = 10;
    public const DEFAULT_TIMEOUT = 300;
    public const DEFAULT_FRESH_LOGIN = 600;
    public const NAME_LENGTH = 64;

    /** Назначение challenge. */
    public const REGISTER = 'register';
    public const LOGIN = 'login';

    /** Ключ сессии: ['register' => [...], 'login' => [...]]. */
    public const SESSION = 'pbauth.passkey';

    /** Транспорты, которые браузер называет в `getTransports()`. */
    public const TRANSPORTS = ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card'];

    /**
     * Плейсхолдеры MODX для шаблонов, которые рисует не контроллер pbAuth
     * (окно входа в шапке сайта): publishPlaceholders().
     */
    public const PLACEHOLDER = 'pbauth.passkey_login';
    public const PLACEHOLDER_OPTIONS = 'pbauth.passkey_login_options';
    public const PLACEHOLDER_SUBMIT = 'pbauth.passkey_login_submit';
    public const PLACEHOLDER_SCRIPT = 'pbauth.passkey_login_script';

    /* ------------------------------------------------------------------ */
    /* Настройки                                                           */
    /* ------------------------------------------------------------------ */

    public static function enabled(): bool
    {
        return (bool)Config::get('passkeys_enabled', false);
    }

    public static function limit(): int
    {
        return max(1, (int)Config::get('passkey_limit', static::DEFAULT_LIMIT));
    }

    /**
     * Сколько секунд у человека на диалог браузера; столько же живёт
     * challenge. От 30 секунд до 10 минут.
     */
    public static function timeout(): int
    {
        return min(600, max(30, (int)Config::get('passkey_timeout', static::DEFAULT_TIMEOUT)));
    }

    /**
     * Спрашивать ли код второго фактора после входа по ключу.
     */
    public static function twoFactor(): bool
    {
        return (bool)Config::get('passkey_two_factor', false);
    }

    /**
     * Сколько секунд после входа человеку без пароля и без второго фактора
     * можно добавить ключ без подтверждения (см. PasskeyController).
     */
    public static function freshLogin(): int
    {
        return max(60, (int)Config::get('passkey_fresh_login', static::DEFAULT_FRESH_LOGIN));
    }

    /**
     * rpId: `passkey_rp_id` или хост запроса без порта.
     */
    public static function rpId(string $host): string
    {
        $configured = strtolower(trim((string)Config::get('passkey_rp_id', '')));
        if ($configured !== '') {
            return $configured;
        }

        return static::hostName($host);
    }

    /**
     * Имя сайта в диалоге браузера: `passkey_rp_name` или `$siteName`.
     */
    public static function rpName(string $siteName): string
    {
        $name = trim((string)Config::get('passkey_rp_name', ''));
        if ($name === '') {
            $name = trim($siteName);
        }

        return $name !== '' ? $name : 'MODX';
    }

    /**
     * Разрешённые origin: `passkey_origins` (список или строка через
     * запятую) либо `https://<хост>`; для `localhost` ещё и http. Значения,
     * которые не origin или не https (кроме localhost), отбрасываются.
     */
    public static function origins(string $host, $configured = null): array
    {
        $configured = func_num_args() > 1 ? $configured : Config::get('passkey_origins', []);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        $origins = [];
        foreach ((array)$configured as $origin) {
            $origin = WebAuthn::normalizeOrigin(is_string($origin) ? trim($origin) : null);
            if ($origin !== null) {
                $origins[] = $origin;
            }
        }

        if ($origins === []) {
            $host = strtolower(trim($host));
            foreach (['https://' . $host, 'http://' . $host] as $origin) {
                $origin = WebAuthn::normalizeOrigin($origin);
                if ($origin !== null) {
                    $origins[] = $origin;
                }
            }
        }

        return array_values(array_unique($origins));
    }

    public static function hostName(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            return $host;
        }

        return (string)preg_replace('~:\d+\z~', '', $host);
    }

    /* ------------------------------------------------------------------ */
    /* Challenge                                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Новый challenge назначения `$purpose` (REGISTER или LOGIN) в сессии;
     * прежний того же назначения пропадает. Возвращает байты.
     */
    public static function issueChallenge(string $purpose, int $userId, string $rpId, ?int $now = null): string
    {
        $challenge = WebAuthn::challenge();

        $_SESSION[static::SESSION][$purpose] = [
            'challenge' => WebAuthn::base64urlEncode($challenge),
            'user' => $userId,
            'rp_id' => $rpId,
            'expires' => ($now ?? time()) + static::timeout(),
        ];

        return $challenge;
    }

    /**
     * Забирает challenge назначения `$purpose`: из сессии он уходит в любом
     * случае. null — не выдавали, истёк, выдан другому пользователю или под
     * другой rpId.
     */
    public static function takeChallenge(string $purpose, int $userId, string $rpId, ?int $now = null): ?string
    {
        $entry = $_SESSION[static::SESSION][$purpose] ?? null;
        unset($_SESSION[static::SESSION][$purpose]);

        if (empty($_SESSION[static::SESSION])) {
            unset($_SESSION[static::SESSION]);
        }

        if (!is_array($entry)
            || (int)($entry['user'] ?? -1) !== $userId
            || (string)($entry['rp_id'] ?? '') !== $rpId
            || (int)($entry['expires'] ?? 0) < ($now ?? time())
        ) {
            return null;
        }

        return WebAuthn::base64urlDecode($entry['challenge'] ?? null);
    }

    /* ------------------------------------------------------------------ */
    /* Параметры для браузера                                              */
    /* ------------------------------------------------------------------ */

    /**
     * `publicKey` для `navigator.credentials.create()`. `$exclude` — уже
     * заведённые ключи (строки listFor()): браузер не даст завести второй
     * ключ на том же устройстве и скажет об этом.
     */
    public static function creationOptions(
        string $challenge,
        string $rpId,
        string $rpName,
        string $userHandle,
        string $userName,
        string $displayName,
        array $exclude
    ): array {
        $excludeCredentials = [];
        foreach ($exclude as $row) {
            $item = ['type' => 'public-key', 'id' => (string)($row['credential_id'] ?? '')];
            $transports = static::decodeTransports((string)($row['transports'] ?? ''));
            if ($transports) {
                $item['transports'] = $transports;
            }
            $excludeCredentials[] = $item;
        }

        return [
            'rp' => ['id' => $rpId, 'name' => $rpName],
            'user' => [
                'id' => WebAuthn::base64urlEncode($userHandle),
                'name' => $userName,
                'displayName' => $displayName !== '' ? $displayName : $userName,
            ],
            'challenge' => WebAuthn::base64urlEncode($challenge),
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => CoseKey::ES256],
                ['type' => 'public-key', 'alg' => CoseKey::RS256],
            ],
            'timeout' => static::timeout() * 1000,
            'attestation' => 'none',
            'excludeCredentials' => $excludeCredentials,
            'authenticatorSelection' => [
                'residentKey' => 'required',
                'requireResidentKey' => true,
                'userVerification' => 'required',
            ],
        ];
    }

    /**
     * `publicKey` для `navigator.credentials.get()`: без `allowCredentials` —
     * браузер сам предложит ключи этого сайта, логин вводить не надо.
     */
    public static function requestOptions(string $challenge, string $rpId): array
    {
        return [
            'challenge' => WebAuthn::base64urlEncode($challenge),
            'rpId' => $rpId,
            'timeout' => static::timeout() * 1000,
            'userVerification' => 'required',
        ];
    }

    /**
     * Вход ключом: найденная строка `$row` против ответа браузера
     * (`clientDataJSON`, `authenticatorData`, `signature`, `userHandle` —
     * байтами). `$ownerHandle` — идентификатор владельца ключа (userHandle()).
     * Ключ, заведённый под другим rpId, и чужой `userHandle` отклоняются до
     * подписи. Отказ — WebAuthnException, иначе — то, что вернул
     * WebAuthn::verifyAssertion().
     */
    public static function checkAssertion(array $row, string $ownerHandle, array $response, string $challenge, string $rpId, array $origins): array
    {
        if ((string)($row['rp_id'] ?? '') !== $rpId) {
            throw new WebAuthnException(WebAuthnException::RP_ID, 'ключ заведён под rpId ' . (string)($row['rp_id'] ?? ''));
        }

        $presented = (string)($response['userHandle'] ?? '');
        if ($ownerHandle === '' || $presented === '' || !hash_equals($ownerHandle, $presented)) {
            throw new WebAuthnException(WebAuthnException::KEY, 'userHandle не владельца ключа');
        }

        return WebAuthn::verifyAssertion(
            (string)($response['clientDataJSON'] ?? ''),
            (string)($response['authenticatorData'] ?? ''),
            (string)($response['signature'] ?? ''),
            $challenge,
            $rpId,
            $origins,
            (string)($row['public_key'] ?? ''),
            (int)($row['alg'] ?? 0),
            (int)($row['sign_count'] ?? 0)
        );
    }

    /* ------------------------------------------------------------------ */
    /* Пользователь для WebAuthn                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Байты `user.id` пользователя; нет — заводит (`$create`). Пустая строка
     * — нет и не завелось (таблицы нет).
     *
     * Заводится условной записью «где пусто»: два параллельных первых
     * добавления не разойдутся двумя разными идентификаторами.
     */
    public static function userHandle(int $userId, bool $create = false): string
    {
        if ($userId <= 0) {
            return '';
        }

        try {
            $handle = UserState::passkeyHandle($userId);
            if ($handle === '' && $create) {
                UserState::claimPasskeyHandle($userId, WebAuthn::base64urlEncode(random_bytes(32)));
                $handle = UserState::passkeyHandle($userId);
            }
        } catch (\Throwable $e) {
            static::log("[pbAuth] Идентификатор ключей доступа пользователя {$userId} не прочитан: " . $e->getMessage());

            return '';
        }

        return (string)WebAuthn::base64urlDecode($handle);
    }

    /* ------------------------------------------------------------------ */
    /* Таблица                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Строка ключа по идентификатору (байты) — поиском по уникальному
     * индексу хеша: сам идентификатор бывает до 1023 байт и в индекс не
     * влезает.
     */
    public static function find(string $credentialId): ?array
    {
        if (!static::enabled() || $credentialId === '' || strlen($credentialId) > WebAuthn::MAX_CREDENTIAL_ID) {
            return null;
        }

        try {
            $row = static::query()->where('credential_hash', static::credentialHash($credentialId))->first();
        } catch (\Throwable $e) {
            static::log('[pbAuth] Ключ доступа не прочитан: ' . $e->getMessage());

            return null;
        }

        if (!$row) {
            return null;
        }

        $row = (array)$row;

        return hash_equals((string)$row['credential_id'], WebAuthn::base64urlEncode($credentialId)) ? $row : null;
    }

    /**
     * Ключи пользователя, недавно использованные сверху.
     */
    public static function listFor(int $userId, bool $force = false): array
    {
        if ($userId <= 0 || (!$force && !static::enabled())) {
            return [];
        }

        try {
            $rows = static::query()
                ->where('user_id', $userId)
                ->orderBy('last_used_at', 'desc')
                ->orderBy('id', 'desc')
                ->get();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключи доступа пользователя {$userId} не прочитаны: " . $e->getMessage());

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $result[] = (array)$row;
        }

        return $result;
    }

    /**
     * Сколько ключей у пользователя (одним COUNT без вычитывания PEM).
     */
    public static function countFor(int $userId): int
    {
        if ($userId <= 0 || !static::enabled()) {
            return 0;
        }

        try {
            return (int)static::query()->where('user_id', $userId)->count();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Число ключей доступа пользователя {$userId} не прочитано: " . $e->getMessage());

            return 0;
        }
    }

    /**
     * Можно ли добавить пользователю ещё ключ (`passkey_limit`).
     */
    public static function underLimit(int $count): bool
    {
        return $count < static::limit();
    }

    /**
     * Переименовывает свой ключ доступа. true — ключ найден и переименован.
     */
    public static function rename(int $userId, int $id, string $name): bool
    {
        $name = static::cleanName($name);
        if ($userId <= 0 || $id <= 0 || $name === '' || !static::enabled()) {
            return false;
        }

        try {
            $row = static::query()->where('id', $id)->where('user_id', $userId)->first();
            if (!$row) {
                return false;
            }

            static::query()->where('id', $id)->where('user_id', $userId)->update(['name' => $name]);

            return true;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключ доступа {$id} пользователя {$userId} не переименован: " . $e->getMessage());

            return false;
        }
    }

    /**
     * Записывает проверенный ключ (результат WebAuthn::verifyRegistration()).
     * id строки или null: лимит, такой ключ уже есть, сбой базы.
     */
    public static function add(int $userId, array $credential, string $name, array $transports, string $rpId, ?int $now = null): ?int
    {
        if ($userId <= 0 || !static::enabled()) {
            return null;
        }

        $id = (string)($credential['credential_id'] ?? '');
        if ($id === '' || strlen($id) > WebAuthn::MAX_CREDENTIAL_ID) {
            return null;
        }

        try {
            if (!static::underLimit(static::countFor($userId))) {
                return null;
            }

            if (static::query()->where('credential_hash', static::credentialHash($id))->first()) {
                return null;
            }

            return (int)static::query()->insertGetId([
                'user_id' => $userId,
                'credential_hash' => static::credentialHash($id),
                'credential_id' => WebAuthn::base64urlEncode($id),
                'public_key' => (string)$credential['public_key'],
                'alg' => (int)$credential['alg'],
                'sign_count' => max(0, (int)($credential['sign_count'] ?? 0)),
                'transports' => static::encodeTransports($transports),
                'backup_eligible' => !empty($credential['backup_eligible']) ? 1 : 0,
                'backed_up' => !empty($credential['backed_up']) ? 1 : 0,
                'aaguid' => (string)($credential['aaguid'] ?? ''),
                'rp_id' => $rpId,
                'name' => static::cleanName($name),
                'created_at' => $now ?? time(),
                'last_used_at' => 0,
            ]);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключ доступа пользователя {$userId} не записан: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Вход ключом состоялся: новый счётчик, признак «синхронизирован» и
     * время использования.
     */
    public static function touch(int $id, int $signCount, bool $backedUp, ?int $now = null): void
    {
        if ($id <= 0) {
            return;
        }

        try {
            static::query()->where('id', $id)->update([
                'sign_count' => max(0, $signCount),
                'backed_up' => $backedUp ? 1 : 0,
                'last_used_at' => $now ?? time(),
            ]);
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключ доступа {$id} не обновлён: " . $e->getMessage());
        }
    }

    /**
     * Удаляет ключ пользователя — только свой. Строка удалённого ключа или
     * null, если такого у него нет.
     */
    public static function remove(int $userId, int $id, bool $force = false): ?array
    {
        if ($userId <= 0 || $id <= 0 || (!$force && !static::enabled())) {
            return null;
        }

        try {
            $row = static::query()->where('id', $id)->where('user_id', $userId)->first();
            if (!$row || static::query()->where('id', $id)->where('user_id', $userId)->delete() < 1) {
                return null;
            }

            return (array)$row;
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключ доступа {$id} пользователя {$userId} не удалён: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Все ключи пользователя — после удаления аккаунта. Работает и при
     * выключенной настройке: ключи удалённого пользователя не нужны никому.
     */
    public static function forgetAll(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }

        try {
            return (int)static::query()->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Ключи доступа пользователя {$userId} не удалены: " . $e->getMessage());

            return 0;
        }
    }

    /* ------------------------------------------------------------------ */
    /* Окно входа в шапке                                                  */
    /* ------------------------------------------------------------------ */

    /**
     * Признак «вход по ключу доступен», адреса двух его запросов и скрипта
     * компонента — плейсхолдерами MODX, на каждом запросе сайта (Events\OnHandleRequest).
     *
     * Окно входа в шапке рисует любая страница, а не контроллер pbAuth, и
     * переменных страницы входа у него нет. Своя Fenom-функция для этого не
     * годится: на секунды выкладки шаблон обгоняет код в OPcache, и
     * неизвестная функция уронила бы каждую страницу. Плейсхолдер читается
     * методом, который есть всегда (`$modx->getPlaceholder()`): со старым
     * pbAuth его нет, и кнопка просто не рисуется.
     *
     * Адреса — от `site_url` контекста, а не через `route()`: плагин pbAuth
     * срабатывает раньше, чем PageBlocks разберёт маршруты.
     */
    /**
     * URL скрипта `passkeys.js` с меткой версии по mtime (через `asset()`
     * PageBlocks или напрямую).
     */
    public static function scriptUrl(\modX $modx): string
    {
        $relative = 'components/pbauth/js/passkeys.js';
        if (function_exists('asset')) {
            return (string)asset($relative);
        }

        $url = $modx->getOption('assets_url', null, '/assets/') . $relative;
        if (defined('MODX_ASSETS_PATH') && is_file(MODX_ASSETS_PATH . $relative)) {
            $url .= '?v=' . filemtime(MODX_ASSETS_PATH . $relative);
        }

        return $url;
    }

    public static function publishPlaceholders(\modX $modx): void
    {
        if (!static::enabled()) {
            return;
        }

        $base = rtrim((string)$modx->getOption('site_url', null, MODX_SITE_URL), '/') . '/';

        $modx->setPlaceholder(static::PLACEHOLDER, '1');
        $modx->setPlaceholder(static::PLACEHOLDER_OPTIONS, $base . 'login/passkey/options');
        $modx->setPlaceholder(static::PLACEHOLDER_SUBMIT, $base . 'login/passkey');
        $modx->setPlaceholder(static::PLACEHOLDER_SCRIPT, static::scriptUrl($modx));
    }

    /* ------------------------------------------------------------------ */

    public static function credentialHash(string $credentialId): string
    {
        return hash('sha256', $credentialId);
    }

    /**
     * Имя ключа, данное человеком: без управляющих символов и разметки,
     * не длиннее NAME_LENGTH.
     */
    public static function cleanName(string $name): string
    {
        $name = (string)preg_replace('~[\p{Cc}<>]+~u', ' ', $name);
        $name = trim((string)preg_replace('~\s+~u', ' ', $name));

        return mb_substr($name, 0, static::NAME_LENGTH, 'UTF-8');
    }

    /**
     * Транспорты из ответа браузера: только известные, через запятую.
     */
    public static function encodeTransports($transports): string
    {
        $clean = [];
        foreach ((array)$transports as $transport) {
            if (is_string($transport) && in_array($transport, static::TRANSPORTS, true)) {
                $clean[] = $transport;
            }
        }

        return implode(',', array_values(array_unique($clean)));
    }

    public static function decodeTransports(string $value): array
    {
        return $value === '' ? [] : array_values(array_intersect(explode(',', $value), static::TRANSPORTS));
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
