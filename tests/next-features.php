<?php
/**
 * Проверки пакета улучшений:
 * - ElementSources и рендер Fenom через переходники App/elements/auth/;
 * - вкладка безопасности пользователя в менеджере MODX (routes/mgr, контроллер, лексиконы, JS);
 * - Passkeys Conditional UI (form.login, modals/form.login, passkeys.js);
 * - опциональное самостоятельное удаление аккаунта (account_deletion_enabled);
 * - VK ID (OAuth 2.1 + PKCE) и фасад Support\Auth.
 *
 *   php tests/next-features.php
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

/* ---------------------------------------------------------------------- */
/* 1. ElementSources + живой рендер Fenom через переходник                 */
/* ---------------------------------------------------------------------- */
echo '--- 1. ElementSources и переходники Fenom ---', PHP_EOL;

$vendor = __DIR__ . '/vendor/autoload.php';
require $vendor;
if (!class_exists('Fenom', false)) {
    class_alias(pbFenom::class, 'Fenom');
}

class ProxyTestProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$tmpRoot = sys_get_temp_dir() . '/pbauth-proxy-' . getmypid();
$tmpCache = $tmpRoot . '/cache/';
$tmpApp = $tmpRoot . '/App/elements/';
mkdir($tmpCache, 0700, true);
mkdir($tmpApp . 'auth/chunks', 0700, true);
file_put_contents($tmpApp . 'auth/chunks/form.verifyEmail.tpl', "{include 'pbauth:chunks/form.verifyEmail'}\n");

$fenom = Fenom::factory(new ProxyTestProvider($tmpApp), $tmpCache, [
    'auto_reload' => true,
    'force_compile' => true,
    'disable_cache' => false,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new ProxyTestProvider($tmpApp));
$fenom->addProvider('pbauth', new ProxyTestProvider($root . '/core/components/pbauth/elements/auth/'));
foreach (['route', 'lang', 'config'] as $m) {
    $fenom->addModifier($m, static fn($v = '') => (string)$v);
}
foreach (['lang', 'route', 'csrf', 'csrf_token'] as $f) {
    $fenom->addFunction($f, static fn() => 'stub');
}

$renderedProxy = $fenom->fetch('file:auth/chunks/form.verifyEmail', [
    'token' => 'abc123',
    'error_message' => '',
    'success_message' => '',
]);
check(
    'переходник {include \'pbauth:chunks/form.verifyEmail\'} рендерится',
    str_contains($renderedProxy, 'name="token"') && str_contains($renderedProxy, 'abc123')
);

// Очистка временного каталога
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($tmpRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $item) {
    $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
}
rmdir($tmpRoot);

/* ---------------------------------------------------------------------- */
/* 2. Вкладка безопасности в менеджере MODX                                */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 2. Вкладка безопасности в менеджере ---', PHP_EOL;

$bootstrap = (string)file_get_contents($root . '/core/components/pbauth/bootstrap.php');
$mgrRoutes = (string)file_get_contents($root . '/core/components/pbauth/routes/mgr/security.php');
$mgrCtrl = (string)file_get_contents($root . '/core/components/pbauth/src/Http/Controllers/Mgr/SecurityController.php');
$mgrJs = (string)file_get_contents($root . '/assets/components/pbauth/js/mgr/user.js');
$mgrEvent = (string)file_get_contents($root . '/core/components/pbauth/src/Events/OnManagerPageBeforeRender.php');

check('bootstrap.php подключает routes/mgr в контексте mgr', str_contains($bootstrap, "addRoutesPath(\$pbAuthPath . 'routes/mgr', 'mgr')"));
check('routes/mgr/security.php объявляет summary и все 5 действий',
    str_contains($mgrRoutes, '/mgr/pba/user/{id}/security')
    && str_contains($mgrRoutes, '/mgr/pba/user/{id}/two-factor/reset')
    && str_contains($mgrRoutes, '/mgr/pba/user/{id}/logout-everywhere')
    && str_contains($mgrRoutes, '/mgr/pba/user/{id}/trusted-devices/forget')
    && str_contains($mgrRoutes, '/mgr/pba/user/{id}/passkeys/delete')
    && str_contains($mgrRoutes, '/mgr/pba/user/{id}/social/unlink')
);
check('Mgr\SecurityController проверяет sudo и AccountAccess', str_contains($mgrCtrl, "get('sudo')") && str_contains($mgrCtrl, 'AccountAccess::check($manager)'));
check('Mgr\SecurityController вызывает LogoutEverywhere::revokeAll', str_contains($mgrCtrl, 'LogoutEverywhere::revokeAll($id)'));
check('OnManagerPageBeforeRender пробрасывает securityPanel для sudo', str_contains($mgrEvent, "'securityPanel' => \$securityPanel"));
check('user.js экранирует вывод через htmlEncode и шлёт HTTP_MODAUTH', str_contains($mgrJs, 'Ext.util.Format.htmlEncode') && str_contains($mgrJs, 'HTTP_MODAUTH') && str_contains($mgrJs, "ctx: 'mgr'"));

// Паритет менеджерского лексикона default.inc.php во всех 4 локалях
$mgrLexKeys = [];
foreach (['ru', 'en', 'uk', 'de'] as $loc) {
    $_lang = [];
    include $root . "/core/components/pbauth/lexicon/{$loc}/default.inc.php";
    $mgrLexKeys[$loc] = array_keys($_lang);
    sort($mgrLexKeys[$loc]);
}
check('лексикон default.inc.php синхронизирован по всем 4 локалям',
    $mgrLexKeys['ru'] === $mgrLexKeys['en']
    && $mgrLexKeys['ru'] === $mgrLexKeys['uk']
    && $mgrLexKeys['ru'] === $mgrLexKeys['de']
    && count($mgrLexKeys['ru']) >= 35
);

/* ---------------------------------------------------------------------- */
/* 3. Passkeys Conditional UI                                              */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 3. Passkeys Conditional UI ---', PHP_EOL;

$formLogin = (string)file_get_contents($root . '/core/components/pbauth/elements/auth/chunks/form.login.tpl');
$modalLogin = (string)file_get_contents($root . '/core/components/pbauth/elements/auth/chunks/modals/form.login.tpl');
$passkeysJs = (string)file_get_contents($root . '/assets/components/pbauth/js/passkeys.js');

check('form.login.tpl: autocomplete="username webauthn" и data-passkey-conditional',
    str_contains($formLogin, 'autocomplete="username webauthn"') && str_contains($formLogin, 'data-passkey-conditional')
);
check('modals/form.login.tpl: webauthn без автозапуска на каждой странице',
    str_contains($modalLogin, 'autocomplete="username webauthn"') && !str_contains($modalLogin, 'data-passkey-conditional')
);
check('passkeys.js: isConditionalMediationAvailable + mediation: conditional + AbortController',
    str_contains($passkeysJs, 'isConditionalMediationAvailable')
    && str_contains($passkeysJs, "mediation: 'conditional'")
    && str_contains($passkeysJs, 'AbortController')
    && str_contains($passkeysJs, 'abortConditional()')
);

/* ---------------------------------------------------------------------- */
/* 4. Самостоятельное удаление аккаунта                                    */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 4. Самостоятельное удаление аккаунта ---', PHP_EOL;

require_once $root . '/core/components/pbauth/src/Events/Dispatcher.php';
$defaults = require $root . '/core/components/pbauth/config/defaults.php';
$secCtrl = (string)file_get_contents($root . '/core/components/pbauth/src/Http/Controllers/Auth/SecurityController.php');
$secTpl = (string)file_get_contents($root . '/core/components/pbauth/elements/auth/chunks/form.security.tpl');
$authRoutes = (string)file_get_contents($root . '/core/components/pbauth/routes/auth.php');

check('account_deletion_enabled по умолчанию выключено', ($defaults['account_deletion_enabled'] ?? true) === false);
check('маршрут POST /profile/security/delete-account зарегистрирован', str_contains($authRoutes, "Route::post('/profile/security/delete-account'"));
check('события BEFORE/AFTER_ACCOUNT_DELETE объявлены',
    defined('Boshnik\\PbAuth\\Events\\Dispatcher::BEFORE_ACCOUNT_DELETE')
    && defined('Boshnik\\PbAuth\\Events\\Dispatcher::AFTER_ACCOUNT_DELETE')
);
check('SecurityController::deleteAccount проверяет настройку, имперсонацию и sudo',
    str_contains($secCtrl, "Config::get('account_deletion_enabled', false)")
    && str_contains($secCtrl, "if (\$user->get('sudo'))")
    && str_contains($secCtrl, 'BEFORE_ACCOUNT_DELETE')
    && str_contains($secCtrl, 'AccountCleanup::forget($userId)')
);
check('form.security.tpl содержит форму удаления за {if $account_deletion_enabled?}',
    str_contains($secTpl, '{if $account_deletion_enabled?}') && str_contains($secTpl, "{route 'deleteAccount'}")
);

// Паритет auth.php во всех 4 локалях
$langKeys = [];
foreach (['ru', 'en', 'uk', 'de'] as $loc) {
    $arr = require $root . "/core/components/pbauth/lang/{$loc}/auth.php";
    $langKeys[$loc] = array_keys($arr);
    sort($langKeys[$loc]);
}
check('lang/*/auth.php синхронизирован по всем 4 локалям',
    $langKeys['ru'] === $langKeys['en']
    && $langKeys['ru'] === $langKeys['uk']
    && $langKeys['ru'] === $langKeys['de']
    && in_array('account_delete_done', $langKeys['ru'], true)
    && in_array('social_vkid', $langKeys['ru'], true)
);

/* ---------------------------------------------------------------------- */
/* 5. VK ID драйвер (OAuth 2.1 + PKCE)                                     */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 5. VK ID драйвер ---', PHP_EOL;

require_once $root . '/core/components/pbauth/src/Social/SocialUser.php';
require_once $root . '/core/components/pbauth/src/Social/SocialDriver.php';
require_once $root . '/core/components/pbauth/src/Social/AbstractDriver.php';
require_once $root . '/core/components/pbauth/src/Social/Drivers/VkIdDriver.php';

use Boshnik\PbAuth\Social\AbstractDriver;
use Boshnik\PbAuth\Social\Drivers\VkIdDriver;

class FakeVkIdDriver extends VkIdDriver
{
    public array $calls = [];

    protected function post(string $url, array $data, array $headers = []): array
    {
        $this->calls[] = ['url' => $url, 'data' => $data];
        if (str_contains($url, '/oauth2/auth')) {
            return ['access_token' => 'vk-tok', 'user_id' => 777];
        }

        return [
            'user' => [
                'user_id' => '777',
                'first_name' => 'Ivan',
                'last_name' => 'Petrov',
                'email' => 'ivan@vk.com',
                'avatar' => 'https://cdn.vk.com/a.jpg',
            ],
        ];
    }
}

$vkEmpty = new FakeVkIdDriver([]);
check('VkIdDriver без client_id не настроен', !$vkEmpty->isConfigured());

$vk = new FakeVkIdDriver(['client_id' => '5123456']);
check('VkIdDriver настраивается одним client_id и поддерживает PKCE', $vk->isConfigured() && $vk->supportsPkce() && VkIdDriver::key() === 'vkid');

$verifier = AbstractDriver::generateCodeVerifier();
$vk->setPkceVerifier($verifier);
$vkUrl = $vk->redirectUrl('https://site.test/auth/vkid/callback', 'st1');
check('VkIdDriver::redirectUrl ведёт на id.vk.com с PKCE S256',
    str_starts_with($vkUrl, 'https://id.vk.com/authorize?')
    && str_contains($vkUrl, 'code_challenge_method=S256')
    && str_contains($vkUrl, 'code_challenge=' . urlencode(AbstractDriver::codeChallenge($verifier)))
);
check('VkIdDriver::user без device_id возвращает null', $vk->user(['code' => 'c1', 'state' => 'st1'], 'https://site.test/cb') === null);

$vkUser = $vk->user(['code' => 'c1', 'device_id' => 'dev1', 'state' => 'st1'], 'https://site.test/cb');
check('VkIdDriver::user возвращает SocialUser с неподтверждённым email по умолчанию',
    $vkUser !== null
    && $vkUser->id === '777'
    && $vkUser->email === 'ivan@vk.com'
    && $vkUser->emailVerified === false
    && $vkUser->nickname === 'Ivan Petrov'
);
check('VkIdDriver отправляет code_verifier и device_id в /oauth2/auth',
    ($vk->calls[0]['data']['code_verifier'] ?? '') === $verifier
    && ($vk->calls[0]['data']['device_id'] ?? '') === 'dev1'
);

$vkTrusted = new FakeVkIdDriver(['client_id' => '5123456', 'trust_email' => true]);
$vkTrusted->setPkceVerifier($verifier);
$vkTrustedUser = $vkTrusted->user(['code' => 'c1', 'device_id' => 'dev1', 'state' => 'st1'], 'https://site.test/cb');
check('VkIdDriver с trust_email=true помечает emailVerified=true', $vkTrustedUser !== null && $vkTrustedUser->emailVerified === true);

/* ---------------------------------------------------------------------- */
/* 6. Публичный фасад Support\Auth                                         */
/* ---------------------------------------------------------------------- */
echo PHP_EOL, '--- 6. Публичный фасад Support\Auth ---', PHP_EOL;

if (!defined('MODX_CORE_PATH')) {
    define('MODX_CORE_PATH', $root . '/core/');
}
require_once $root . '/core/components/pbauth/src/Support/Config.php';
require_once $root . '/core/components/pbauth/src/Support/Auth.php';

use Boshnik\PbAuth\Support\Auth;

check('Auth::loginUrl без редиректа', Auth::loginUrl() === '/login');
check('Auth::loginUrl с безопасным относительным путём', Auth::loginUrl('/cabinet') === '/login?redirect=%2Fcabinet');
check('Auth::loginUrl отбрасывает внешний и protocol-relative URL',
    Auth::loginUrl('https://evil.test') === '/login'
    && Auth::loginUrl('//evil.test') === '/login'
);
check('Auth::check() без modx возвращает false', Auth::check() === false && Auth::id() === 0 && Auth::user() === null);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
