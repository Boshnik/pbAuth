<?php

namespace Boshnik\PbAuth\Support;

/**
 * Открытый ключ COSE (RFC 9053) из данных аутентификатора → ключ PEM для
 * openssl, и проверка подписи им.
 *
 * Принимаются ровно два алгоритма — те, что сайт и просит в
 * `pubKeyCredParams`:
 *
 * - ES256 (-7): kty 2 (EC2), crv 1 (P-256), координаты x и y по 32 байта.
 *   Подпись приходит в DER (ECDSA-Sig-Value) — в том виде, какой и ждёт
 *   openssl_verify();
 * - RS256 (-257): kty 3 (RSA), модуль n не короче 2048 бит, экспонента e.
 *   Подпись PKCS#1 v1.5.
 *
 * Всё прочее — EdDSA, ES384, PS256, ключи без алгоритма, алгоритм,
 * несовместимый с типом ключа, — WebAuthnException(ALGORITHM): браузер выбирает
 * алгоритм из предложенного списка, и другого от честного клиента не придёт.
 *
 * Ключ собирается в SubjectPublicKeyInfo (DER) руками и загружается openssl:
 * точка не на кривой или битый модуль на загрузке и отпадут.
 */
class CoseKey
{
    public const ES256 = -7;
    public const RS256 = -257;

    public const ALGORITHMS = [self::ES256, self::RS256];

    public const KTY_EC2 = 2;
    public const KTY_RSA = 3;
    public const CRV_P256 = 1;

    public const RSA_MIN_BITS = 2048;
    public const RSA_MAX_BITS = 8192;

    /** SubjectPublicKeyInfo P-256 без самой точки: id-ecPublicKey, prime256v1, BIT STRING. */
    private const EC_P256_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** AlgorithmIdentifier rsaEncryption с NULL-параметрами. */
    private const RSA_ALGORITHM = '300d06092a864886f70d0101010500';

    /**
     * Ключ COSE (словарь после Cbor) → ['alg' => -7|-257, 'pem' => '...'].
     */
    public static function toPem($cose): array
    {
        if (!is_array($cose) || !isset($cose[1], $cose[3]) || !is_int($cose[1]) || !is_int($cose[3])) {
            throw new WebAuthnException(WebAuthnException::KEY, 'COSE: нет типа или алгоритма ключа');
        }

        $kty = $cose[1];
        $alg = $cose[3];

        if ($alg === static::ES256 && $kty === static::KTY_EC2) {
            $der = static::ecDer($cose);
        } elseif ($alg === static::RS256 && $kty === static::KTY_RSA) {
            $der = static::rsaDer($cose);
        } else {
            throw new WebAuthnException(WebAuthnException::ALGORITHM, "COSE: алгоритм {$alg} с типом ключа {$kty} не поддерживается");
        }

        $pem = static::pem($der);
        static::assertLoads($pem, $alg);

        return ['alg' => $alg, 'pem' => $pem];
    }

    /**
     * Подпись над `$data` сохранённым ключом. Неизвестный алгоритм, битый
     * ключ, битая подпись — false, без исключения.
     */
    public static function verify(string $data, string $signature, string $pem, int $alg): bool
    {
        if (!in_array($alg, static::ALGORITHMS, true) || $signature === '' || $pem === '') {
            return false;
        }

        $key = @openssl_pkey_get_public($pem);
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        // Алгоритм строки и тип ключа обязаны сходиться: иначе подпись
        // проверялась бы не тем алгоритмом, под которым ключ заведён.
        if (!is_array($details) || ($details['type'] ?? null) !== ($alg === static::ES256 ? OPENSSL_KEYTYPE_EC : OPENSSL_KEYTYPE_RSA)) {
            static::clearErrors();

            return false;
        }

        $result = @openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256);
        static::clearErrors();

        return $result === 1;
    }

    private static function ecDer(array $cose): string
    {
        $crv = $cose[-1] ?? null;
        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;

        if ($crv !== static::CRV_P256) {
            throw new WebAuthnException(WebAuthnException::ALGORITHM, 'COSE: кривая не P-256');
        }

        if (!is_string($x) || !is_string($y) || strlen($x) !== 32 || strlen($y) !== 32) {
            throw new WebAuthnException(WebAuthnException::KEY, 'COSE: координаты ключа не по 32 байта');
        }

        return hex2bin(static::EC_P256_PREFIX) . "\x04" . $x . $y;
    }

    private static function rsaDer(array $cose): string
    {
        $n = $cose[-1] ?? null;
        $e = $cose[-2] ?? null;

        if (!is_string($n) || !is_string($e) || $n === '' || $e === '') {
            throw new WebAuthnException(WebAuthnException::KEY, 'COSE: нет модуля или экспоненты');
        }

        $n = ltrim($n, "\x00");
        $e = ltrim($e, "\x00");
        $bits = strlen($n) * 8;
        if ($bits < static::RSA_MIN_BITS || $bits > static::RSA_MAX_BITS || $e === '' || strlen($e) > 8) {
            throw new WebAuthnException(WebAuthnException::KEY, 'COSE: длина ключа RSA вне допустимой');
        }

        $rsaKey = static::sequence(static::integer($n) . static::integer($e));

        return static::sequence(hex2bin(static::RSA_ALGORITHM) . static::tlv(0x03, "\x00" . $rsaKey));
    }

    private static function assertLoads(string $pem, int $alg): void
    {
        $key = @openssl_pkey_get_public($pem);
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        static::clearErrors();

        $ok = is_array($details) && ($alg === static::ES256
            ? ($details['type'] ?? null) === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? '') === 'prime256v1'
            : ($details['type'] ?? null) === OPENSSL_KEYTYPE_RSA && (int)($details['bits'] ?? 0) >= static::RSA_MIN_BITS);

        if (!$ok) {
            throw new WebAuthnException(WebAuthnException::KEY, 'COSE: openssl не принял ключ');
        }
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    private static function integer(string $bytes): string
    {
        if (ord($bytes[0]) & 0x80) {
            $bytes = "\x00" . $bytes;
        }

        return static::tlv(0x02, $bytes);
    }

    private static function sequence(string $content): string
    {
        return static::tlv(0x30, $content);
    }

    private static function tlv(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return chr($tag) . chr(0x80 | strlen($encoded)) . $encoded . $content;
    }

    /**
     * openssl копит ошибки в очереди процесса; чужая непрочитанная ошибка
     * потом выплывает в другом месте. Вычищаем за собой.
     */
    private static function clearErrors(): void
    {
        while (openssl_error_string() !== false) {
        }
    }
}
