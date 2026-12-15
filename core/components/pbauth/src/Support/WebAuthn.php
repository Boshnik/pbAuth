<?php

namespace Boshnik\PbAuth\Support;

/**
 * Серверная проверка WebAuthn (W3C Web Authentication, уровень 2): ответ
 * браузера на `navigator.credentials.create()` — регистрация ключа доступа —
 * и на `navigator.credentials.get()` — вход им.
 *
 * Без зависимостей: CBOR разбирает Support\Cbor, ключ COSE в PEM переводит и
 * подпись сверяет через openssl Support\CoseKey. Без MODX и без базы — всё,
 * что нужно, передаётся аргументами, поэтому каждое решение проверяет
 * tests/passkeys.php программным аутентификатором.
 *
 * Аттестация не проверяется: сайт просит `attestation: none`, формат и
 * `attStmt` из ответа читаются только чтобы найти данные аутентификатора.
 * Для ключей доступа обычных пользователей это обычная практика — сайту
 * важно, что ключ один и тот же от регистрации до входа, а не кто его
 * выпустил. Проверка производителя нужна там, где разрешены только
 * определённые модели ключей, и это не наш случай.
 *
 * Что сверяется (и почему отказ — WebAuthnException с кодом причины):
 *
 * - `clientDataJSON`: `type`, одноразовый `challenge`, `origin` из
 *   разрешённых, `crossOrigin` не true (сайт не встраивает вход в чужой
 *   iframe);
 * - данные аутентификатора: sha256 от `rpId`, флаги UP (человек был у
 *   устройства) и UV (подтвердил себя биометрией или PIN-кодом), BS без BE
 *   не бывает, длины всех частей, лишних байтов нет;
 * - регистрация: есть данные ключа (флаг AT), идентификатор 1–1023 байта, ключ
 *   ES256 или RS256;
 * - вход: подпись над `authenticatorData || sha256(clientDataJSON)` и
 *   счётчик подписей (counterAccepted()).
 */
class WebAuthn
{
    public const CREATE = 'webauthn.create';
    public const GET = 'webauthn.get';

    public const FLAG_UP = 0x01;
    public const FLAG_UV = 0x04;
    public const FLAG_BE = 0x08;
    public const FLAG_BS = 0x10;
    public const FLAG_AT = 0x40;
    public const FLAG_ED = 0x80;

    public const CHALLENGE_BYTES = 32;
    public const MAX_CREDENTIAL_ID = 1023;

    /* ------------------------------------------------------------------ */
    /* Base64url                                                           */
    /* ------------------------------------------------------------------ */

    public static function base64urlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /**
     * null — не base64url. Принимает и обычный base64 с `=` на конце: так
     * отдают старые обёртки над WebAuthn в браузере.
     */
    public static function base64urlDecode($value): ?string
    {
        if (!is_string($value) || preg_match('~^[A-Za-z0-9_\-+/]*={0,2}\z~', $value) !== 1) {
            return null;
        }

        $value = rtrim(strtr($value, '-_', '+/'), '=');
        if (strlen($value) % 4 === 1) {
            return null;
        }

        $bytes = base64_decode($value . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $bytes === false ? null : $bytes;
    }

    public static function challenge(): string
    {
        return random_bytes(static::CHALLENGE_BYTES);
    }

    /* ------------------------------------------------------------------ */
    /* Origin и rpId                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * Origin в виде `схема://хост[:порт]`, нижний регистр, без порта по
     * умолчанию. null — не origin или схема не та: https, а http — только для
     * `localhost` (там браузер и сам разрешает WebAuthn без TLS).
     */
    public static function normalizeOrigin($origin): ?string
    {
        if (!is_string($origin) || $origin === '' || preg_match('~[\s\\\\]~', $origin)) {
            return null;
        }

        $parts = parse_url($origin);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? (int)$parts['port'] : null;

        if ($scheme !== 'https' && !($scheme === 'http' && $host === 'localhost')) {
            return null;
        }

        if ($port === ($scheme === 'https' ? 443 : 80)) {
            $port = null;
        }

        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
    }

    /**
     * Годится ли `rpId` для хоста страницы: совпадает с ним или хост — его
     * поддомен. Иначе браузер откажет сам, а ключ, заведённый под чужим
     * rpId, сайт не узнает.
     */
    public static function rpIdMatchesHost(string $rpId, string $host): bool
    {
        $rpId = strtolower(trim($rpId));
        $host = strtolower(trim($host));

        return $rpId !== '' && ($host === $rpId || str_ends_with($host, '.' . $rpId));
    }

    /* ------------------------------------------------------------------ */
    /* Регистрация                                                         */
    /* ------------------------------------------------------------------ */

    /**
     * Ответ на `credentials.create()` → данные ключа для записи:
     * `credential_id` (байты), `public_key` (PEM), `alg`, `sign_count`,
     * `backup_eligible`, `backed_up`, `aaguid`.
     */
    public static function verifyRegistration(
        string $clientDataJson,
        string $attestationObject,
        string $challenge,
        string $rpId,
        array $origins,
        bool $requireUserVerification = true
    ): array {
        static::checkClientData($clientDataJson, static::CREATE, $challenge, $origins);

        $attestation = Cbor::decode($attestationObject);
        if (!is_array($attestation) || !isset($attestation['fmt'], $attestation['authData'])
            || !is_string($attestation['fmt']) || !is_string($attestation['authData'])
            || (array_key_exists('attStmt', $attestation) && !is_array($attestation['attStmt']))
        ) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'attestationObject: нет fmt или authData');
        }

        $auth = static::parseAuthenticatorData($attestation['authData']);
        static::checkAuthenticatorData($auth, $rpId, $requireUserVerification);

        if ($auth['credential_id'] === null) {
            throw new WebAuthnException(WebAuthnException::NO_CREDENTIAL, 'authData: нет данных ключа (флаг AT)');
        }

        $key = CoseKey::toPem($auth['public_key']);

        return [
            'credential_id' => $auth['credential_id'],
            'public_key' => $key['pem'],
            'alg' => $key['alg'],
            'sign_count' => $auth['sign_count'],
            'backup_eligible' => $auth['backup_eligible'],
            'backed_up' => $auth['backed_up'],
            'aaguid' => $auth['aaguid'],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Вход                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Ответ на `credentials.get()` сохранённым ключом → `sign_count`,
     * `backup_eligible`, `backed_up` для обновления строки.
     */
    public static function verifyAssertion(
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $challenge,
        string $rpId,
        array $origins,
        string $publicKey,
        int $alg,
        int $storedSignCount,
        bool $requireUserVerification = true
    ): array {
        static::checkClientData($clientDataJson, static::GET, $challenge, $origins);

        $auth = static::parseAuthenticatorData($authenticatorData);
        static::checkAuthenticatorData($auth, $rpId, $requireUserVerification);

        if (!CoseKey::verify($authenticatorData . hash('sha256', $clientDataJson, true), $signature, $publicKey, $alg)) {
            throw new WebAuthnException(WebAuthnException::SIGNATURE, 'подпись не сошлась');
        }

        if (!static::counterAccepted($storedSignCount, $auth['sign_count'])) {
            throw new WebAuthnException(WebAuthnException::COUNTER, "счётчик подписей {$auth['sign_count']} не больше сохранённого {$storedSignCount}");
        }

        return [
            'sign_count' => $auth['sign_count'],
            'backup_eligible' => $auth['backup_eligible'],
            'backed_up' => $auth['backed_up'],
        ];
    }

    /**
     * Счётчик подписей растёт с каждой подписью; не вырос — ключ, возможно,
     * скопирован, и копией уже пользовались. Ключи, которые счётчик не ведут
     * (синхронизируемые ключи Apple и Google), присылают всегда ноль — ноль
     * при сохранённом нуле проходит.
     */
    public static function counterAccepted(int $stored, int $received): bool
    {
        if ($stored === 0 && $received === 0) {
            return true;
        }

        return $received > $stored;
    }

    /* ------------------------------------------------------------------ */
    /* Части ответа                                                        */
    /* ------------------------------------------------------------------ */

    /**
     * `clientDataJSON` — JSON, который собрал браузер: тип операции,
     * challenge и origin страницы, на которой её вызвали.
     */
    public static function checkClientData(string $json, string $type, string $challenge, array $origins): array
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'clientDataJSON: не JSON-объект');
        }

        if (($data['type'] ?? null) !== $type) {
            throw new WebAuthnException(WebAuthnException::TYPE, 'clientDataJSON: тип не ' . $type);
        }

        $received = static::base64urlDecode($data['challenge'] ?? null);
        if ($received === null || $challenge === '' || !hash_equals($challenge, $received)) {
            throw new WebAuthnException(WebAuthnException::CHALLENGE, 'clientDataJSON: challenge не тот');
        }

        $origin = static::normalizeOrigin($data['origin'] ?? null);
        if ($origin === null || !in_array($origin, $origins, true)) {
            throw new WebAuthnException(WebAuthnException::ORIGIN, 'clientDataJSON: origin не из разрешённых');
        }

        if (($data['crossOrigin'] ?? false) === true) {
            throw new WebAuthnException(WebAuthnException::CROSS_ORIGIN, 'clientDataJSON: вызов из чужого iframe');
        }

        return $data;
    }

    /**
     * Данные аутентификатора: sha256(rpId) 32 байта, флаги 1 байт, счётчик
     * 4 байта; при флаге AT — AAGUID 16, длина идентификатора 2, сам
     * идентификатор и ключ COSE; при флаге ED — словарь расширений. Больше
     * ничего быть не должно.
     */
    public static function parseAuthenticatorData(string $data): array
    {
        $length = strlen($data);
        if ($length < 37) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: короче 37 байт');
        }

        $flags = ord($data[32]);
        $result = [
            'rp_id_hash' => substr($data, 0, 32),
            'flags' => $flags,
            'sign_count' => unpack('N', substr($data, 33, 4))[1],
            'user_present' => (bool)($flags & static::FLAG_UP),
            'user_verified' => (bool)($flags & static::FLAG_UV),
            'backup_eligible' => (bool)($flags & static::FLAG_BE),
            'backed_up' => (bool)($flags & static::FLAG_BS),
            'aaguid' => '',
            'credential_id' => null,
            'public_key' => null,
            'extensions' => null,
        ];

        $offset = 37;

        if ($flags & static::FLAG_AT) {
            if ($length < $offset + 18) {
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: обрезаны данные ключа');
            }

            $result['aaguid'] = static::uuid(substr($data, $offset, 16));
            $idLength = unpack('n', substr($data, $offset + 16, 2))[1];
            $offset += 18;

            if ($idLength < 1 || $idLength > static::MAX_CREDENTIAL_ID) {
                throw new WebAuthnException(WebAuthnException::CREDENTIAL_ID, "authData: идентификатор ключа {$idLength} байт");
            }

            if ($length < $offset + $idLength + 1) {
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: обрезан идентификатор ключа');
            }

            $result['credential_id'] = substr($data, $offset, $idLength);
            $offset += $idLength;
            $result['public_key'] = Cbor::decodeAt($data, $offset);
        }

        if ($flags & static::FLAG_ED) {
            if ($offset >= $length) {
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: флаг расширений без расширений');
            }

            $result['extensions'] = Cbor::decodeAt($data, $offset);
            if (!is_array($result['extensions'])) {
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: расширения не словарь');
            }
        }

        if ($offset !== $length) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: лишние байты');
        }

        return $result;
    }

    public static function checkAuthenticatorData(array $auth, string $rpId, bool $requireUserVerification): void
    {
        if ($rpId === '' || !hash_equals(hash('sha256', $rpId, true), (string)$auth['rp_id_hash'])) {
            throw new WebAuthnException(WebAuthnException::RP_ID, 'authData: хеш rpId не наш');
        }

        if (!$auth['user_present']) {
            throw new WebAuthnException(WebAuthnException::USER_PRESENT, 'authData: нет флага UP');
        }

        if ($requireUserVerification && !$auth['user_verified']) {
            throw new WebAuthnException(WebAuthnException::USER_VERIFIED, 'authData: нет флага UV');
        }

        if ($auth['backed_up'] && !$auth['backup_eligible']) {
            throw new WebAuthnException(WebAuthnException::MALFORMED, 'authData: флаг BS без BE');
        }
    }

    private static function uuid(string $bytes): string
    {
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
