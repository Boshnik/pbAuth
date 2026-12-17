<?php

namespace Boshnik\PbAuth\Social\Drivers;

use Boshnik\PbAuth\Social\AbstractDriver;
use Boshnik\PbAuth\Social\SocialUser;

/**
 * Вход через Apple (Sign in with Apple: OIDC + ES256 client_secret + RS256 id_token/JWKS).
 *
 * Особенности протокола Apple:
 * - при запросе `scope=name email` обязателен `response_mode=form_post` (Apple
 *   возвращает данные POST-запросом на `/auth/apple/callback`);
 * - вместо статического `client_secret` используется короткоживущий JWT,
 *   подписанный приватным ключом ES256 (`.p8` из Apple Developer);
 * - отдельного userinfo-эндпоинта нет: `sub`, `email` и `email_verified`
 *   приходят внутри подписанного `id_token`, подпись которого сверяется с
 *   публичными RSA-ключами Apple (JWKS) с кэшированием и повторной загрузкой
 *   при ротации `kid`;
 * - имя пользователя (`user` JSON) Apple присылает только один раз — при самом
 *   первом входе.
 *
 * Без внешних зависимостей: только встроенный OpenSSL PHP 8.0+.
 */
class AppleDriver extends AbstractDriver
{
    public const ISSUER = 'https://appleid.apple.com';
    public const JWKS_URL = 'https://appleid.apple.com/auth/keys';
    public const JWKS_CACHE_KEY = 'pbauth/apple_jwks';
    public const JWKS_CACHE_TTL = 3600;
    public const CLOCK_SKEW = 60;

    public static function key(): string
    {
        return 'apple';
    }

    public function usesFormPost(): bool
    {
        return true;
    }

    public function isConfigured(): bool
    {
        return !empty($this->config['client_id'])
            && !empty($this->config['team_id'])
            && !empty($this->config['key_id'])
            && $this->resolvePrivateKey() !== '';
    }

    protected function authUrl(): string
    {
        return self::ISSUER . '/auth/authorize';
    }

    protected function tokenUrl(): string
    {
        return self::ISSUER . '/auth/token';
    }

    protected function userUrl(): string
    {
        return '';
    }

    protected function scope(): string
    {
        return 'name email';
    }

    protected function authParams(): array
    {
        return ['response_mode' => 'form_post'];
    }

    public function user(array $request, string $redirectUri): ?SocialUser
    {
        $code = (string)($request['code'] ?? '');
        if ($code === '') {
            return null;
        }

        $clientSecret = $this->clientSecret();
        if ($clientSecret === '') {
            return null;
        }

        $token = $this->post($this->tokenUrl(), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => (string)($this->config['client_id'] ?? ''),
            'client_secret' => $clientSecret,
            'redirect_uri' => $redirectUri,
        ]);

        $idToken = (string)($token['id_token'] ?? '');
        if ($idToken === '') {
            return null;
        }

        $claims = $this->verifyIdToken($idToken);
        if ($claims === null) {
            return null;
        }

        $name = static::extractFirstLoginName($request['user'] ?? null);
        if ($name !== '') {
            $claims['name'] = $name;
        }

        return $this->mapUser($claims, $token);
    }

    protected function mapUser(array $response, array $token): SocialUser
    {
        $email = (string)($response['email'] ?? '');

        return new SocialUser(
            id: (string)($response['sub'] ?? ''),
            email: $email,
            emailVerified: $email !== '' && filter_var($response['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
            nickname: (string)($response['name'] ?? ''),
            avatar: '',
            raw: $response
        );
    }

    /**
     * Генерирует короткоживущий ES256 JWT `client_secret` для обмена кода у Apple.
     */
    public function clientSecret(?int $now = null): string
    {
        $pem = $this->resolvePrivateKey();
        if ($pem === '') {
            return '';
        }

        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            $this->log('не удалось прочитать приватный ключ ES256 (private_key)');

            return '';
        }

        $now = $now ?? time();
        $header = [
            'alg' => 'ES256',
            'kid' => (string)($this->config['key_id'] ?? ''),
        ];
        $payload = [
            'iss' => (string)($this->config['team_id'] ?? ''),
            'iat' => $now,
            'exp' => $now + 300,
            'aud' => self::ISSUER,
            'sub' => (string)($this->config['client_id'] ?? ''),
        ];

        $signingInput = static::base64urlEncode((string)json_encode($header, JSON_UNESCAPED_SLASHES))
            . '.'
            . static::base64urlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));

        $der = '';
        if (!openssl_sign($signingInput, $der, $key, OPENSSL_ALGO_SHA256)) {
            $this->log('ошибка подписи client_secret ES256');

            return '';
        }

        $raw = static::derToRawSignature($der, 32);
        if ($raw === null) {
            $this->log('не удалось преобразовать DER-подпись ES256 в формат JWS');

            return '';
        }

        return $signingInput . '.' . static::base64urlEncode($raw);
    }

    /**
     * Проверяет `id_token` Apple: алгоритм RS256, подпись по JWKS Apple,
     * `iss`, `aud`, `sub`, `exp` и `iat`. При неизвестном `kid` однократно
     * обновляет кэш ключей JWKS (поддержка ротации ключей Apple).
     */
    public function verifyIdToken(string $jwt, ?int $now = null): ?array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }

        [$headerB64, $payloadB64, $sigB64] = $parts;
        $headerJson = static::base64urlDecode($headerB64);
        $payloadJson = static::base64urlDecode($payloadB64);
        $signature = static::base64urlDecode($sigB64);
        if ($headerJson === null || $payloadJson === null || $signature === null || $signature === '') {
            return null;
        }

        $header = json_decode($headerJson, true);
        $claims = json_decode($payloadJson, true);
        if (!is_array($header) || !is_array($claims)) {
            return null;
        }

        // Жёстко требуем RS256 — исключаем algorithm confusion (none/HS256).
        if (($header['alg'] ?? '') !== 'RS256') {
            return null;
        }

        $kid = (string)($header['kid'] ?? '');
        if ($kid === '') {
            return null;
        }

        $jwk = $this->findJwk($kid, false) ?? $this->findJwk($kid, true);
        if ($jwk === null) {
            $this->log("публичный ключ Apple с kid '{$kid}' не найден в JWKS");

            return null;
        }

        $pem = static::jwkToRsaPem($jwk);
        if ($pem === null) {
            $this->log("не удалось собрать RSA PEM для kid '{$kid}'");

            return null;
        }

        $verified = openssl_verify($headerB64 . '.' . $payloadB64, $signature, $pem, OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            $this->log('подпись id_token Apple не прошла проверку');

            return null;
        }

        if (!$this->claimsValid($claims, $now ?? time())) {
            return null;
        }

        return $claims;
    }

    protected function claimsValid(array $claims, int $now): bool
    {
        if (($claims['iss'] ?? '') !== self::ISSUER) {
            return false;
        }

        $clientId = (string)($this->config['client_id'] ?? '');
        $aud = $claims['aud'] ?? null;
        $audOk = is_string($aud)
            ? hash_equals($clientId, $aud)
            : (is_array($aud) && in_array($clientId, $aud, true));
        if ($clientId === '' || !$audOk) {
            return false;
        }

        $sub = $claims['sub'] ?? '';
        if (!is_string($sub) || $sub === '') {
            return false;
        }

        $exp = $claims['exp'] ?? null;
        if (!is_int($exp) && !is_float($exp) && !(is_string($exp) && ctype_digit($exp))) {
            return false;
        }
        if ((int)$exp < $now - self::CLOCK_SKEW) {
            return false;
        }

        if (isset($claims['iat']) && (int)$claims['iat'] > $now + 300) {
            return false;
        }

        return true;
    }

    protected function findJwk(string $kid, bool $forceRefresh): ?array
    {
        $jwks = $this->fetchJwks($forceRefresh);
        $keys = $jwks['keys'] ?? null;
        if (!is_array($keys)) {
            return null;
        }

        foreach ($keys as $jwk) {
            if (!is_array($jwk)) {
                continue;
            }
            if (($jwk['kid'] ?? '') !== $kid || ($jwk['kty'] ?? '') !== 'RSA') {
                continue;
            }
            if (isset($jwk['alg']) && $jwk['alg'] !== 'RS256') {
                continue;
            }

            return $jwk;
        }

        return null;
    }

    protected function fetchJwks(bool $forceRefresh = false): array
    {
        $cache = $this->cacheManager();
        if (!$forceRefresh && $cache !== null) {
            $cached = $cache->get(self::JWKS_CACHE_KEY);
            if (is_array($cached) && !empty($cached['keys'])) {
                return $cached;
            }
        }

        $jwks = $this->get(self::JWKS_URL);
        if (!is_array($jwks) || empty($jwks['keys'])) {
            return [];
        }

        if ($cache !== null) {
            $cache->set(self::JWKS_CACHE_KEY, $jwks, self::JWKS_CACHE_TTL);
        }

        return $jwks;
    }

    protected function cacheManager()
    {
        if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX && method_exists($GLOBALS['modx'], 'getCacheManager')) {
            return $GLOBALS['modx']->getCacheManager();
        }

        return null;
    }

    protected function resolvePrivateKey(): string
    {
        $raw = trim((string)($this->config['private_key'] ?? ''));
        if ($raw === '') {
            return '';
        }

        if (str_starts_with($raw, '-----BEGIN ')) {
            return $raw;
        }

        if (is_file($raw) && is_readable($raw)) {
            return trim((string)file_get_contents($raw));
        }

        return '';
    }

    /**
     * Имя пользователя из POST-поля `user` при первом входе через Apple.
     */
    public static function extractFirstLoginName($rawUser): string
    {
        if (is_string($rawUser) && $rawUser !== '') {
            $rawUser = json_decode($rawUser, true);
        }

        if (!is_array($rawUser) || !is_array($rawUser['name'] ?? null)) {
            return '';
        }

        return trim(implode(' ', array_filter([
            is_string($rawUser['name']['firstName'] ?? null) ? trim($rawUser['name']['firstName']) : '',
            is_string($rawUser['name']['lastName'] ?? null) ? trim($rawUser['name']['lastName']) : '',
        ])));
    }

    /**
     * Преобразует ASN.1 DER-подпись ECDSA от `openssl_sign()` в raw `r || s`
     * (IEEE P1363), требуемый RFC 7518 для JWS ES256.
     */
    public static function derToRawSignature(string $der, int $partLength = 32): ?string
    {
        $len = strlen($der);
        if ($len < 8 || ord($der[0]) !== 0x30) {
            return null;
        }

        $offset = 1;
        $seqLen = static::readDerLength($der, $offset);
        if ($seqLen === null || $offset + $seqLen !== $len) {
            return null;
        }

        $r = static::readDerInteger($der, $offset);
        $s = static::readDerInteger($der, $offset);
        if ($r === null || $s === null || $offset !== $len) {
            return null;
        }

        $r = ltrim($r, "\x00");
        $s = ltrim($s, "\x00");
        if (strlen($r) > $partLength || strlen($s) > $partLength) {
            return null;
        }

        return str_pad($r, $partLength, "\x00", STR_PAD_LEFT)
            . str_pad($s, $partLength, "\x00", STR_PAD_LEFT);
    }

    /**
     * Собирает PEM-ключ `SubjectPublicKeyInfo` из RSA JWK (`n`, `e`).
     */
    public static function jwkToRsaPem(array $jwk): ?string
    {
        $n = static::base64urlDecode((string)($jwk['n'] ?? ''));
        $e = static::base64urlDecode((string)($jwk['e'] ?? ''));
        if ($n === null || $e === null || $n === '' || $e === '') {
            return null;
        }

        $rsaPublicKey = static::derSequence(
            static::derInteger($n) . static::derInteger($e)
        );
        // AlgorithmIdentifier: rsaEncryption (1.2.840.113549.1.1.1) + NULL
        $algorithmId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $bitString = "\x03" . static::derLength(strlen($rsaPublicKey) + 1) . "\x00" . $rsaPublicKey;
        $spki = static::derSequence($algorithmId . $bitString);

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    protected static function readDerLength(string $der, int &$offset): ?int
    {
        $len = strlen($der);
        if ($offset >= $len) {
            return null;
        }

        $first = ord($der[$offset++]);
        if ($first < 0x80) {
            return $first;
        }

        $bytes = $first & 0x7f;
        if ($bytes === 0 || $bytes > 4 || $offset + $bytes > $len) {
            return null;
        }

        $result = 0;
        for ($i = 0; $i < $bytes; $i++) {
            $result = ($result << 8) | ord($der[$offset++]);
        }

        return $result;
    }

    protected static function readDerInteger(string $der, int &$offset): ?string
    {
        $len = strlen($der);
        if ($offset >= $len || ord($der[$offset++]) !== 0x02) {
            return null;
        }

        $intLen = static::readDerLength($der, $offset);
        if ($intLen === null || $intLen <= 0 || $offset + $intLen > $len) {
            return null;
        }

        $value = substr($der, $offset, $intLen);
        $offset += $intLen;

        return $value;
    }

    protected static function derLength(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($encoded)) . $encoded;
    }

    protected static function derInteger(string $bytes): string
    {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . static::derLength(strlen($bytes)) . $bytes;
    }

    protected static function derSequence(string $content): string
    {
        return "\x30" . static::derLength(strlen($content)) . $content;
    }

    public static function base64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function base64urlDecode(string $data): ?string
    {
        if ($data === '' || preg_match('/^[A-Za-z0-9_-]+\z/', $data) !== 1) {
            return null;
        }

        $padded = strtr($data, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        $decoded = base64_decode($padded, true);

        return $decoded === false ? null : $decoded;
    }
}
