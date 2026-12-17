<?php
/**
 * Проверки правок аудита pbAuth:
 * - XSS-экранирование JSON в OnManagerPageBeforeRender;
 * - исправление checkIsBlocked() (снятие временной блокировки без ложного отказа);
 * - сброс $modx->user в SingleSession::endSiteSession();
 * - защита от SSRF в Avatar::isPublicIp() и очистка каталога Avatar::removeUserDir();
 * - строковые callable в Dispatcher;
 * - PKCE S256 в AbstractDriver / Google / GitHub / Yandex;
 * - Passkeys::rename() и Passkeys::countFor();
 * - TrustedDevices::remove() и batch delete в enforceLimit();
 * - PbaSocialAccount::$flushesResponseCache = false;
 * - POST /logout, POST /verify-email/confirm, withoutMiddleware, Cache-Control: no-store,
 *   запрет деструктивных действий при Impersonation, отсутствие двойного экранирования
 *   в sendNotificationEmail() и наличие всех новых ключей в 4 локалях.
 *
 *   php tests/audit-fixes.php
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
    class modX
    {
        public const LOG_LEVEL_ERROR = 1;
        public $context;
        public $user;
        public array $logs = [];

        public function __construct(string $context = 'web', $user = null)
        {
            $this->context = (object)['key' => $context];
            $this->user = $user;
        }

        public function newObject(string $class)
        {
            return new AuditUserStub(0);
        }

        public function getOption(string $key, $options = null, $default = null)
        {
            return $default;
        }

        public function log(int $level, string $msg): void
        {
            $this->logs[] = $msg;
        }

        public function invokeEvent(string $event, array $params = []): array
        {
            return [];
        }
    }

    class AuditUserStub
    {
        public int $id;
        public array $data = [];

        public function __construct(int $id = 0)
        {
            $this->id = $id;
            $this->data['id'] = $id;
        }

        public function fromArray(array $values, string $prefix = '', bool $setPrimaryKeys = false): void
        {
            $this->data = array_merge($this->data, $values);
            if (isset($values['id'])) {
                $this->id = (int)$values['id'];
            }
        }

        public function get(string $key)
        {
            return $this->data[$key] ?? null;
        }

        public function removeSessionContext(string $context): void
        {
            unset($_SESSION['modx.user.contextTokens'][$context]);
        }
    }

    function audit_test_listener(array $params, string $event): string
    {
        return $event . ':' . ($params['v'] ?? '');
    }

    class AuditStaticListener
    {
        public static function onEvent(array $params, string $event): string
        {
            return 'static:' . $event . ':' . ($params['v'] ?? '');
        }
    }

    require __DIR__ . '/fakes/user-state-db.php';

    $root = __DIR__ . '/../core/components/pbauth/';
    require $root . 'src/Support/Token.php';
    require $root . 'src/Support/WebAuthnException.php';
    require $root . 'src/Support/WebAuthn.php';
    require $root . 'src/Support/LoginLog.php';
    require $root . 'src/Support/UserState.php';
    require $root . 'src/Support/SingleSession.php';
    require $root . 'src/Support/Avatar.php';
    require $root . 'src/Support/Passkeys.php';
    require $root . 'src/Support/TrustedDevices.php';
    require $root . 'src/Events/Dispatcher.php';
    require $root . 'src/Social/SocialUser.php';
    require $root . 'src/Social/SocialDriver.php';
    require $root . 'src/Social/AbstractDriver.php';
    require $root . 'src/Social/Drivers/GoogleDriver.php';
    require $root . 'src/Social/Drivers/GithubDriver.php';
    require $root . 'src/Social/Drivers/YandexDriver.php';
    require $root . 'src/Social/Drivers/FacebookDriver.php';

    use Boshnik\PbAuth\Events\Dispatcher;
    use Boshnik\PbAuth\Social\AbstractDriver;
    use Boshnik\PbAuth\Social\Drivers\FacebookDriver;
    use Boshnik\PbAuth\Social\Drivers\GithubDriver;
    use Boshnik\PbAuth\Social\Drivers\GoogleDriver;
    use Boshnik\PbAuth\Social\Drivers\YandexDriver;
    use Boshnik\PbAuth\Support\Avatar;
    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\Passkeys;
    use Boshnik\PbAuth\Support\SingleSession;
    use Boshnik\PbAuth\Support\TrustedDevices;
    use Boshnik\PbAuth\Support\UserState;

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

    echo '--- SingleSession::endSiteSession() сбрасывает $modx->user ---', PHP_EOL;

    $_SESSION = ['modx.user.contextTokens' => ['web' => 42, 'mgr' => 1], 'webValidated' => 1];
    $victim = new AuditUserStub(42);
    $modx = new modX('web', $victim);
    SingleSession::endSiteSession($victim, $modx);
    check('контекст web снят, mgr сохранён', !isset($_SESSION['modx.user.contextTokens']['web']) && ($_SESSION['modx.user.contextTokens']['mgr'] ?? 0) === 1);
    check('$modx->user сброшен в анонимного (id=0)', $modx->user instanceof AuditUserStub && $modx->user->id === 0);

    echo PHP_EOL, '--- Avatar: SSRF IP-проверка и removeUserDir() ---', PHP_EOL;

    check('публичный IPv4 проходит', Avatar::isPublicIp('8.8.8.8') && Avatar::isPublicIp('1.1.1.1'));
    check('loopback и частные IPv4 отклоняются', !Avatar::isPublicIp('127.0.0.1') && !Avatar::isPublicIp('10.0.0.1') && !Avatar::isPublicIp('192.168.1.1') && !Avatar::isPublicIp('169.254.169.254'));
    check('loopback и частные IPv6 отклоняются', !Avatar::isPublicIp('::1') && !Avatar::isPublicIp('fc00::1'));

    $tmpBase = sys_get_temp_dir() . '/pbauth-audit-' . getmypid();
    @mkdir($tmpBase . '/assets/images/avatars/77', 0700, true);
    file_put_contents($tmpBase . '/assets/images/avatars/77/a.jpg', 'x');
    check('removeUserDir удаляет каталог пользователя', Avatar::removeUserDir('assets/images/avatars/:user_id', 77, $tmpBase) && !is_dir($tmpBase . '/assets/images/avatars/77'));
    check('removeUserDir не трогает шаблон без :user_id', !Avatar::removeUserDir('assets/images/avatars', 77, $tmpBase));
    @rmdir($tmpBase . '/assets/images/avatars');
    @rmdir($tmpBase . '/assets/images');
    @rmdir($tmpBase . '/assets');
    @rmdir($tmpBase);

    echo PHP_EOL, '--- Dispatcher: строковые callable и новые события ---', PHP_EOL;

    $GLOBALS['modx'] = $modx;
    Dispatcher::listen('pbAuthTest', 'audit_test_listener');
    Dispatcher::listen('pbAuthTest', 'AuditStaticListener::onEvent');
    $res = Dispatcher::fire('pbAuthTest', ['v' => 'ok']);
    check('Dispatcher вызывает строковые callable (функции и Class::method)', $res === ['pbAuthTest:ok', 'static:pbAuthTest:ok'], json_encode($res));
    foreach (['LOGOUT_EVERYWHERE', 'TRUSTED_DEVICE_ADDED', 'TRUSTED_DEVICES_FORGOTTEN', 'PASSKEY_ADDED', 'PASSKEY_REMOVED'] as $const) {
        check("Dispatcher::{$const} объявлена", defined(Dispatcher::class . '::' . $const));
    }

    echo PHP_EOL, '--- OAuth PKCE S256 ---', PHP_EOL;

    $verifier = AbstractDriver::generateCodeVerifier();
    $challenge = AbstractDriver::codeChallenge($verifier);
    check('PKCE verifier >= 43 символа base64url', strlen($verifier) >= 43 && preg_match('/^[A-Za-z0-9\-_]+$/', $verifier) === 1);
    check('PKCE S256 challenge корректен', $challenge === rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='));

    $google = new GoogleDriver(['client_id' => 'cid', 'client_secret' => 'csec']);
    $google->setPkceVerifier($verifier);
    $gUrl = $google->redirectUrl('https://site.test/auth/google/callback', 'st123');
    check('GoogleDriver поддерживает PKCE и добавляет code_challenge', $google->supportsPkce() && str_contains($gUrl, 'code_challenge=' . $challenge) && str_contains($gUrl, 'code_challenge_method=S256'));
    check('GithubDriver и YandexDriver поддерживают PKCE', (new GithubDriver())->supportsPkce() && (new YandexDriver())->supportsPkce());
    check('FacebookDriver не ломается без PKCE', !(new FacebookDriver())->supportsPkce());

    echo PHP_EOL, '--- Passkeys: countFor() и rename() ---', PHP_EOL;

    FakeDb::reset();
    Config::$values = ['passkeys_enabled' => true, 'passkey_limit' => 5];
    $pkId = Passkeys::add(10, ['credential_id' => random_bytes(16), 'public_key' => 'PEM', 'alg' => -7, 'sign_count' => 0], 'Old', [], 'example.com', 1000);
    check('Passkeys::countFor() считает ключи', Passkeys::countFor(10) === 1 && Passkeys::countFor(11) === 0);
    check('Passkeys::rename() переименовывает свой ключ', Passkeys::rename(10, (int)$pkId, 'MacBook Pro') && Passkeys::listFor(10)[0]['name'] === 'MacBook Pro');
    check('Passkeys::rename() не трогает чужой ключ', !Passkeys::rename(11, (int)$pkId, 'Hacked') && Passkeys::listFor(10)[0]['name'] === 'MacBook Pro');

    echo PHP_EOL, '--- TrustedDevices: remove() и batch enforceLimit() ---', PHP_EOL;

    FakeDb::reset();
    Config::$values = ['two_factor_enabled' => true, 'two_factor_trust_days' => 30, 'two_factor_trust_limit' => 2];
    $t1 = TrustedDevices::issue(5, 'UA1', '1.1.1.1', 1000, 5000);
    $t2 = TrustedDevices::issue(5, 'UA2', '1.1.1.1', 1001, 5001);
    $t3 = TrustedDevices::issue(5, 'UA3', '1.1.1.1', 1002, 5002);
    $list5 = TrustedDevices::listFor(5, 1005);
    check('enforceLimit оставил 2 новейших устройства', count($list5) === 2 && TrustedDevices::find($t1) === null);
    $devId = (int)$list5[0]['id'];
    check('TrustedDevices::remove() не удаляет чужое устройство', TrustedDevices::remove(6, $devId) === null);
    $removed = TrustedDevices::remove(5, $devId);
    check('TrustedDevices::remove() удаляет своё устройство', $removed !== null && count(TrustedDevices::listFor(5, 1005)) === 1);

    echo PHP_EOL, '--- UserState: устойчивость без таблицы и upsert ---', PHP_EOL;

    FakeDb::reset();
    UserState::flush();
    UserState::revokeSessions(7, 2000);
    check('UserState::update() пишет через upsert (1 запрос)', FakeDb::$queries['insert'] + FakeDb::$queries['update'] === 1 && UserState::sessionsValidAfter(7) === 2000);
    FakeDb::$missing = [UserState::TABLE];
    UserState::flush();
    check('UserState::row() без таблицы не падает и отмечает unavailable', UserState::row(7) === null && !UserState::available());
    UserState::flush();
    FakeDb::$missing = [];

    echo PHP_EOL, '--- Исходники: безопасность, маршруты и локали ---', PHP_EOL;

    $read = static fn(string $rel): string => (string)file_get_contents($root . $rel);

    $mgr = $read('src/Events/OnManagerPageBeforeRender.php');
    check('OnManagerPageBeforeRender: JSON_HEX_TAG без UNESCAPED_SLASHES', str_contains($mgr, 'JSON_HEX_TAG') && !str_contains($mgr, 'JSON_UNESCAPED_SLASHES'));

    $login = $read('src/Http/Controllers/Auth/LoginController.php');
    check('LoginController::checkIsBlocked(): есть else перед login_blocked_admin', (bool)preg_match('~elseif \(\$profile->get\(\'blockeduntil\'\) != 0\) \{.*?\}\s*else\s*\{\s*return \$this->modx->lexicon\(\'login_blocked_admin\'\);~s', $login));
    check('LoginController: dummy password_verify для неизвестного пользователя', str_contains($login, 'password_verify((string)$request->password, static::DUMMY_HASH)'));

    $auth = $read('src/Http/Controllers/Auth/AuthController.php');
    check('AuthController::page(): Cache-Control: no-store и ResponseCache::bypass()', str_contains($auth, "Cache-Control' => 'no-store, private'") && str_contains($auth, 'ResponseCache::bypass()'));
    check('AuthController::sendNotificationEmail(): без двойного htmlspecialchars', !str_contains($auth, 'htmlspecialchars($data[\'username\']'));
    check('AuthController::authenticate(): session_regenerate_id и resetFailedLogins', str_contains($auth, 'regenerateSession()') && str_contains($auth, 'resetFailedLogins($user)'));

    $model = $read('src/Models/PbaSocialAccount.php');
    check('PbaSocialAccount: $flushesResponseCache = false', str_contains($model, 'protected bool $flushesResponseCache = false;'));

    $routesAuth = $read('routes/auth.php');
    $routesSocial = $read('routes/social.php');
    check('POST /logout (GET /logout удалён)', str_contains($routesAuth, "Route::post('/logout'") && !str_contains($routesAuth, "Route::get('/logout'"));
    check('POST /verify-email/confirm добавлен', str_contains($routesAuth, "Route::post('/verify-email/confirm'") && str_contains($routesAuth, "->name('verifyEmailConfirm')"));
    check('POST /auth/{provider}/callback снимает csrf и g-recaptcha-v3', (bool)preg_match("~Route::post\('/auth/\{provider\}/callback'.*?withoutMiddleware\(\['csrf', 'g-recaptcha-v3'\]\)~s", $routesSocial));

    $ru = require $root . 'lang/ru/auth.php';
    foreach (['en', 'uk', 'de'] as $loc) {
        $other = require $root . "lang/{$loc}/auth.php";
        $diff = array_merge(array_diff_key($ru, $other), array_diff_key($other, $ru));
        check("Локаль {$loc}: 100% совпадение ключей с ru", $diff === [], implode(', ', array_keys($diff)));
    }

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
