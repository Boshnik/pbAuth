<?php
/**
 * Пакет «Вход из письма» на сайте Comstil: ключи в девяти локалях сайта,
 * сайтовые шаблоны и подключение.
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` — ключа нет там,
 * и на странице голый ключ. Шаблоны собираются настоящим движком на каждой
 * локали: без голых ключей, с экранированной нагрузкой и — главное для
 * выкладки — со СТАРЫМ компонентом: сайт едет на боевой первым, и без
 * переменной `email_login_available` (форма входа) и без класса
 * Support\EmailLogin (окно входа, функция `email_login()`) ссылки нет, а
 * маршрут `pageEmailLogin`, которого там нет, не спрашивается вовсе.
 *
 * Сайт лежит в отдельном репозитории: ищется на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет — выход с кодом 2.
 *
 *   php tests/email-login-site.php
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
require __DIR__ . '/support/email-login-keys.php';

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
$locales = ['de', 'en', 'es', 'pl', 'ro', 'ru', 'tr', 'uk', 'zh'];
$keys = email_login_keys($root);

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $app . "lang/{$locale}/auth.php";
}

// Ключи сайтовых шаблонов тоже: сайт мог позвать ключ, которого нет в
// компоненте.
foreach (glob($app . 'elements/auth/chunks/{,modals/}*{emailLogin,login}*.tpl', GLOB_BRACE) ?: [] as $file) {
    preg_match_all('~auth\.((?:form_)?email_login_[a-z_]+|field_email_code)\b~', (string)file_get_contents($file), $m);
    $keys = array_values(array_unique(array_merge($keys, $m[1])));
}

foreach ($locales as $locale) {
    $set = $strings[$locale];
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key]) && email_login_placeholders($set[$key]) !== email_login_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));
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

/** Сайтовая `email_login()`: ответ задаёт тест. */
$GLOBALS['email_login_stub'] = ['enabled' => false, 'url' => ''];
function email_login(): array
{
    return $GLOBALS['email_login_stub'];
}

function socialProviders(): array
{
    return [];
}

class EmailLoginSiteProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-email-login-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$routes = [];
$fenom = pbFenom::factory(new EmailLoginSiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new EmailLoginSiteProvider($app . 'elements/'));
$fenom->addAllowedFunctions(['email_login', 'socialProviders']);
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addModifier('config', static fn ($key = '') => ['site_name' => 'Site', 'site_url' => 'https://example.com/', 'emailsender' => 'no-reply@example.com'][$key] ?? '');
$fenom->addModifier('lang_tag', static fn ($locale = '') => (string) $locale);
$fenom->addModifier('asset', static fn ($path) => '/' . $path);
$fenom->addFunction('route', static function (array $params) use (&$routes) {
    $routes[] = $params[0] ?? '';

    return '/' . ($params[0] ?? '');
});
$fenom->addFunction('csrf_token', static fn () => 'token');
// Сайтовые теги защиты форм (App/Helpers/fenom/inline_tags.php).
$fenom->addFunction('turnstile', static fn () => '');
$fenom->addFunction('form_guard', static fn () => '<input type="hidden" name="honeypot" value="">');

$payload = '" autofocus onfocus=alert(1) x="';
$raw = 'alert(1) x="';
$bare = '~\b(auth|emails)\.[a-z_.]+~';
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => '', 'social_providers' => []];
// Окно читает и плейсхолдеры (ключи доступа): без них - как старый pbAuth.
$modx = new class {
    public $resource;
    public $config = ['cultureKey' => 'en'];

    public function __construct()
    {
        $this->resource = (object) ['uri' => 'cargo/15'];
    }

    public function getPlaceholder(string $key)
    {
        return null;
    }
};

foreach ($locales as $locale) {
    try {
        $routes = [];
        $old = $fenom->fetch('auth/chunks/form.login', $base);
        check("{$locale}: вход со старым компонентом - ссылки нет, маршрут не спрошен", !str_contains($old, 'pageEmailLogin') && !in_array('pageEmailLogin', $routes, true) && !preg_match($bare, $old));
        $on = $fenom->fetch('auth/chunks/form.login', ['email_login_available' => true] + $base);
        check("{$locale}: вход с новым компонентом - ссылка", str_contains($on, 'href="/pageEmailLogin"') && !preg_match($bare, $on));

        $GLOBALS['email_login_stub'] = ['enabled' => false, 'url' => ''];
        $modalOld = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно со старым компонентом - ссылки нет", !str_contains($modalOld, 'login/email') && !preg_match($bare, $modalOld));
        $GLOBALS['email_login_stub'] = ['enabled' => true, 'url' => '/login/email'];
        $modalOn = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно - ссылка, адрес возврата дописывает скрипт", str_contains($modalOn, 'href="/login/email" data-auth-redirect') && !preg_match($bare, $modalOn));

        $request = $fenom->fetch('auth/chunks/form.emailLogin', ['redirect' => '/x' . $payload, 'old_input' => ['email' => $payload]] + $base);
        check("{$locale}: запрос - форма, экранирование", str_contains($request, 'action="/emailLoginRequest"') && !str_contains($request, $raw) && substr_count($request, '&quot; autofocus') === 2 && !preg_match($bare, $request));

        $code = $fenom->fetch('auth/chunks/form.emailLoginCode', ['email' => $payload, 'minutes' => 15, 'redirect' => '', 'errors' => ['code' => $payload]] + $base);
        check("{$locale}: код - форма и повторная отправка", str_contains($code, 'action="/emailLoginCode"') && str_contains($code, 'action="/emailLoginRequest"') && !preg_match($bare, $code));
        check("{$locale}: код - экранирование", !str_contains($code, $raw) && substr_count($code, '&quot; autofocus') === 3);

        $confirm = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => $payload, 'link_invalid' => false, 'link_error' => ''] + $base);
        check("{$locale}: чужой браузер - кнопка POST, токен экранирован", str_contains($confirm, 'action="/emailLoginConfirm" method="post"') && !str_contains($confirm, $raw) && !preg_match($bare, $confirm));
        $invalid = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => '', 'link_invalid' => true, 'link_error' => ''] + $base);
        check("{$locale}: недействительна - текст и «запросить новое»", str_contains($invalid, site_lang('auth.email_login_link_invalid')) && str_contains($invalid, 'href="/pageEmailLogin"') && !str_contains($invalid, '<form') && !preg_match($bare, $invalid));
        $denied = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => '', 'link_invalid' => false, 'link_error' => $payload] + $base);
        check("{$locale}: отказ аккаунта - экранирован", !str_contains($denied, $raw) && str_contains($denied, '&quot; autofocus'));

        $mail = $fenom->fetch('auth/chunks/email.emailLogin', [
            'username' => $payload,
            'email' => 'a@example.com',
            'link' => 'https://example.com/login/email/abc',
            'code' => '012345',
            'minutes' => 15,
            'modx' => (object) ['config' => ['cultureKey' => $locale]],
        ]);
        check("{$locale}: письмо - кнопка, ссылка, код, срок", substr_count($mail, 'href="https://example.com/login/email/abc"') === 2 && str_contains($mail, '012345') && str_contains($mail, '15') && !preg_match($bare, $mail), substr($mail, 0, 200));
        check("{$locale}: письмо - имя экранировано", !str_contains($mail, $raw) && str_contains($mail, '&quot; autofocus'));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Каждая печать экранирована ---', PHP_EOL;

foreach (['form.emailLogin', 'form.emailLoginCode', 'form.emailLoginLink', 'email.emailLogin'] as $name) {
    $body = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($app . "elements/auth/chunks/{$name}.tpl"));
    preg_match_all('~\{(\$[^{}]*)\}~u', (string)$body, $m);
    $unescaped = array_values(array_filter($m[1], static fn($tag) => !preg_match('~\|\s*e(scape)?\b~u', $tag)));
    check("{$name}.tpl", $unescaped === [], implode(' | ', $unescaped));
}

echo PHP_EOL, '--- Подключение ---', PHP_EOL;

$mainJs = (string)file_get_contents(dirname($app) . '/themes/js/main.js');
check('скрипт окна дописывает адрес возврата ссылке', str_contains($mainJs, "querySelectorAll('.social-auth a[href], a[data-auth-redirect]')"));

$config = (string)file_get_contents($app . 'config/pbauth.php');
check('на сайте возможность включена', str_contains($config, "'email_login_enabled' => true,"));
check('наследник подключён строкой ::class', str_contains($config, "'email_login' => \\PageBlocks\\App\\Http\\Controllers\\Auth\\EmailLoginController::class,"));

$controller = (string)file_get_contents($app . 'Http/Controllers/Auth/EmailLoginController.php');
check('наследник: та же посадка, что после пароля', str_contains($controller, 'use LandsInCabinet;') && str_contains($controller, 'function emailLoginRedirect(') && str_contains($controller, 'businessRoleStop(') && str_contains($controller, 'freightStop('));

$functions = (string)file_get_contents($app . 'bootstrap/functions.php');
check('email_login() без класса отвечает «выключено»', (bool)preg_match('~function email_login\(\): array\s*\{\s*if \(!class_exists\(\\\\Boshnik\\\\PbAuth\\\\Support\\\\EmailLogin::class\)~', $functions));
check('email_login() разрешена в шаблонах', str_contains((string)file_get_contents($app . 'Helpers/fenom/php_functions.php'), "'email_login',"));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
