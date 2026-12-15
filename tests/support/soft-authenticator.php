<?php
/**
 * Программный аутентификатор для tests/passkeys.php: делает то же, что
 * ключ доступа в браузере, только на PHP.
 *
 * Генерирует пару ключей ES256 (P-256) или RS256 (2048 бит) через openssl,
 * собирает `authenticatorData`, `attestationObject` (CBOR, формат `none`) и
 * `clientDataJSON` и подписывает вход. Всё, что настоящий аутентификатор
 * делает правильно, здесь можно испортить флагом — ради отрицательных
 * случаев: чужой origin, другой rpId, нет флагов UP и UV, откат счётчика.
 *
 * Сети не трогает.
 */

use Boshnik\PbAuth\Support\WebAuthn;

/** Текстовая строка CBOR (основной тип 3); голая строка PHP — байтовая. */
final class CborText
{
    public string $value;

    public function __construct(string $value)
    {
        $this->value = $value;
    }
}

function cbor_encode($value): string
{
    if ($value instanceof CborText) {
        return cbor_head(3, strlen($value->value)) . $value->value;
    }

    if (is_int($value)) {
        return $value >= 0 ? cbor_head(0, $value) : cbor_head(1, -1 - $value);
    }

    if (is_string($value)) {
        return cbor_head(2, strlen($value)) . $value;
    }

    if (is_bool($value)) {
        return chr($value ? 0xf5 : 0xf4);
    }

    if ($value === null) {
        return chr(0xf6);
    }

    if (is_array($value)) {
        if ($value !== [] && array_keys($value) === range(0, count($value) - 1)) {
            $out = cbor_head(4, count($value));
            foreach ($value as $item) {
                $out .= cbor_encode($item);
            }

            return $out;
        }

        $out = cbor_head(5, count($value));
        foreach ($value as $key => $item) {
            $out .= cbor_encode(is_int($key) ? $key : new CborText((string)$key)) . cbor_encode($item);
        }

        return $out;
    }

    throw new InvalidArgumentException('cbor_encode: тип не поддерживается');
}

function cbor_head(int $major, int $argument): string
{
    $major <<= 5;
    if ($argument < 24) {
        return chr($major | $argument);
    }
    if ($argument < 0x100) {
        return chr($major | 24) . chr($argument);
    }
    if ($argument < 0x10000) {
        return chr($major | 25) . pack('n', $argument);
    }
    if ($argument < 0x100000000) {
        return chr($major | 26) . pack('N', $argument);
    }

    return chr($major | 27) . pack('J', $argument);
}

final class SoftAuthenticator
{
    public string $type;
    public string $credentialId;
    public int $signCount = 0;
    /** Ведёт ли счётчик: синхронизируемые ключи присылают всегда ноль. */
    public bool $counting = true;
    public string $userHandle = '';

    /** @var \OpenSSLAsymmetricKey|resource */
    private $key;

    public function __construct(string $type = 'es256', ?string $credentialId = null)
    {
        $this->type = $type;
        $this->credentialId = $credentialId ?? random_bytes(32);
        $this->key = $type === 'rs256'
            ? openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048])
            : openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    }

    public function cose(): array
    {
        $details = openssl_pkey_get_details($this->key);

        if ($this->type === 'rs256') {
            return [1 => 3, 3 => -257, -1 => $details['rsa']['n'], -2 => $details['rsa']['e']];
        }

        return [
            1 => 2,
            3 => -7,
            -1 => 1,
            -2 => str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT),
            -3 => str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT),
        ];
    }

    public static function clientData(string $type, string $challenge, string $origin, array $extra = []): string
    {
        return json_encode(array_merge([
            'type' => $type,
            'challenge' => WebAuthn::base64urlEncode($challenge),
            'origin' => $origin,
            'crossOrigin' => false,
        ], $extra), JSON_UNESCAPED_SLASHES);
    }

    public function authData(string $rpId, int $flags, int $count, ?string $attested = null): string
    {
        return hash('sha256', $rpId, true) . chr($flags) . pack('N', $count) . ($attested ?? '');
    }

    public function attestedData(?array $cose = null, ?string $credentialId = null): string
    {
        $id = $credentialId ?? $this->credentialId;

        return str_repeat("\x11", 16) . pack('n', strlen($id)) . $id . cbor_encode($cose ?? $this->cose());
    }

    /**
     * Ответ на `credentials.create()`. `$o` портит то, что попросят:
     * type, origin, rpId, flags, cose, credentialId, fmt, clientData.
     */
    public function register(string $challenge, string $rpId, string $origin, array $o = []): array
    {
        $flags = $o['flags'] ?? (WebAuthn::FLAG_UP | WebAuthn::FLAG_UV | WebAuthn::FLAG_AT);
        $authData = $this->authData($o['rpId'] ?? $rpId, $flags, $this->signCount, $this->attestedData($o['cose'] ?? null, $o['credentialId'] ?? null));
        $clientData = $o['clientData'] ?? static::clientData($o['type'] ?? WebAuthn::CREATE, $o['challenge'] ?? $challenge, $o['origin'] ?? $origin);

        return [
            'id' => WebAuthn::base64urlEncode($o['credentialId'] ?? $this->credentialId),
            'clientDataJSON' => $clientData,
            'attestationObject' => cbor_encode([
                'fmt' => new CborText($o['fmt'] ?? 'none'),
                'attStmt' => $o['attStmt'] ?? [],
                'authData' => $authData,
            ]),
        ];
    }

    /**
     * Ответ на `credentials.get()`. Счётчик растёт сам, если ключ его ведёт;
     * `count` в `$o` подставляет любое значение.
     */
    public function assert(string $challenge, string $rpId, string $origin, array $o = []): array
    {
        if ($this->counting) {
            $this->signCount++;
        }

        $flags = $o['flags'] ?? (WebAuthn::FLAG_UP | WebAuthn::FLAG_UV);
        $authData = $this->authData($o['rpId'] ?? $rpId, $flags, $o['count'] ?? ($this->counting ? $this->signCount : 0));
        $clientData = $o['clientData'] ?? static::clientData($o['type'] ?? WebAuthn::GET, $o['challenge'] ?? $challenge, $o['origin'] ?? $origin);

        $key = $o['signer'] ?? $this->key;
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $key, OPENSSL_ALGO_SHA256);

        return [
            'id' => WebAuthn::base64urlEncode($this->credentialId),
            'clientDataJSON' => $clientData,
            'authenticatorData' => $authData,
            'signature' => $signature,
            'userHandle' => $this->userHandle,
        ];
    }

    public function privateKey()
    {
        return $this->key;
    }
}
