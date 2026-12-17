<?php
/**
 * Криптографические и интеграционные тесты Sign in with Apple (AppleDriver):
 * - генерация ES256 JWT client_secret из PEM и из файла .p8 + обратная проверка
 *   подписи через OpenSSL;
 * - сборка RSA PEM из JWKS (n, e) и проверка подписи RS256 id_token;
 * - отказ на подменах (alg=none/HS256, неверная подпись, iss, aud, exp, sub);
 * - ротация ключей JWKS (повторный запрос при неизвестном kid);
 * - извлечение имени при первом входе (`user` JSON), `email_verified` строкой и булевым;
 * - `response_mode=form_post`, SameSite=Lax handoff в SocialController и локали.
 *
 *   php tests/apple-driver.php
 */

$root = dirname(__DIR__);
$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 64 - mb_strlen($name)));
    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

require_once $root . '/core/components/pbauth/src/Social/SocialUser.php';
require_once $root . '/core/components/pbauth/src/Social/SocialDriver.php';
require_once $root . '/core/components/pbauth/src/Social/AbstractDriver.php';
require_once $root . '/core/components/pbauth/src/Social/Drivers/AppleDriver.php';

use Boshnik\PbAuth\Social\Drivers\AppleDriver;

/** Обратное преобразование raw r||s (IEEE P1363) в DER для проверки через openssl_verify. */
function rawToDerSignature(string $raw): string
{
    $half = (int)(strlen($raw) / 2);
    $encodeInt = static function (string $bytes): string {
        $bytes = ltrim($bytes, "\x00");
        if ($bytes === '') {
            $bytes = "\x00";
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }

        return "\x02" . chr(strlen($bytes)) . $bytes;
    };

    $body = $encodeInt(substr($raw, 0, $half)) . $encodeInt(substr($raw, $half));

    return "\x30" . chr(strlen($body)) . $body;
}

function makeRsaKeypair(string $kid): array
{
    $res = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    $details = openssl_pkey_get_details($res);

    return [
        'private' => $res,
        'public_pem' => $details['key'],
        'jwk' => [
            'kty' => 'RSA',
            'kid' => $kid,
            'use' => 'sig',
            'alg' => 'RS256',
            'n' => AppleDriver::base64urlEncode($details['rsa']['n']),
            'e' => AppleDriver::base64urlEncode($details['rsa']['e']),
        ],
    ];
}

function signRs256(array $header, array $payload, $privateKey): string
{
    $input = AppleDriver::base64urlEncode((string)json_encode($header, JSON_UNESCAPED_SLASHES))
        . '.'
        . AppleDriver::base64urlEncode((string)json_encode($payload, JSON_UNESCAPED_SLASHES));
    $sig = '';
    openssl_sign($input, $sig, $privateKey, OPENSSL_ALGO_SHA256);

    return $input . '.' . AppleDriver::base64urlEncode($sig);
}

class FakeAppleDriver extends AppleDriver
{
    public array $jwksInitial = [];
    public array $jwksRefreshed = [];
    public int $jwksFetches = 0;
    public int $jwksForceFetches = 0;
    public array $tokenResponse = [];
    public array $postCalls = [];

    protected function fetchJwks(bool $forceRefresh = false): array
    {
        $this->jwksFetches++;
        if ($forceRefresh) {
            $this->jwksForceFetches++;

            return ['keys' => $this->jwksRefreshed];
        }

        return ['keys' => $this->jwksInitial];
    }

    protected function post(string $url, array $data, array $headers = []): array
    {
        $this->postCalls[] = ['url' => $url, 'data' => $data];

        return $this->tokenResponse;
    }
}

/* ---------------------------------------------------------------------- */
/* 1. ES256 client_secret (реальная криптография P-256)                    */
/* ---------------------------------------------------------------------- */
echo '--- 1. ES256 client_secret ---', PHP_EOL;

$ecRes = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_EC,
    'curve_name' => 'prime256v1',
]);
$ecPrivatePem = '';
openssl_pkey_export($ecRes, $ecPrivatePem);
$ecDetails = openssl_pkey_get_details($ecRes);
$ecPublicPem = $ecDetails['key'];

$cfg = [
    'client_id' => 'com.example.web',
    'team_id' => 'TEAM123456',
    'key_id' => 'KEY9876543',
    'private_key' => $ecPrivatePem,
];

$driver = new FakeAppleDriver($cfg);
check('AppleDriver::key() === apple и usesFormPost() === true', AppleDriver::key() === 'apple' && $driver->usesFormPost());
check('isConfigured() с полным набором полей', $driver->isConfigured());
check('isConfigured() без private_key = false', !(new FakeAppleDriver(['client_id' => 'a', 'team_id' => 'b', 'key_id' => 'c']))->isConfigured());

$now = 1800000000;
$secret = $driver->clientSecret($now);
$parts = explode('.', $secret);
check('clientSecret возвращает 3-частный JWT', count($parts) === 3);

$secHeader = json_decode((string)AppleDriver::base64urlDecode($parts[0]), true);
$secPayload = json_decode((string)AppleDriver::base64urlDecode($parts[1]), true);
$secRawSig = AppleDriver::base64urlDecode($parts[2]);

check('заголовок client_secret: alg=ES256 и kid', ($secHeader['alg'] ?? '') === 'ES256' && ($secHeader['kid'] ?? '') === 'KEY9876543');
check('claims client_secret: iss, sub, aud, iat, exp',
    ($secPayload['iss'] ?? '') === 'TEAM123456'
    && ($secPayload['sub'] ?? '') === 'com.example.web'
    && ($secPayload['aud'] ?? '') === 'https://appleid.apple.com'
    && ($secPayload['iat'] ?? 0) === $now
    && ($secPayload['exp'] ?? 0) === $now + 300
);
check('подпись client_secret имеет длину ровно 64 байта (raw r||s)', is_string($secRawSig) && strlen($secRawSig) === 64);
check('подпись client_secret проверяется публичным ключом P-256 через OpenSSL',
    is_string($secRawSig)
    && openssl_verify($parts[0] . '.' . $parts[1], rawToDerSignature($secRawSig), $ecPublicPem, OPENSSL_ALGO_SHA256) === 1
);

// Чтение private_key из файла .p8
$p8File = sys_get_temp_dir() . '/pbauth-apple-test-' . getmypid() . '.p8';
file_put_contents($p8File, $ecPrivatePem);
$fileDriver = new FakeAppleDriver(['private_key' => $p8File] + $cfg);
check('private_key поддерживается как путь к файлу .p8', $fileDriver->isConfigured() && count(explode('.', $fileDriver->clientSecret($now))) === 3);
@unlink($p8File);

// redirectUrl
$authUrl = $driver->redirectUrl('https://site.test/auth/apple/callback', 'state123');
check('redirectUrl ведёт на appleid.apple.com с response_mode=form_post и scope=name email',
    str_starts_with($authUrl, 'https://appleid.apple.com/auth/authorize?')
    && str_contains($authUrl, 'response_mode=form_post')
    && str_contains($authUrl, 'scope=name+email')
    && str_contains($authUrl, 'state=state123')
);

/* ---------------------------------------------------------------------- */
/* 2. JWKS -> RSA PEM и верификация id_token RS256                         */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 2. JWKS и верификация id_token ---', PHP_EOL;

$rsa1 = makeRsaKeypair('apple-key-1');
$rsa2 = makeRsaKeypair('apple-key-2');

$rebuiltPem = AppleDriver::jwkToRsaPem($rsa1['jwk']);
check('jwkToRsaPem собирает валидный OpenSSL RSA PEM',
    is_string($rebuiltPem) && openssl_pkey_get_public($rebuiltPem) !== false
);

$driver->jwksInitial = [$rsa1['jwk']];
$driver->jwksRefreshed = [$rsa1['jwk'], $rsa2['jwk']];

$validClaims = [
    'iss' => 'https://appleid.apple.com',
    'aud' => 'com.example.web',
    'sub' => '001234.abcdef123456.7890',
    'email' => 'alice@privaterelay.appleid.com',
    'email_verified' => 'true',
    'iat' => $now - 10,
    'exp' => $now + 600,
];
$validJwt = signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], $validClaims, $rsa1['private']);

$verified = $driver->verifyIdToken($validJwt, $now);
check('валидный RS256 id_token проходит проверку', $verified !== null && $verified['sub'] === '001234.abcdef123456.7890');

// Подделка payload без переподписи
$jwtParts = explode('.', $validJwt);
$tamperedPayload = AppleDriver::base64urlEncode((string)json_encode(['sub' => 'evil'] + $validClaims));
check('подменённый payload отвергается', $driver->verifyIdToken($jwtParts[0] . '.' . $tamperedPayload . '.' . $jwtParts[2], $now) === null);

// Algorithm confusion (none / HS256)
$algNone = AppleDriver::base64urlEncode((string)json_encode(['alg' => 'none', 'kid' => 'apple-key-1']))
    . '.' . $jwtParts[1] . '.';
check('alg=none отвергается', $driver->verifyIdToken($algNone, $now) === null);
$algHs256 = signRs256(['alg' => 'HS256', 'kid' => 'apple-key-1'], $validClaims, $rsa1['private']);
check('alg=HS256 отвергается', $driver->verifyIdToken($algHs256, $now) === null);

// Ошибочные claims: iss, aud, exp, sub
check('чужой iss отвергается', $driver->verifyIdToken(signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], ['iss' => 'https://evil.test'] + $validClaims, $rsa1['private']), $now) === null);
check('чужой aud отвергается', $driver->verifyIdToken(signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], ['aud' => 'com.other.app'] + $validClaims, $rsa1['private']), $now) === null);
check('просроченный exp (>60s) отвергается', $driver->verifyIdToken(signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], ['exp' => $now - 61] + $validClaims, $rsa1['private']), $now) === null);
check('exp в пределах clock skew (<=60s) принимается', $driver->verifyIdToken(signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], ['exp' => $now - 30] + $validClaims, $rsa1['private']), $now) !== null);
check('пустой sub отвергается', $driver->verifyIdToken(signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], ['sub' => ''] + $validClaims, $rsa1['private']), $now) === null);

// Ротация ключей JWKS: ключ 2 отсутствует в первичном кэше, но есть после принудительного обновления
$driver->jwksForceFetches = 0;
$rotatedJwt = signRs256(['alg' => 'RS256', 'kid' => 'apple-key-2'], $validClaims, $rsa2['private']);
$rotated = $driver->verifyIdToken($rotatedJwt, $now);
check('ротация ключей: при неизвестном kid JWKS обновляется и подпись проходит',
    $rotated !== null && $driver->jwksForceFetches === 1
);

/* ---------------------------------------------------------------------- */
/* 3. Полный поток AppleDriver::user() и SocialController handoff          */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 3. Полный поток user() и интеграция ---', PHP_EOL;

$freshNow = time();
$liveJwt = signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], [
    'iss' => 'https://appleid.apple.com',
    'aud' => 'com.example.web',
    'sub' => '001234.live',
    'email' => 'bob@icloud.com',
    'email_verified' => 'true',
    'iat' => $freshNow - 5,
    'exp' => $freshNow + 300,
], $rsa1['private']);

$driver->tokenResponse = ['access_token' => 'at', 'id_token' => $liveJwt];
$user = $driver->user([
    'code' => 'auth-code-123',
    'user' => json_encode(['name' => ['firstName' => 'Bob', 'lastName' => 'Smith']]),
], 'https://site.test/auth/apple/callback');

check('user() возвращает SocialUser с sub, verified email и именем первого входа',
    $user !== null
    && $user->id === '001234.live'
    && $user->email === 'bob@icloud.com'
    && $user->emailVerified === true
    && $user->nickname === 'Bob Smith'
);

// email_verified = "false" (строкой!) НЕ должен стать true
$unverifiedJwt = signRs256(['alg' => 'RS256', 'kid' => 'apple-key-1'], [
    'iss' => 'https://appleid.apple.com',
    'aud' => 'com.example.web',
    'sub' => '001234.unverified',
    'email' => 'unverified@example.com',
    'email_verified' => 'false',
    'iat' => $freshNow - 5,
    'exp' => $freshNow + 300,
], $rsa1['private']);
$driver->tokenResponse = ['access_token' => 'at', 'id_token' => $unverifiedJwt];
$userUnv = $driver->user(['code' => 'c2'], 'https://site.test/auth/apple/callback');
check('email_verified="false" (строкой) даёт emailVerified=false', $userUnv !== null && $userUnv->emailVerified === false);

// Регистрация в реестре, маршрутах, конфиге, локалях и SameSite=Lax handoff
$registrySrc = (string)file_get_contents($root . '/core/components/pbauth/src/Social/DriverRegistry.php');
$socialCtrlSrc = (string)file_get_contents($root . '/core/components/pbauth/src/Http/Controllers/Auth/SocialController.php');
$socialRoutesSrc = (string)file_get_contents($root . '/core/components/pbauth/routes/social.php');

check('DriverRegistry регистрирует apple => AppleDriver', str_contains($registrySrc, "'apple' => Drivers\\AppleDriver::class"));
check('routes/social.php принимает POST /auth/{provider}/callback без csrf/recaptcha', str_contains($socialRoutesSrc, "Route::post('/auth/{provider}/callback'") && str_contains($socialRoutesSrc, "withoutMiddleware(['csrf', 'g-recaptcha-v3'])"));
check('SocialController реализует form_post handoff через кэш для SameSite=Lax',
    str_contains($socialCtrlSrc, 'usesFormPost()')
    && str_contains($socialCtrlSrc, 'storeFormPostHandoff(')
    && str_contains($socialCtrlSrc, 'takeFormPostHandoff(')
);

foreach (['ru', 'en', 'uk', 'de'] as $loc) {
    $arr = require $root . "/core/components/pbauth/lang/{$loc}/auth.php";
    check("{$loc}: social_apple задан", ($arr['social_apple'] ?? '') === 'Apple');
}

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
