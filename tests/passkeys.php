<?php
/**
 * Ключи доступа (Support\Cbor, CoseKey, WebAuthn, Passkeys).
 *
 * Программный аутентификатор (tests/support/soft-authenticator.php) сам
 * генерирует ключи ES256 и RS256 через openssl, собирает authenticatorData,
 * attestationObject и clientDataJSON и подписывает — и всё это прогоняется
 * через настоящие классы: регистрация и вход, затем каждый отрицательный
 * случай отдельной строкой. Затем challenge в сессии (одноразовость, срок,
 * назначение), настройки rpId и origin, параметры для браузера и таблица на
 * подставной базе (tests/fakes/user-state-db.php): лимит, только свой ключ,
 * выключенная настройка, нет таблицы. Где ключи удаляются и где нет, что
 * каждый адрес закрыт выключателем и вход идёт общим путём — по исходникам.
 *
 * Сети и базы нет.
 *
 *   php tests/passkeys.php
 */

namespace Boshnik\PbAuth\Support {
    class Config
    {
        public static array $values = [];

        public static function get(string $key, $default = null)
        {
            return array_key_exists($key, static::$values) ? static::$values[$key] : $default;
        }
    }
}

namespace {
    /** Ровно то, что зовёт Passkeys::publishPlaceholders(). */
    class modX
    {
        public const LOG_LEVEL_ERROR = 1;

        public array $placeholders = [];
        public array $logged = [];
        public array $options = ['site_url' => 'https://example.com/', 'assets_url' => '/assets/'];

        public function getOption(string $key, $options = null, $default = null)
        {
            return $this->options[$key] ?? $default;
        }

        public function setPlaceholder(string $key, $value): void
        {
            $this->placeholders[$key] = $value;
        }

        public function log(int $level, string $message): void
        {
            $this->logged[] = $message;
        }
    }

    define('MODX_SITE_URL', 'https://example.com/');

    $root = __DIR__ . '/../core/components/pbauth/';

    require __DIR__ . '/fakes/user-state-db.php';
    foreach (['WebAuthnException', 'Cbor', 'CoseKey', 'WebAuthn', 'Token', 'SecurityNotice', 'LoginLog', 'UserState', 'Passkeys'] as $class) {
        require $root . "src/Support/{$class}.php";
    }
    require __DIR__ . '/support/soft-authenticator.php';

    use Boshnik\PbAuth\Support\Cbor;
    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\CoseKey;
    use Boshnik\PbAuth\Support\LoginLog;
    use Boshnik\PbAuth\Support\Passkeys as P;
    use Boshnik\PbAuth\Support\SecurityNotice;
    use Boshnik\PbAuth\Support\UserState;
    use Boshnik\PbAuth\Support\WebAuthn as W;
    use Boshnik\PbAuth\Support\WebAuthnException as E;

    $fail = 0;

    function check(string $name, bool $ok, string $detail = ''): void
    {
        global $fail;

        $pad = str_repeat(' ', max(1, 62 - mb_strlen($name)));

        echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

        if (!$ok) {
            $fail++;
        }
    }

    /** Код причины отказа или '' — отказа не было. Прочие исключения — 'other:…'. */
    function reason(callable $fn): string
    {
        try {
            $fn();

            return '';
        } catch (E $e) {
            return $e->reason();
        } catch (\Throwable $e) {
            return 'other:' . get_class($e) . ': ' . $e->getMessage();
        }
    }

    function refused(string $name, callable $fn, string $expected): void
    {
        $got = reason($fn);
        check($name, $got === $expected, "ждали {$expected}, получили " . ($got === '' ? 'успех' : $got));
    }

    $rp = 'example.com';
    $origin = 'https://example.com';
    $origins = [$origin];

    echo '--- CBOR ---', PHP_EOL;

    $samples = [0, 23, 24, 255, 256, 65535, 65536, 4294967295, 4294967296, -1, -24, -25, -257, -65537];
    $intsOk = true;
    foreach ($samples as $n) {
        $intsOk = $intsOk && Cbor::decode(cbor_encode($n)) === $n;
    }
    check('целые всех длин и отрицательные', $intsOk);
    check('байтовая и текстовая строки', Cbor::decode(cbor_encode("\x00\xff")) === "\x00\xff" && Cbor::decode(cbor_encode(new CborText('привет'))) === 'привет');
    check('массив, словарь, вложенность', Cbor::decode(cbor_encode(['a' => [1, [2, ['b' => -3]]], 7 => true])) === ['a' => [1, [2, ['b' => -3]]], 7 => true]);
    check('false, true, null', Cbor::decode(cbor_encode([false, true, null])) === [false, true, null]);
    check('тег отбрасывается, значение остаётся', Cbor::decode("\xc1" . cbor_encode(5)) === 5);
    $offset = 0;
    $twice = cbor_encode(1) . cbor_encode('ab');
    check('decodeAt сдвигает позицию за значение', Cbor::decodeAt($twice, $offset) === 1 && $offset === 1);
    refused('лишние байты после значения', static fn() => Cbor::decode(cbor_encode(1) . "\x00"), E::MALFORMED);
    refused('пустой вход', static fn() => Cbor::decode(''), E::MALFORMED);
    refused('строка длиннее входа', static fn() => Cbor::decode("\x5a\x7f\xff\xff\xff" . 'ab'), E::MALFORMED);
    refused('длина 2^63 - 1', static fn() => Cbor::decode("\x5b\x7f\xff\xff\xff\xff\xff\xff\xff"), E::MALFORMED);
    refused('длина больше PHP_INT_MAX', static fn() => Cbor::decode("\x5b\xff\xff\xff\xff\xff\xff\xff\xff"), E::MALFORMED);
    refused('массив на миллиард элементов', static fn() => Cbor::decode("\x9a\x3b\x9a\xca\x00\x01"), E::MALFORMED);
    refused('словарь на миллиард пар', static fn() => Cbor::decode("\xba\x3b\x9a\xca\x00\x01\x02"), E::MALFORMED);
    refused('вложенность глубже 16', static fn() => Cbor::decode(str_repeat("\x81", 40) . "\x00"), E::MALFORMED);
    refused('неопределённая длина', static fn() => Cbor::decode("\x9f\x01\xff"), E::MALFORMED);
    refused('число с плавающей точкой', static fn() => Cbor::decode("\xfb" . str_repeat("\x00", 8)), E::MALFORMED);
    refused('текстовая строка не UTF-8', static fn() => Cbor::decode("\x62\xc3\x28"), E::MALFORMED);
    refused('ключ словаря повторяется', static fn() => Cbor::decode("\xa2\x01\x01\x01\x02"), E::MALFORMED);
    refused('ключ словаря — массив', static fn() => Cbor::decode("\xa1\x80\x01"), E::MALFORMED);
    refused('зарезервированный заголовок', static fn() => Cbor::decode("\x1c"), E::MALFORMED);

    $soft = new SoftAuthenticator('es256');
    $challenge = W::challenge();
    $sample = $soft->register($challenge, $rp, $origin)['attestationObject'];
    $truncatedOk = true;
    for ($i = 0; $i < strlen($sample); $i++) {
        $truncatedOk = $truncatedOk && reason(static fn() => Cbor::decode(substr($sample, 0, $i))) === E::MALFORMED;
    }
    check('каждый обрезок attestationObject — отказ', $truncatedOk);

    mt_srand(20261215);
    $garbageOk = true;
    $started = microtime(true);
    for ($i = 0; $i < 3000; $i++) {
        $bytes = '';
        $length = mt_rand(1, 64);
        for ($j = 0; $j < $length; $j++) {
            $bytes .= chr(mt_rand(0, 255));
        }
        $got = reason(static fn() => Cbor::decode($bytes));
        $garbageOk = $garbageOk && ($got === '' || $got === E::MALFORMED);
    }
    check('3000 мусорных входов: только отказ или значение', $garbageOk);
    check('мусор разбирается быстро (без зависания)', microtime(true) - $started < 5);

    echo PHP_EOL, '--- Ключ COSE ---', PHP_EOL;

    $es = new SoftAuthenticator('es256');
    $rs = new SoftAuthenticator('rs256');
    $esKey = CoseKey::toPem($es->cose());
    $rsKey = CoseKey::toPem($rs->cose());
    check('ES256 в PEM', $esKey['alg'] === -7 && str_starts_with($esKey['pem'], '-----BEGIN PUBLIC KEY-----'));
    check('RS256 в PEM', $rsKey['alg'] === -257 && str_starts_with($rsKey['pem'], '-----BEGIN PUBLIC KEY-----'));
    check('PEM совпадает с ключом openssl', $esKey['pem'] === openssl_pkey_get_details($es->privateKey())['key'] && $rsKey['pem'] === openssl_pkey_get_details($rs->privateKey())['key']);

    $weak = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 1024]);
    $weakDetails = openssl_pkey_get_details($weak);
    refused('RSA 1024 бит', static fn() => CoseKey::toPem([1 => 3, 3 => -257, -1 => $weakDetails['rsa']['n'], -2 => $weakDetails['rsa']['e']]), E::KEY);
    refused('EdDSA (-8) не поддерживается', static fn() => CoseKey::toPem([1 => 1, 3 => -8, -1 => 6, -2 => str_repeat("\x01", 32)]), E::ALGORITHM);
    refused('ES384 (-35) не поддерживается', static fn() => CoseKey::toPem([3 => -35] + $es->cose()), E::ALGORITHM);
    refused('ES256 с типом RSA', static fn() => CoseKey::toPem([1 => 3] + $es->cose()), E::ALGORITHM);
    refused('кривая не P-256', static fn() => CoseKey::toPem([-1 => 2] + $es->cose()), E::ALGORITHM);
    refused('координата 31 байт', static fn() => CoseKey::toPem([-2 => str_repeat("\x01", 31)] + $es->cose()), E::KEY);
    refused('точка не на кривой', static fn() => CoseKey::toPem([-3 => str_repeat("\x01", 32)] + $es->cose()), E::KEY);
    refused('без алгоритма', static fn() => CoseKey::toPem(array_diff_key($es->cose(), [3 => 0])), E::KEY);
    refused('не словарь', static fn() => CoseKey::toPem('abc'), E::KEY);
    check('подпись неизвестным алгоритмом — нет', !CoseKey::verify('x', 'y', $esKey['pem'], -8));
    check('битая PEM — нет, без исключения', !CoseKey::verify('x', 'y', "-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n", -7));

    echo PHP_EOL, '--- Регистрация ---', PHP_EOL;

    $register = static function (SoftAuthenticator $soft, array $o = [], ?string $expected = null, ?array $allowed = null) use ($rp, $origin, $origins) {
        $challenge = W::challenge();
        $r = $soft->register($challenge, $rp, $origin, $o);

        return W::verifyRegistration($r['clientDataJSON'], $r['attestationObject'], $expected ?? $challenge, $rp, $allowed ?? $origins);
    };

    foreach (['es256' => $es, 'rs256' => $rs] as $type => $soft) {
        $v = $register($soft);
        check("{$type}: принят, идентификатор и ключ те же", $v['credential_id'] === $soft->credentialId && $v['alg'] === ($type === 'es256' ? -7 : -257) && openssl_pkey_get_public($v['public_key']) !== false);
        check("{$type}: счётчик 0, AAGUID, флаги копий", $v['sign_count'] === 0 && $v['aaguid'] === '11111111-1111-1111-1111-111111111111' && $v['backup_eligible'] === false && $v['backed_up'] === false);
    }
    $synced = $register($es, ['flags' => W::FLAG_UP | W::FLAG_UV | W::FLAG_AT | W::FLAG_BE | W::FLAG_BS]);
    check('синхронизируемый ключ: BE и BS', $synced['backup_eligible'] && $synced['backed_up']);
    check('любой формат аттестации, attStmt не читается', reason(static fn() => $register($es, ['fmt' => 'packed', 'attStmt' => ['alg' => -7, 'sig' => 'мусор']])) === '');
    check('localhost по http — если разрешён', reason(static function () use ($es) {
        $challenge = W::challenge();
        $r = $es->register($challenge, 'localhost', 'http://localhost:8080');
        W::verifyRegistration($r['clientDataJSON'], $r['attestationObject'], $challenge, 'localhost', P::origins('localhost:8080', []));
    }) === '');

    refused('чужой origin', static fn() => $register($es, ['origin' => 'https://evil.example']), E::ORIGIN);
    refused('поддомен — не тот же origin', static fn() => $register($es, ['origin' => 'https://www.example.com']), E::ORIGIN);
    refused('http вместо https', static fn() => $register($es, ['origin' => 'http://example.com']), E::ORIGIN);
    refused('чужой challenge', static fn() => $register($es, [], W::challenge()), E::CHALLENGE);
    refused('пустой challenge на сервере', static fn() => $register($es, [], ''), E::CHALLENGE);
    refused('тип webauthn.get', static fn() => $register($es, ['type' => W::GET]), E::TYPE);
    refused('вызов из чужого iframe', static fn() => $register($es, ['clientData' => SoftAuthenticator::clientData(W::CREATE, 'x', $origin, ['crossOrigin' => true])]), E::CHALLENGE);
    refused('crossOrigin true при верном challenge', static function () use ($es, $rp, $origin, $origins) {
        $challenge = W::challenge();
        $r = $es->register($challenge, $rp, $origin, ['clientData' => SoftAuthenticator::clientData(W::CREATE, $challenge, $origin, ['crossOrigin' => true])]);
        W::verifyRegistration($r['clientDataJSON'], $r['attestationObject'], $challenge, $rp, $origins);
    }, E::CROSS_ORIGIN);
    refused('clientDataJSON не JSON', static fn() => $register($es, ['clientData' => 'не json']), E::MALFORMED);
    refused('хеш другого rpId', static fn() => $register($es, ['rpId' => 'evil.example']), E::RP_ID);
    refused('нет флага UP', static fn() => $register($es, ['flags' => W::FLAG_UV | W::FLAG_AT]), E::USER_PRESENT);
    refused('нет флага UV', static fn() => $register($es, ['flags' => W::FLAG_UP | W::FLAG_AT]), E::USER_VERIFIED);
    refused('нет данных ключа (AT)', static fn() => $register($es, ['flags' => W::FLAG_UP | W::FLAG_UV]), E::MALFORMED);
    refused('BS без BE', static fn() => $register($es, ['flags' => W::FLAG_UP | W::FLAG_UV | W::FLAG_AT | W::FLAG_BS]), E::MALFORMED);
    refused('неизвестный алгоритм ключа', static fn() => $register($es, ['cose' => [1 => 1, 3 => -8, -1 => 6, -2 => str_repeat("\x01", 32)]]), E::ALGORITHM);
    refused('идентификатор 1024 байта', static fn() => $register($es, ['credentialId' => str_repeat("\x07", 1024)]), E::CREDENTIAL_ID);
    check('идентификатор 1023 байта проходит', reason(static fn() => $register($es, ['credentialId' => str_repeat("\x07", 1023)])) === '');

    $good = $es->register($challenge = W::challenge(), $rp, $origin);
    $att = Cbor::decode($good['attestationObject']);
    refused('обрезанный attestationObject', static fn() => W::verifyRegistration($good['clientDataJSON'], substr($good['attestationObject'], 0, -5), $challenge, $rp, $origins), E::MALFORMED);
    refused('мусор вместо attestationObject', static fn() => W::verifyRegistration($good['clientDataJSON'], random_bytes(200), $challenge, $rp, $origins), E::MALFORMED);
    refused('attestationObject без authData', static fn() => W::verifyRegistration($good['clientDataJSON'], cbor_encode(['fmt' => new CborText('none'), 'attStmt' => []]), $challenge, $rp, $origins), E::MALFORMED);
    refused('authData текстом, а не байтами — тоже строка, но обрезана', static fn() => W::verifyRegistration($good['clientDataJSON'], cbor_encode(['fmt' => new CborText('none'), 'attStmt' => [], 'authData' => substr($att['authData'], 0, 40)]), $challenge, $rp, $origins), E::MALFORMED);
    refused('лишние байты в authData', static fn() => W::verifyRegistration($good['clientDataJSON'], cbor_encode(['fmt' => new CborText('none'), 'attStmt' => [], 'authData' => $att['authData'] . "\x00"]), $challenge, $rp, $origins), E::MALFORMED);
    refused('attStmt не словарь', static fn() => W::verifyRegistration($good['clientDataJSON'], cbor_encode(['fmt' => new CborText('none'), 'attStmt' => 5, 'authData' => $att['authData']]), $challenge, $rp, $origins), E::MALFORMED);
    $withExt = substr($att['authData'], 0, 32) . chr(ord($att['authData'][32]) | W::FLAG_ED) . substr($att['authData'], 33) . cbor_encode(['credProtect' => 2]);
    check('расширения после ключа разбираются', reason(static fn() => W::verifyRegistration($good['clientDataJSON'], cbor_encode(['fmt' => new CborText('none'), 'attStmt' => [], 'authData' => $withExt]), $challenge, $rp, $origins)) === '');

    echo PHP_EOL, '--- Вход ---', PHP_EOL;

    $assertWith = static function (SoftAuthenticator $soft, array $stored, array $o = [], ?string $expected = null) use ($rp, $origin, $origins) {
        $challenge = W::challenge();
        $a = $soft->assert($challenge, $rp, $origin, $o);

        return W::verifyAssertion($a['clientDataJSON'], $a['authenticatorData'], $a['signature'], $expected ?? $challenge, $rp, $origins, $stored['public_key'], $stored['alg'], $stored['count']);
    };

    foreach (['es256', 'rs256'] as $type) {
        $soft = new SoftAuthenticator($type);
        $key = $register($soft);
        $stored = ['public_key' => $key['public_key'], 'alg' => $key['alg'], 'count' => 0];
        $first = $assertWith($soft, $stored);
        $stored['count'] = $first['sign_count'];
        $second = $assertWith($soft, $stored);
        check("{$type}: вход, счётчик растёт", $first['sign_count'] === 1 && $second['sign_count'] === 2);
    }

    $soft = new SoftAuthenticator('es256');
    $key = $register($soft);
    $stored = ['public_key' => $key['public_key'], 'alg' => $key['alg'], 'count' => 5];
    $soft->signCount = 5;

    refused('испорченная подпись', static function () use ($soft, $stored, $rp, $origin, $origins) {
        $challenge = W::challenge();
        $a = $soft->assert($challenge, $rp, $origin);
        $sig = $a['signature'];
        $sig[10] = chr(ord($sig[10]) ^ 0x01);
        W::verifyAssertion($a['clientDataJSON'], $a['authenticatorData'], $sig, $challenge, $rp, $origins, $stored['public_key'], $stored['alg'], $stored['count']);
    }, E::SIGNATURE);
    refused('подпись другим ключом', static fn() => $assertWith($soft, $stored, ['signer' => (new SoftAuthenticator('es256'))->privateKey()]), E::SIGNATURE);
    refused('подпись ключом RS256 под ES256', static fn() => $assertWith($soft, ['alg' => -257] + $stored), E::SIGNATURE);
    refused('подменён clientDataJSON после подписи', static function () use ($soft, $stored, $rp, $origin, $origins) {
        $challenge = W::challenge();
        $a = $soft->assert($challenge, $rp, $origin);
        W::verifyAssertion(SoftAuthenticator::clientData(W::GET, $challenge, $origin, ['extra' => 1]), $a['authenticatorData'], $a['signature'], $challenge, $rp, $origins, $stored['public_key'], $stored['alg'], $stored['count']);
    }, E::SIGNATURE);
    refused('откат счётчика: тот же', static fn() => $assertWith($soft, $stored, ['count' => 5]), E::COUNTER);
    refused('откат счётчика: меньше', static fn() => $assertWith($soft, $stored, ['count' => 3]), E::COUNTER);
    refused('сохранён 5, пришёл 0', static fn() => $assertWith($soft, $stored, ['count' => 0]), E::COUNTER);
    check('счётчик больше сохранённого — проходит', reason(static fn() => $assertWith($soft, $stored, ['count' => 9])) === '');
    $zero = new SoftAuthenticator('es256');
    $zero->counting = false;
    $zeroKey = $register($zero);
    $zeroStored = ['public_key' => $zeroKey['public_key'], 'alg' => $zeroKey['alg'], 'count' => 0];
    check('вечный ноль: три входа подряд', reason(static function () use ($assertWith, $zero, $zeroStored) {
        $assertWith($zero, $zeroStored);
        $assertWith($zero, $zeroStored);
        $assertWith($zero, $zeroStored);
    }) === '');
    check('решение о счётчике таблицей', W::counterAccepted(0, 0) && W::counterAccepted(0, 1) && W::counterAccepted(4, 5) && !W::counterAccepted(5, 5) && !W::counterAccepted(5, 0) && !W::counterAccepted(1, 0));

    refused('вход: чужой origin', static fn() => $assertWith($soft, ['count' => 0] + $stored, ['origin' => 'https://evil.example']), E::ORIGIN);
    refused('вход: чужой challenge', static fn() => $assertWith($soft, ['count' => 0] + $stored, [], W::challenge()), E::CHALLENGE);
    refused('вход: тип webauthn.create', static fn() => $assertWith($soft, ['count' => 0] + $stored, ['type' => W::CREATE]), E::TYPE);
    refused('вход: хеш другого rpId', static fn() => $assertWith($soft, ['count' => 0] + $stored, ['rpId' => 'evil.example']), E::RP_ID);
    refused('вход: нет флага UP', static fn() => $assertWith($soft, ['count' => 0] + $stored, ['flags' => W::FLAG_UV]), E::USER_PRESENT);
    refused('вход: нет флага UV', static fn() => $assertWith($soft, ['count' => 0] + $stored, ['flags' => W::FLAG_UP]), E::USER_VERIFIED);
    refused('вход: authData короче 37 байт', static fn() => W::parseAuthenticatorData(str_repeat("\x00", 36)), E::MALFORMED);

    echo PHP_EOL, '--- Ключ и владелец (checkAssertion) ---', PHP_EOL;

    $handle = random_bytes(32);
    $soft->userHandle = $handle;
    $row = ['id' => 1, 'user_id' => 7, 'rp_id' => $rp, 'public_key' => $key['public_key'], 'alg' => $key['alg'], 'sign_count' => 0];
    $assertRow = static function (array $row, string $owner, array $o = []) use ($soft, $rp, $origin, $origins) {
        $challenge = W::challenge();
        $a = $soft->assert($challenge, $rp, $origin, $o);
        if (array_key_exists('userHandle', $o)) {
            $a['userHandle'] = $o['userHandle'];
        }

        return P::checkAssertion($row, $owner, $a, $challenge, $rp, $origins);
    };
    check('свой userHandle — вход', reason(static fn() => $assertRow($row, $handle)) === '');
    refused('чужой userHandle', static fn() => $assertRow($row, $handle, ['userHandle' => random_bytes(32)]), E::KEY);
    refused('пустой userHandle', static fn() => $assertRow($row, $handle, ['userHandle' => '']), E::KEY);
    refused('у владельца нет идентификатора', static fn() => $assertRow($row, ''), E::KEY);
    refused('ключ заведён под другим rpId', static fn() => $assertRow(['rp_id' => 'stage.example.com'] + $row, $handle), E::RP_ID);
    refused('счётчик строки проверяется', static fn() => $assertRow(['sign_count' => 1000] + $row, $handle), E::COUNTER);

    echo PHP_EOL, '--- Challenge в сессии ---', PHP_EOL;

    $_SESSION = [];
    Config::$values = [];
    $now = 1_800_000_000;
    $c = P::issueChallenge(P::REGISTER, 7, $rp, $now);
    check('32 случайных байта, в сессии base64url', strlen($c) === 32 && ($_SESSION[P::SESSION][P::REGISTER]['challenge'] ?? '') === W::base64urlEncode($c));
    check('свой — выдаётся', P::takeChallenge(P::REGISTER, 7, $rp, $now + 10) === $c);
    check('повтор того же challenge — нет', P::takeChallenge(P::REGISTER, 7, $rp, $now + 11) === null);
    check('после проверки сессия чиста', !isset($_SESSION[P::SESSION]));

    P::issueChallenge(P::REGISTER, 7, $rp, $now);
    check('просроченный — нет', P::takeChallenge(P::REGISTER, 7, $rp, $now + 301) === null);
    check('просроченный тоже гасится', !isset($_SESSION[P::SESSION][P::REGISTER]));
    P::issueChallenge(P::REGISTER, 7, $rp, $now);
    check('другому пользователю — нет и гасится', P::takeChallenge(P::REGISTER, 8, $rp, $now) === null && P::takeChallenge(P::REGISTER, 7, $rp, $now) === null);
    P::issueChallenge(P::REGISTER, 7, $rp, $now);
    check('под другой rpId — нет', P::takeChallenge(P::REGISTER, 7, 'evil.example', $now) === null);
    $login = P::issueChallenge(P::LOGIN, 0, $rp, $now);
    $reg = P::issueChallenge(P::REGISTER, 7, $rp, $now);
    check('назначения не путаются', P::takeChallenge(P::LOGIN, 7, $rp, $now) === null && P::takeChallenge(P::REGISTER, 7, $rp, $now) === $reg);
    $login = P::issueChallenge(P::LOGIN, 0, $rp, $now);
    $login2 = P::issueChallenge(P::LOGIN, 0, $rp, $now);
    check('новый выданный перекрывает прежний', $login !== $login2 && P::takeChallenge(P::LOGIN, 0, $rp, $now) === $login2);
    Config::$values = ['passkey_timeout' => 5];
    check('срок не меньше 30 секунд', P::timeout() === 30);
    Config::$values = ['passkey_timeout' => 86400];
    check('срок не больше 10 минут', P::timeout() === 600);
    Config::$values = [];

    echo PHP_EOL, '--- Настройки, rpId и origin ---', PHP_EOL;

    check('по умолчанию выключено, 10 ключей, 300 с, без кода', !P::enabled() && P::limit() === 10 && P::timeout() === 300 && !P::twoFactor() && P::freshLogin() === 600);
    check('rpId — хост запроса без порта', P::rpId('Example.COM:8443') === 'example.com' && P::rpId('comstil2.boshnik.com') === 'comstil2.boshnik.com');
    Config::$values = ['passkey_rp_id' => 'Boshnik.com'];
    check('rpId из настройки', P::rpId('comstil2.boshnik.com') === 'boshnik.com');
    Config::$values = [];
    check('rpId годится для своего хоста и поддомена', W::rpIdMatchesHost('example.com', 'example.com') && W::rpIdMatchesHost('example.com', 'a.example.com') && !W::rpIdMatchesHost('example.com', 'badexample.com') && !W::rpIdMatchesHost('a.example.com', 'example.com'));
    check('origin по умолчанию — https://хост', P::origins('example.com') === ['https://example.com']);
    check('порт хоста сохраняется', P::origins('example.com:8443') === ['https://example.com:8443']);
    check('localhost: https и http', P::origins('localhost:8080') === ['https://localhost:8080', 'http://localhost:8080']);
    check('из настройки: список', P::origins('x.test', ['https://a.example', 'https://b.example/']) === ['https://a.example', 'https://b.example']);
    check('из настройки: строка через запятую', P::origins('x.test', 'https://a.example, https://B.example:443') === ['https://a.example', 'https://b.example']);
    check('из настройки: http не для localhost отброшен', P::origins('example.com', ['http://example.com', 'https://ok.example']) === ['https://ok.example']);
    check('из настройки: мусор отброшен, остаётся хост', P::origins('example.com', ['javascript:alert(1)', 'https://u:p@example.com', 'https://example.com/path']) === ['https://example.com']);
    check('origin нормализуется', W::normalizeOrigin('HTTPS://Example.com:443/') === 'https://example.com' && W::normalizeOrigin('https://example.com?x') === null && W::normalizeOrigin('ftp://example.com') === null);
    check('имя сайта в диалоге', P::rpName('Comstil') === 'Comstil' && P::rpName('') === 'MODX');
    Config::$values = ['passkey_rp_name' => 'Ком-Стиль'];
    check('имя из настройки', P::rpName('Comstil') === 'Ком-Стиль');
    Config::$values = [];

    $handle = random_bytes(32);
    $options = P::creationOptions($challenge = W::challenge(), $rp, 'Example', $handle, 'ivan', '', [
        ['credential_id' => 'AAEC', 'transports' => 'internal,hybrid'],
        ['credential_id' => 'AwQF', 'transports' => ''],
    ]);
    check('create: attestation none', $options['attestation'] === 'none');
    check('create: ключ только резидентный, UV обязателен', $options['authenticatorSelection'] === ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required']);
    check('create: только ES256 и RS256', array_column($options['pubKeyCredParams'], 'alg') === [-7, -257]);
    check('create: user.id — идентификатор, не логин', $options['user']['id'] === W::base64urlEncode($handle) && $options['user']['name'] === 'ivan' && $options['user']['displayName'] === 'ivan');
    check('create: excludeCredentials с транспортами', $options['excludeCredentials'] === [['type' => 'public-key', 'id' => 'AAEC', 'transports' => ['internal', 'hybrid']], ['type' => 'public-key', 'id' => 'AwQF']]);
    check('create: challenge и rp', $options['challenge'] === W::base64urlEncode($challenge) && $options['rp'] === ['id' => $rp, 'name' => 'Example'] && $options['timeout'] === 300000);
    $request = P::requestOptions($challenge, $rp);
    check('get: без allowCredentials, UV обязателен', !array_key_exists('allowCredentials', $request) && $request['userVerification'] === 'required' && $request['rpId'] === $rp);
    check('транспорты: только известные', P::encodeTransports(['usb', 'internal', '<x>', 5, 'usb']) === 'usb,internal' && P::decodeTransports('usb,bogus,nfc') === ['usb', 'nfc']);
    check('имя ключа: без разметки и управляющих, 64 знака', P::cleanName(" Мой\n<b>ключ</b>\t ") === 'Мой b ключ /b' && mb_strlen(P::cleanName(str_repeat('я', 100))) === 64);
    check('base64url туда и обратно', W::base64urlDecode(W::base64urlEncode("\xfb\xff\x00")) === "\xfb\xff\x00" && W::base64urlDecode('a') === null && W::base64urlDecode('**') === null && W::base64urlDecode(['x']) === null);

    $modx = new modX();
    $GLOBALS['modx'] = $modx;
    P::publishPlaceholders($modx);
    check('выключено — плейсхолдеров нет', $modx->placeholders === []);
    Config::$values = ['passkeys_enabled' => true];
    P::publishPlaceholders($modx);
    check('плейсхолдеры окна входа', $modx->placeholders === [
        'pbauth.passkey_login' => '1',
        'pbauth.passkey_login_options' => 'https://example.com/login/passkey/options',
        'pbauth.passkey_login_submit' => 'https://example.com/login/passkey',
        'pbauth.passkey_login_script' => '/assets/components/pbauth/js/passkeys.js',
    ]);

    echo PHP_EOL, '--- Таблица ---', PHP_EOL;

    $rows = static fn(): array => array_values(FakeDb::$tables[P::TABLE] ?? []);
    $credential = static fn(string $id, int $count = 0): array => ['credential_id' => $id, 'public_key' => $key['public_key'], 'alg' => -7, 'sign_count' => $count, 'backup_eligible' => true, 'backed_up' => true, 'aaguid' => ''];

    FakeDb::reset();
    Config::$values = [];
    FakeDb::$tables[P::TABLE] = [1 => ['id' => 1, 'user_id' => 7, 'credential_hash' => P::credentialHash('abc'), 'credential_id' => W::base64urlEncode('abc')]];
    FakeDb::resetCounts();
    check('выключено — таблица не читается', P::find('abc') === null && P::listFor(7) === [] && P::add(7, $credential('x'), 'n', [], $rp) === null && P::remove(7, 1) === null && array_sum(FakeDb::$queries) === 0);
    check('выключено — с пользователем ключи всё равно удаляются', P::forgetAll(7) === 1 && $rows() === []);

    Config::$values = ['passkeys_enabled' => true, 'passkey_limit' => 2];
    FakeDb::reset();
    $id1 = P::add(7, $credential("\x01\x02"), ' Телефон ', ['internal', 'hybrid'], $rp, $now);
    $row1 = $rows()[0] ?? [];
    check('ключ записан', $id1 === 1 && $row1['user_id'] === 7 && $row1['name'] === 'Телефон' && $row1['transports'] === 'internal,hybrid' && $row1['rp_id'] === $rp);
    check('идентификатор: base64url и sha256', $row1['credential_id'] === W::base64urlEncode("\x01\x02") && $row1['credential_hash'] === hash('sha256', "\x01\x02"));
    check('created_at, last_used_at 0, копии', $row1['created_at'] === $now && $row1['last_used_at'] === 0 && $row1['backup_eligible'] === 1 && $row1['backed_up'] === 1);
    check('поиск по идентификатору', (P::find("\x01\x02")['id'] ?? 0) === 1 && P::find("\x01\x03") === null);
    FakeDb::resetCounts();
    check('идентификатор длиннее 1023 байт — без запроса', P::find(str_repeat("\x01", 1024)) === null && array_sum(FakeDb::$queries) === 0);
    check('тот же ключ второй раз — нет', P::add(8, $credential("\x01\x02"), '', [], $rp) === null);
    check('ключ длиннее 1023 байт не пишется', P::add(7, $credential(str_repeat("\x01", 1024)), '', [], $rp) === null);
    $id2 = P::add(7, $credential("\x03"), '', [], $rp);
    check('второй ключ — в пределе', $id2 === 2 && !P::underLimit(count(P::listFor(7))));
    check('превышение passkey_limit — нет', P::add(7, $credential("\x04"), '', [], $rp) === null && count(P::listFor(7)) === 2);
    $id3 = P::add(8, $credential("\x05"), '', [], $rp);
    check('у другого пользователя свой предел', $id3 === 3);

    P::touch(1, 12, false, $now + 60);
    $touched = P::find("\x01\x02");
    check('вход обновляет счётчик, BS и время', $touched['sign_count'] === 12 && $touched['backed_up'] === 0 && $touched['last_used_at'] === $now + 60);
    check('список: недавно использованные сверху', array_column(P::listFor(7), 'id') === [1, 2]);

    check('чужой ключ не удаляется', P::remove(8, 1) === null && P::find("\x01\x02") !== null);
    $removed = P::remove(7, 1);
    check('свой удаляется и возвращается строкой', ($removed['id'] ?? 0) === 1 && P::find("\x01\x02") === null);
    check('несуществующий — нет', P::remove(7, 99) === null);
    check('с пользователем удаляются все его ключи', P::forgetAll(7) === 1 && array_column($rows(), 'user_id') === [8]);

    FakeDb::reset();
    FakeDb::$missing = [P::TABLE];
    $modx->logged = [];
    check('нет таблицы — без исключений', P::find('abc') === null && P::listFor(7) === [] && P::add(7, $credential('x'), '', [], $rp) === null && P::remove(7, 1) === null && P::forgetAll(7) === 0);
    check('нет таблицы — строки в лог MODX', count($modx->logged) >= 5);
    FakeDb::$missing = [];

    echo PHP_EOL, '--- Идентификатор пользователя ---', PHP_EOL;

    FakeDb::reset();
    UserState::flush();
    check('без создания — пусто', P::userHandle(7) === '');
    $h7 = P::userHandle(7, true);
    check('32 случайных байта', strlen($h7) === 32);
    check('второй раз — тот же', P::userHandle(7, true) === $h7 && P::userHandle(7) === $h7);
    check('у другого пользователя другой', P::userHandle(8, true) !== $h7);
    check('не id и не логин', !str_contains($h7, '7') || $h7 !== '7');
    UserState::claimPasskeyHandle(7, 'другой');
    check('записанный не перетирается', P::userHandle(7) === $h7);
    FakeDb::$missing = [UserState::TABLE];
    UserState::flush();
    check('нет таблицы — пусто, без исключения', P::userHandle(9, true) === '');
    FakeDb::$missing = [];

    echo PHP_EOL, '--- Подключение (по исходникам) ---', PHP_EOL;

    $src = static fn(string $path): string => (string)file_get_contents($root . $path);
    $body = static function (string $code, string $method): string {
        return preg_match('~function ' . $method . '\(.*?\n    \}~s', $code, $m) ? $m[0] : '';
    };
    $ctl = $src('src/Http/Controllers/Auth/PasskeyController.php');
    foreach (['registerOptions', 'register', 'delete', 'loginOptions', 'login'] as $method) {
        check("{$method}: выключено — 404 первым делом", (bool)preg_match('~function ' . $method . '\(Request \$request\)\s*\{\s*\$this->guardEnabled\(\);~', $ctl));
    }
    check('guardEnabled — abort(404) по passkeys_enabled', (bool)preg_match('~function guardEnabled\(\): void\s*\{\s*if \(!Passkeys::enabled\(\)\) \{\s*abort\(404\);~', $ctl));
    // Request::host() появился в PageBlocks позже (c1116027): на dev и на
    // боевом его нет, и вызов без проверки давал 500 на /login/passkey*.
    $hostCalls = substr_count($ctl, '$request->host()');
    check('домен запроса: host() только под method_exists, иначе http_host', $hostCalls === 1 && (bool)preg_match('~function requestHost\(Request \$request\): string\s*\{\s*if \(method_exists\(\$request, \'host\'\)\) \{\s*return \(string\)\$request->host\(\);\s*\}\s*return \(string\)\$this->modx->getOption\(\'http_host\', null, \'\'\);~', $ctl) && !str_contains($body($ctl, 'rpId') . $body($ctl, 'origins'), '$request->host('));
    $routes = $src('routes/auth.php');
    foreach (['passkeyLoginOptions' => "'/login/passkey/options'", 'passkeyLogin' => "'/login/passkey'", 'passkeyRegisterOptions' => "'/profile/passkeys/options'", 'passkeyRegister' => "'/profile/passkeys'", 'passkeyRename' => "'/profile/passkeys/rename'", 'passkeyDelete' => "'/profile/passkeys/delete'"] as $name => $uri) {
        check("маршрут {$name}", (bool)preg_match('~Route::post\(' . preg_quote($uri, '~') . ', Controllers::action\(\'passkey\', \'\w+\'\)\)(?:\s*->withoutMiddleware\([^)]+\))?\s*->name\(\'' . $name . '\'\)~', $routes));
    }
    $guest = substr($routes, (int)strpos($routes, "Route::middleware('guest')"), (int)strpos($routes, "Route::middleware('auth')") - (int)strpos($routes, "Route::middleware('guest')"));
    check('вход ключом — только гостю, профиль — вошедшему', str_contains($guest, 'passkeyLogin') && !str_contains($guest, 'passkeyRegister'));
    check('подтверждение до параметров добавления', (bool)preg_match('~function registerOptions.*?confirmOwner\(\$user, \$request\).*?issueChallenge\(Passkeys::REGISTER~s', $ctl));
    check('менеджер под пользователем ключ не добавляет', str_contains($body($ctl, 'registerOptions'), 'Impersonation::active($this->modx)'));
    check('добавление: лимит проверяется дважды', substr_count($body($ctl, 'registerOptions') . $body($ctl, 'register'), 'Passkeys::underLimit(') === 2);
    check('challenge гасится до валидации ответа', (bool)preg_match('~takeChallenge\(Passkeys::REGISTER.*?->validate\(~s', $body($ctl, 'register')) && (bool)preg_match('~takeChallenge\(Passkeys::LOGIN.*?->validate\(~s', $body($ctl, 'login')));
    check('удаление — только своего (id пользователя из сессии)', str_contains($body($ctl, 'delete'), 'Passkeys::remove((int)$user->get(\'id\'), (int)$validated[\'id\'])'));
    check('письма и журнал о ключах', substr_count($ctl, 'SecurityNotice::send($user, SecurityNotice::PASSKEY_') === 2 && str_contains($ctl, 'LoginLog::PASSKEY_ADDED') && str_contains($ctl, 'LoginLog::PASSKEY_REMOVED'));
    check('без пароля и без 2FA — свежий вход', (bool)preg_match('~if \(\$passwordless && !\$twoFactorOn\) \{\s*if \(static::freshLogin\(LogoutEverywhere::startedAt\(\$userId\)~', $ctl));
    $fresh = '\\Boshnik\\PbAuth\\Http\\Controllers\\Auth\\PasskeyController';
    check('свежий вход: таблица', (static function () use ($root): bool {
        // Метод статический и без MODX: берём его исходник отдельно.
        $code = (string)file_get_contents($root . 'src/Http/Controllers/Auth/PasskeyController.php');
        preg_match('~public static function freshLogin\(\?int \$startedAt, int \$now, int \$window\): bool\s*\{(.*?)\n    \}~s', $code, $m);
        $fn = eval('return static function (?int $startedAt, int $now, int $window): bool {' . ($m[1] ?? 'return true;') . '};');

        return $fn(1000, 1100, 600) && $fn(1000, 1600, 600) && !$fn(1000, 1601, 600) && !$fn(null, 1100, 600) && !$fn(0, 100, 600) && !$fn(2000, 1100, 600);
    })());

    $signIn = $body($ctl, 'passkeySignIn');
    check('вход: блокировка, активность, allowed_ip', str_contains($signIn, '$this->beforeWebLogin(') && str_contains($signIn, '$this->checkIsBlocked($user)') && str_contains($signIn, '$this->userSettingsDenial('));
    check('вход: сессия, события, журнал способом passkey', str_contains($signIn, '$this->authenticate($user, $attributes)') && str_contains($signIn, '$this->fireWebLogin(') && str_contains($signIn, '$this->recordLogin($user, LoginLog::METHOD_PASSKEY)') && str_contains($signIn, 'Dispatcher::AFTER_LOGIN'));
    check('вход: код 2FA только при passkey_two_factor', str_contains($signIn, 'if (Passkeys::twoFactor() && $this->requiresTwoFactor($user))') && str_contains($signIn, 'LoginLog::METHOD_PASSKEY)]'));
    check('вход: пароль по утечкам не проверяется', !str_contains($ctl, 'PasswordLeak'));
    check('вход: адрес возврата через SafeRedirect', str_contains($body($ctl, 'passkeyRedirect'), '$this->safeRedirect($back)') && str_contains($body($ctl, 'requestedBack'), '$this->safeRedirect('));
    check('вход: лимит с адреса на оба запроса', str_contains($body($ctl, 'loginOptions'), '$this->loginThrottled($request)') && str_contains($body($ctl, 'login'), '$this->loginThrottled($request)'));
    check('вход: отказ один и тот же текст', substr_count($body($ctl, 'login'), "lang('auth.passkey_login_failed')") === 1 && !str_contains($body($ctl, 'verifiedPasskey'), 'response()'));
    check('вход: ключ не длиннее 1023 байт до поиска', (bool)preg_match('~strlen\(\$credentialId\) > WebAuthn::MAX_CREDENTIAL_ID.*?Passkeys::find\(\$credentialId\)~s', $body($ctl, 'verifiedPasskey')));
    check('вход: счётчик обновляется после проверки', (bool)preg_match('~Passkeys::checkAssertion\(.*?catch \(WebAuthnException.*?Passkeys::touch\(~s', $body($ctl, 'verifiedPasskey')));

    check('LoginLog: способ после кода 2FA', LoginLog::afterTwoFactor(LoginLog::METHOD_PASSKEY) === 'passkey_two_factor' && LoginLog::afterTwoFactor('') === 'two_factor');
    check('LoginLog: ключ доступа доверенным устройством не перекрывается', LoginLog::isPasskeyMethod('passkey') && LoginLog::isPasskeyMethod('passkey_two_factor') && !LoginLog::isPasskeyMethod('password'));
    check('AuthController::recordLogin это учитывает', str_contains($src('src/Http/Controllers/Auth/AuthController.php'), '!LoginLog::isEmailMethod($method) && !LoginLog::isPasskeyMethod($method)'));
    check('письма: события и выключатели', in_array('passkey_added', SecurityNotice::EVENTS, true) && in_array('passkey_removed', SecurityNotice::EVENTS, true));
    $defaults = $src('config/defaults.php');
    check('настройки по умолчанию', str_contains($defaults, "'passkeys_enabled' => false,") && str_contains($defaults, "'passkey_limit' => 10,") && str_contains($defaults, "'passkey_two_factor' => false,") && str_contains($defaults, "'passkey_added' => true,") && str_contains($defaults, "'passkey' => \\Boshnik\\PbAuth\\Http\\Controllers\\Auth\\PasskeyController::class,"));
    check('с пользователем удаляются ключи', str_contains($src('src/Support/AccountCleanup.php'), 'Passkeys::forgetAll($userId)'));
    $independent = [
        'смена и сброс пароля' => $body($src('src/Http/Controllers/Auth/AuthController.php'), 'closeOtherSessions'),
        '«выйти на всех устройствах»' => $body($src('src/Http/Controllers/Auth/SecurityController.php'), 'logoutEverywhere'),
        'включение и выключение 2FA' => $src('src/Http/Controllers/Auth/TwoFactorController.php'),
        'забыть доверенные устройства' => $body($src('src/Http/Controllers/Auth/AuthController.php'), 'dropTrustedDevices'),
    ];
    foreach ($independent as $what => $code) {
        check("{$what} ключи не трогают", $code !== '' && !str_contains($code, 'Passkeys'));
    }
    check('плейсхолдеры на каждом запросе', str_contains($src('src/Events/OnHandleRequest.php'), 'Passkeys::publishPlaceholders($this->modx);'));
    check('раздел «Безопасность» есть и без журнала', str_contains($src('src/Http/Controllers/Auth/AuthController.php'), '|| Passkeys::enabled();'));
    $migration = $src('src/Database/migrations/10000000000008_create_pba_passkeys_table.php');
    check('миграция: уникальный индекс по хешу, колонка у user_state, down', str_contains($migration, "addIndex(['credential_hash'], ['name' => 'credential_hash', 'unique' => true])") && str_contains($migration, "addColumn('passkey_handle'") && str_contains($migration, "removeColumn('passkey_handle')") && str_contains($migration, "->drop()->save()"));

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
