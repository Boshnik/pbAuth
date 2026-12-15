<?php
/**
 * Пакет «Ключи доступа» на сайте Comstil: ключи в девяти локалях сайта,
 * сайтовые шаблоны и подключение.
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` — ключа нет там,
 * и на странице голый ключ. Шаблоны собираются настоящим движком на каждой
 * локали, и главное для выкладки — со СТАРЫМ компонентом: сайт едет на
 * боевой сам, пушем, и может обогнать pbAuth. Без переменных страницы
 * (`passkeys_available`, `passkeys_enabled`) и без плейсхолдеров
 * (`pbauth.passkey_login*`, `site.passkeys_url`) ни кнопки, ни раздела, ни
 * ссылки нет, и маршруты, которых там нет, не спрашиваются. Окно входа в
 * шапке рисует любая страница, а HTML анониму отдаётся из кэша — поэтому в
 * его блоке ключей нет ни `{route}`, ни новых функций: только плейсхолдеры.
 * Сайтовые шаблоны в CRLF, и правка их в этом виде и оставляет.
 *
 * Сайт лежит в отдельном репозитории: ищется на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет — выход с кодом 2.
 *
 *   php tests/passkeys-site.php
 */

$app = rtrim((string)(getenv('PBAUTH_SITE_APP') ?: __DIR__ . '/../../../App'), '/') . '/';
if (!is_dir($app . 'lang') || !is_dir($app . 'elements')) {
    echo "Пропущено: нет сайтового App/ ({$app}) - задайте PBAUTH_SITE_APP.", PHP_EOL;

    exit(2);
}

$vendor = __DIR__ . '/vendor/autoload.php';
if (!is_readable($vendor)) {
    fwrite(STDERR, "Нет зависимостей тестов: запустите composer install в tests/.\n");

    exit(1);
}

require $vendor;
require __DIR__ . '/support/passkeys-keys.php';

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

$root = __DIR__ . '/../core/components/pbauth/';
$site = dirname($app) . '/';
$locales = ['de', 'en', 'es', 'pl', 'ro', 'ru', 'tr', 'uk', 'zh'];
$keys = passkeys_keys($root);

$chunks = [
    'auth/chunks/form.login',
    'auth/chunks/modals/form.login',
    'auth/chunks/form.security',
    'chunks/profile/form.changePassword',
];

// Ключи сайтовых шаблонов тоже: сайт мог позвать ключ, которого нет в
// компоненте (ссылка из кабинета — только сайтовая).
foreach ($chunks as $chunk) {
    preg_match_all('~(?<![\w.])auth\.(passkeys?_[a-z_]+)\b~', (string)file_get_contents($app . "elements/{$chunk}.tpl"), $m);
    $keys = array_values(array_unique(array_merge($keys, $m[1])));
}

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

check('ключей набралось', count($keys) >= 44, (string)count($keys));
check('сайтовые ключи ссылки из кабинета в наборе', in_array('passkeys_cabinet_hint', $keys, true) && in_array('passkeys_cabinet_link', $keys, true));

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $app . "lang/{$locale}/auth.php";
}

foreach ($locales as $locale) {
    $set = $strings[$locale];
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key]) && passkeys_placeholders($set[$key]) !== passkeys_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

foreach (['ru', 'uk', 'es', 'pl', 'ro', 'tr', 'zh'] as $locale) {
    $latin = array_values(array_filter($keys, static fn($key) => isset($strings[$locale][$key]) && stripos($strings[$locale][$key], 'passkey') !== false));
    check("{$locale}: без слова passkey", $latin === [], implode(', ', $latin));
}

echo PHP_EOL, '--- Сайтовые шаблоны ---', PHP_EOL;

/** То же, что `Lang::get()` PageBlocks: группа, вложенный ключ, `:имя`. */
function site_lang(string $key, array $replace = []): string
{
    global $app, $locale;
    static $loaded = [];

    [$group, $path] = array_pad(explode('.', $key, 2), 2, '');
    $file = $app . "lang/{$locale}/{$group}.php";
    $loaded[$locale][$group] ??= is_readable($file) ? include $file : [];

    $text = $loaded[$locale][$group];
    foreach (explode('.', $path) as $segment) {
        if (!is_array($text) || !array_key_exists($segment, $text)) {
            return $key;
        }
        $text = $text[$segment];
    }
    if (!is_string($text)) {
        return $key;
    }

    uksort($replace, static fn ($a, $b): int => strlen((string) $b) <=> strlen((string) $a));
    foreach ($replace as $name => $value) {
        $text = str_replace(":{$name}", (string) $value, $text);
    }

    return $text;
}

/** Сайтовая `email_login()`: окно её зовёт, ключам она не нужна. */
function email_login(): array
{
    return ['enabled' => false, 'url' => ''];
}

function socialProviders(): array
{
    return [];
}

/** `$modx` окна и кабинетного чанка: ресурс и плейсхолдеры. */
class PasskeysSiteModx
{
    public $resource;
    public array $config = ['cultureKey' => 'en'];
    public array $placeholders = [];

    public function __construct()
    {
        $this->resource = (object) ['uri' => 'cargo/15'];
    }

    public function getPlaceholder(string $key)
    {
        return $this->placeholders[$key] ?? null;
    }
}

class PasskeysSiteProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-passkeys-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$routes = [];
$fenom = pbFenom::factory(new PasskeysSiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new PasskeysSiteProvider($app . 'elements/'));
$fenom->addAllowedFunctions(['email_login', 'socialProviders']);
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addModifier('asset', static fn ($path) => '/' . $path);
$fenom->addFunction('route', static function (array $params) use (&$routes) {
    $routes[] = $params[0] ?? '';

    return '/' . ($params[0] ?? '');
});
$fenom->addFunction('csrf_token', static fn () => 'token');
$fenom->addFunction('turnstile', static fn () => '');
$fenom->addFunction('form_guard', static fn () => '<input type="hidden" name="honeypot" value="">');

$payload = '" autofocus onfocus=alert(1) x="';
$raw = 'alert(1) x="';
$bare = '~(?<![\w.])auth\.[a-z_]+~';
$passkeyRoutes = static fn (array $list): array => array_values(array_filter($list, static fn($name) => stripos((string)$name, 'passkey') !== false || $name === 'pageSecurity'));
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => '', 'social_providers' => []];
$security = ['log_enabled' => false, 'entries' => [], 'trust_enabled' => false, 'trusted_devices' => [], 'trusted_count' => 0, 'logout_everywhere' => true] + $base;
$section = [
    'passkeys_enabled' => true,
    'passkeys' => [
        ['id' => 3, 'name' => $payload, 'added' => '01.12.2026 10:00', 'used' => '', 'synced' => true],
        ['id' => 4, 'name' => 'Ноутбук', 'added' => '02.12.2026 11:00', 'used' => '03.12.2026 12:00', 'synced' => false],
    ],
    'passkeys_can_add' => true,
    'passkeys_limit' => 10,
    'passkeys_password' => true,
    'passkeys_code' => false,
    'passkeys_fresh_minutes' => 10,
] + $security;
$placeholders = [
    'pbauth.passkey_login' => '1',
    'pbauth.passkey_login_options' => 'https://example.com/login/passkey/options',
    'pbauth.passkey_login_submit' => 'https://example.com/login/passkey?' . $payload,
    'pbauth.passkey_login_script' => '/assets/components/pbauth/js/passkeys.js',
];
$script = '<script src="/themes/js/passkeys.js" defer></script>';

foreach ($locales as $locale) {
    try {
        $button = site_lang('auth.passkey_login_button');
        $title = site_lang('auth.passkeys_title');

        $routes = [];
        $old = $fenom->fetch('auth/chunks/form.login', $base);
        check("{$locale}: вход, старый компонент - кнопки нет, маршрут не спрошен", !str_contains($old, 'data-passkey-login') && !str_contains($old, 'passkeys.js') && $passkeyRoutes($routes) === [] && !preg_match($bare, $old));
        $on = $fenom->fetch('auth/chunks/form.login', ['passkeys_available' => true] + $base);
        check("{$locale}: вход - кнопка спрятана до скрипта, адреса, скрипт сайта", str_contains($on, 'data-passkey-login hidden') && str_contains($on, 'data-options="/passkeyLoginOptions" data-submit="/passkeyLogin"') && str_contains($on, $button) && str_contains($on, $script) && !preg_match($bare, $on));

        $modx = new PasskeysSiteModx();
        $routes = [];
        $modalOld = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно, старый компонент - кнопки нет", !str_contains($modalOld, 'data-passkey-login') && !str_contains($modalOld, 'passkeys.js') && $passkeyRoutes($routes) === [] && !preg_match($bare, $modalOld));
        $modx->placeholders = $placeholders;
        $routes = [];
        $modalOn = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно - кнопка с адресами из плейсхолдеров", str_contains($modalOn, 'data-passkey-login hidden') && str_contains($modalOn, 'data-options="https://example.com/login/passkey/options"') && str_contains($modalOn, $button) && str_contains($modalOn, $script) && $passkeyRoutes($routes) === [] && !preg_match($bare, $modalOn));
        check("{$locale}: окно - адрес экранирован", !str_contains($modalOn, $raw) && str_contains($modalOn, '&quot; autofocus'));
        check("{$locale}: окно - поле возврата у той же формы", (bool)preg_match('~name="redirect" value="cargo/15">.*data-passkey-login~s', $modalOn));

        $routes = [];
        $secOld = $fenom->fetch('auth/chunks/form.security', $security);
        check("{$locale}: «Безопасность», старый компонент - раздела нет", !str_contains($secOld, $title) && !str_contains($secOld, 'passkeys.js') && $passkeyRoutes($routes) === [] && !preg_match($bare, $secOld));
        $sec = $fenom->fetch('auth/chunks/form.security', $section);
        check("{$locale}: «Безопасность» - список, удаление, добавление", str_contains($sec, $title) && str_contains($sec, 'Ноутбук') && substr_count($sec, 'data-passkey-delete') === 2 && str_contains($sec, 'data-passkey-register data-options="/passkeyRegisterOptions" hidden') && str_contains($sec, $script) && !preg_match($bare, $sec));
        check("{$locale}: «Безопасность» - имя ключа экранировано", !str_contains($sec, $raw) && substr_count($sec, '&quot; autofocus') === 2);
        check("{$locale}: «Безопасность» - пароль для подтверждения", str_contains($sec, 'id="passkey_password"') && !str_contains($sec, 'id="passkey_code"'));
        $fresh = $fenom->fetch('auth/chunks/form.security', ['passkeys_password' => false] + $section);
        check("{$locale}: «Безопасность» - без пароля и 2FA - свежий вход", !str_contains($fresh, 'id="passkey_password"') && str_contains($fresh, site_lang('auth.passkeys_fresh_hint', ['minutes' => 10])));
        $full = $fenom->fetch('auth/chunks/form.security', ['passkeys_can_add' => false] + $section);
        check("{$locale}: «Безопасность» - предел", !str_contains($full, 'data-passkey-register') && str_contains($full, site_lang('auth.passkeys_limit', ['limit' => 10])));

        $cabinet = new PasskeysSiteModx();
        $routes = [];
        $cabOld = $fenom->fetch('chunks/profile/form.changePassword', ['modx' => $cabinet] + $base);
        check("{$locale}: кабинет, старый компонент - ссылки нет", !str_contains($cabOld, site_lang('auth.passkeys_cabinet_link')) && $passkeyRoutes($routes) === [] && !preg_match($bare, $cabOld));
        $cabinet->placeholders = ['site.passkeys_url' => '/profile/security?' . $payload];
        $cabOn = $fenom->fetch('chunks/profile/form.changePassword', ['modx' => $cabinet] + $base);
        check("{$locale}: кабинет - ссылка на «Безопасность», экранирована", str_contains($cabOn, site_lang('auth.passkeys_cabinet_link')) && str_contains($cabOn, 'href="/profile/security?&quot; autofocus') && !str_contains($cabOn, $raw) && !preg_match($bare, $cabOn));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Каждая печать экранирована, окно без функций ---', PHP_EOL;

foreach ($chunks as $chunk) {
    $source = (string)file_get_contents($app . "elements/{$chunk}.tpl");
    $body = preg_replace('~\{\*.*?\*\}~us', '', $source);
    preg_match_all('~\{(\$[^{}]*)\}~u', (string)$body, $m);
    $unescaped = array_values(array_filter($m[1], static fn($tag) => stripos($tag, 'passkey') !== false && !preg_match('~\|\s*e(scape)?\b~u', $tag)));
    check("{$chunk}.tpl: печать ключей", $unescaped === [], implode(' | ', $unescaped));
    check("{$chunk}.tpl: CRLF как был", str_contains($source, "\r\n") === str_contains((string)shell_exec('git -C ' . escapeshellarg($site) . ' show HEAD:' . escapeshellarg("App/elements/{$chunk}.tpl") . ' 2>/dev/null'), "\r\n") && preg_match("~(?<!\r)\n~", $source) === (str_contains($source, "\r\n") ? 0 : 1));
}

$modal = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($app . 'elements/auth/chunks/modals/form.login.tpl'));
preg_match('~\{if \$modx->getPlaceholder\(\'pbauth\.passkey_login\'\)\}(.*?)\{/if\}~s', (string)$modal, $block);
check('окно: блок ключей по плейсхолдеру', isset($block[1]));
check('окно: в блоке ключей ни {route}, ни новых функций', isset($block[1]) && !str_contains($block[1], '{route') && !preg_match('~\{(?!lang\b|asset\b|/)[a-z_]+\s*\(~', $block[1]) && !preg_match('~\{(?!lang\b|/)[a-z_]+\s+\'~', $block[1]));

$cabinetChunk = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($app . 'elements/chunks/profile/form.changePassword.tpl'));
check('кабинетный чанк: ссылка ключей без {route}', !preg_match('~passkeys_url.*\{route~s', (string)$cabinetChunk));

$wrapper = (string)file_get_contents($app . 'elements/auth/templates/profile.tpl');
check('обёртка профиля: «Безопасность» только с переменной pbAuth', (bool)preg_match('~\{if \$security_available\?\}\s*<li[^>]*>\s*<a href="\{route \'pageSecurity\'\}"~', str_replace("\r", '', $wrapper)));

echo PHP_EOL, '--- Подключение ---', PHP_EOL;

$config = (string)file_get_contents($app . 'config/pbauth.php');
check('на сайте возможность включена', str_contains($config, "'passkeys_enabled' => true,"));
check('наследник подключён строкой ::class', str_contains($config, "'passkey' => \\PageBlocks\\App\\Http\\Controllers\\Auth\\PasskeyController::class,"));

$controller = (string)file_get_contents($app . 'Http/Controllers/Auth/PasskeyController.php');
check('наследник: та же посадка, что после пароля', str_contains($controller, 'extends \\Boshnik\\PbAuth\\Http\\Controllers\\Auth\\PasskeyController') && str_contains($controller, 'use LandsInCabinet;') && str_contains($controller, 'function passkeyRedirect($user, string $back): string') && str_contains($controller, 'businessRoleStop(') && str_contains($controller, 'freightStop(') && str_contains($controller, 'parent::passkeyRedirect('));

$profile = (string)file_get_contents($app . 'Http/Controllers/Auth/ProfileController.php');
check('кабинет: адрес ставится, только если класс есть', (bool)preg_match('~class_exists\(\\\\Boshnik\\\\PbAuth\\\\Support\\\\Passkeys::class\)\s*&& method_exists\(\\\\Boshnik\\\\PbAuth\\\\Support\\\\Passkeys::class, \'enabled\'\)\s*&& \\\\Boshnik\\\\PbAuth\\\\Support\\\\Passkeys::enabled\(\);\s*\$this->modx->setPlaceholder\(self::PASSKEYS_URL, \$passkeys \? route\(\'pageSecurity\'\) : \'\'\);~', $profile) && str_contains($profile, "public const PASSKEYS_URL = 'site.passkeys_url';"));

$siteJs = (string)@file_get_contents($site . 'themes/js/passkeys.js');
check('скрипт сайта - копия компонентного', $siteJs !== '' && $siteJs === (string)file_get_contents(__DIR__ . '/../assets/components/pbauth/js/passkeys.js'));
check('скрипт сайта сжимается build-assets.sh', str_contains((string)@file_get_contents($site . 'build-assets.sh'), "  themes/js/passkeys.js\n"));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
