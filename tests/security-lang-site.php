<?php
/**
 * Пакет «Защита аккаунта» на сайте Comstil: ключи в девяти локалях сайта и
 * сборка сайтовых шаблонов.
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` - ключа нет там,
 * и на странице голый ключ, даже если в компоненте он есть. Поэтому каждый
 * ключ пакета (список - tests/support/security-keys.php) обязан быть во всех
 * девяти локалях с теми же подстановками. Сайтовые копии письма и страницы
 * собираются настоящим движком на сайтовом макете писем и печатаются на
 * каждой локали без голых ключей и с экранированной нагрузкой.
 *
 * Сайт лежит в отдельном репозитории. Здесь его ищут на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет каталога - выход с
 * кодом 2 и причиной, как велит docs/tests.md.
 *
 *   php tests/security-lang-site.php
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
require __DIR__ . '/support/security-keys.php';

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

$locales = ['de', 'en', 'es', 'pl', 'ro', 'ru', 'tr', 'uk', 'zh'];
$keys = security_keys(__DIR__ . '/../core/components/pbauth/');
// Только у сайта: подпись кнопки в письме на сайтовом макете.
$keys[] = 'security_change_password';

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $app . "lang/{$locale}/auth.php";
}

foreach ($locales as $locale) {
    $set = $strings[$locale];
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = [];
    foreach ($keys as $key) {
        if (isset($set[$key], $strings['en'][$key]) && placeholders($set[$key]) !== placeholders($strings['en'][$key])) {
            $mismatch[] = $key;
        }
    }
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

class SiteProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$fenom = pbFenom::factory(new SiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new SiteProvider($app . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addModifier('config', static fn ($key = '') => ['site_name' => 'Site', 'site_url' => 'https://example.com/', 'emailsender' => 'no-reply@example.com'][$key] ?? '');
$fenom->addModifier('lang_tag', static fn ($locale = '') => (string) $locale);
$fenom->addModifier('asset', static fn ($path) => '/' . $path);
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$payload = '" autofocus onfocus=alert(1) x="';
$breakout = '" autofocus';

foreach ($locales as $locale) {
    try {
        $mail = $fenom->fetch('auth/chunks/email.securityNotice', [
            'subject' => site_lang('auth.security_subject_social_linked'),
            'text' => site_lang('auth.security_text_social_linked', ['provider' => $payload]),
            'username' => $payload,
            'time' => '01.01.2027 10:00 UTC',
            'ip' => '203.0.113.7',
            'forgotUrl' => 'https://example.com/forgot-password',
            'modx' => (object) ['config' => ['cultureKey' => $locale]],
        ]);
        check("{$locale}: письмо без голых ключей", !preg_match('~\b(auth|emails)\.[a-z_.]+~', $mail), substr($mail, 0, 200));
        check("{$locale}: письмо экранирует нагрузку", !str_contains($mail, $breakout) && str_contains($mail, '&quot; autofocus'));
        check("{$locale}: в письме ссылка на смену пароля", str_contains($mail, 'href="https://example.com/forgot-password"'));
    } catch (\Throwable $e) {
        check("{$locale}: письмо собирается", false, $e->getMessage());
    }

    try {
        $page = $fenom->fetch('auth/chunks/form.security', [
            'log_enabled' => true,
            'logout_everywhere' => true,
            'entries' => [['date' => '01.01.2027 10:00', 'event' => $payload, 'method' => $payload, 'ip' => $payload, 'device' => $payload, 'failed' => false]],
            'success_message' => '',
            'error_message' => '',
        ]);
        check("{$locale}: страница без голых ключей", !preg_match('~\bauth\.[a-z_]+~', $page));
        check("{$locale}: страница экранирует нагрузку", !str_contains($page, $breakout) && substr_count($page, '&quot; autofocus') === 4);
    } catch (\Throwable $e) {
        check("{$locale}: страница собирается", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
