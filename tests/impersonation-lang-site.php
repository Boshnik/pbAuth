<?php
/**
 * Режим «менеджер под пользователем» на сайте Comstil: ключи в девяти локалях
 * сайта, плашка сайта и её подключение в оболочках.
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` - ключа нет там,
 * и на плашке голый ключ, даже если в компоненте он есть. Плашка сайта
 * собирается настоящим движком на каждой локали без голых ключей и с
 * экранированным логином. Функция `impersonation()` обязана пережить сайт со
 * старым pbAuth, где класса `Impersonation` нет: сайтовая часть едет на боевой
 * раньше компонента.
 *
 * Сайт лежит в отдельном репозитории. Здесь его ищут на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет каталога - выход с
 * кодом 2 и причиной, как велит docs/tests.md.
 *
 *   php tests/impersonation-lang-site.php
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
require __DIR__ . '/support/impersonation-keys.php';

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
$keys = impersonation_keys(__DIR__ . '/../core/components/pbauth/');

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $app . "lang/{$locale}/auth.php";
}

foreach ($locales as $locale) {
    $set = $strings[$locale];
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key])
        && impersonation_placeholders($set[$key]) !== impersonation_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));
}

echo PHP_EOL, '--- Функция impersonation() без класса Impersonation ---', PHP_EOL;

// Отдельным процессом: functions.php сайта заводит десятки глобальных
// функций, и здесь они мешали бы заглушкам.
$code = 'require ' . var_export($app . 'bootstrap/functions.php', true) . '; echo json_encode(impersonation());';
$out = shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($code) . ' 2>&1');
check('старый pbAuth: режим выключен, без ошибки', trim((string)$out) === '{"active":false}', (string)$out);

$allowed = include $app . 'Helpers/fenom/php_functions.php';
check('impersonation разрешена шаблонам', in_array('impersonation', $allowed, true));

echo PHP_EOL, '--- Плашка подключена в оболочках ---', PHP_EOL;

foreach (['templates/base.tpl', 'auth/templates/auth.tpl'] as $layout) {
    $body = (string)file_get_contents($app . 'elements/' . $layout);
    check("{$layout}: плашка сразу после <body>", (bool)preg_match("~<body>\\s*(\\{\\*.*?\\*\\}\\s*)?\\{insert 'file:chunks/main/impersonate-banner\\.tpl'\\}~su", $body));
}

echo PHP_EOL, '--- Плашка сайта ---', PHP_EOL;

/** То же, что `Lang::get()` PageBlocks: группа, вложенный ключ, `:имя`. */
function site_lang(string $key, array $replace = []): string
{
    global $app, $locale;
    static $loaded = [];

    [$group, $path] = array_pad(explode('.', $key, 2), 2, '');
    $file = $app . "lang/{$locale}/{$group}.php";
    $loaded[$locale][$group] ??= is_readable($file) ? include $file : [];

    $text = $loaded[$locale][$group][$path] ?? null;
    if (!is_string($text)) {
        return $key;
    }

    uksort($replace, static fn ($a, $b): int => strlen((string) $b) <=> strlen((string) $a));
    foreach ($replace as $name => $value) {
        $text = str_replace(":{$name}", (string) $value, $text);
    }

    return $text;
}

/** Данные, которые вернула бы сайтовая функция. */
function impersonation(): array
{
    return $GLOBALS['impersonation_stub'];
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

$cache = sys_get_temp_dir() . '/pbauth-imp-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$fenom = pbFenom::factory(new SiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new SiteProvider($app . 'elements/'));
$fenom->addAllowedFunctions(['impersonation']);
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addFunction('csrf_token', static fn () => 'token');

$payload = '" autofocus onfocus=alert(1) x="';
$breakout = '" autofocus';

foreach ($locales as $locale) {
    try {
        $GLOBALS['impersonation_stub'] = ['active' => true, 'id' => 42, 'username' => $payload, 'action' => '/impersonate/stop'];
        $banner = $fenom->fetch('chunks/main/impersonate-banner.tpl', []);
        check("{$locale}: без голых ключей", !preg_match('~\bauth\.[a-z_]+~', $banner), substr($banner, 0, 200));
        check("{$locale}: логин экранирован", !str_contains($banner, $breakout) && str_contains($banner, '&quot; autofocus') && str_contains($banner, '42'));
        check("{$locale}: форма POST на возврат с _token", str_contains($banner, 'action="/impersonate/stop" method="post"') && str_contains($banner, 'name="_token" value="token"'));

        $GLOBALS['impersonation_stub'] = ['active' => false];
        check("{$locale}: без режима пусто", trim($fenom->fetch('chunks/main/impersonate-banner.tpl', [])) === '');
    } catch (\Throwable $e) {
        check("{$locale}: плашка собирается", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
