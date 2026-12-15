<?php
/**
 * Пакет «Удобство 2FA» на сайте Comstil: ключи в девяти локалях сайта и
 * сайтовые шаблоны подключения, шага кода и «Безопасности».
 *
 * `lang()` сайта читает только `App/lang/<локаль>/auth.php` — ключа нет там,
 * и на странице голый ключ. Ключи `security_*` пакета проверяет
 * tests/security-lang-site.php, здесь — остальные (tests/support/two-factor-ux-keys.php).
 *
 * Шаблоны собираются настоящим движком на каждой локали: без голых ключей,
 * с экранированной нагрузкой и — главное для выкладки — со СТАРЫМ
 * компонентом: сайт едет на боевой первым, и без новых переменных
 * (`otpauth_qr`, `two_factor_required`, `trust_device_days`, `trust_enabled`)
 * страница обязана собраться без новых блоков. Каждая печать в трёх
 * шаблонах — через |escape.
 *
 * Сайт лежит в отдельном репозитории: ищется на три уровня выше
 * (Comstil/Extras/pbAuth) или по PBAUTH_SITE_APP; нет — выход с кодом 2.
 *
 *   php tests/two-factor-ux-site.php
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
require __DIR__ . '/support/two-factor-ux-keys.php';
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
$keys = two_factor_ux_keys();

echo '--- Ключи в девяти локалях сайта ---', PHP_EOL;

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $app . "lang/{$locale}/auth.php";
}

foreach ($locales as $locale) {
    $set = $strings[$locale];
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key]) && placeholders($set[$key]) !== placeholders($strings['en'][$key])));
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

class UxSiteProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-ux-site-' . getmypid() . '/';
mkdir($cache, 0777, true);

$fenom = pbFenom::factory(new UxSiteProvider($app . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new UxSiteProvider($app . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => site_lang($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => site_lang((string) $key, $params));
$fenom->addModifier('asset', static fn ($path) => '/' . $path);
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$payload = '" autofocus onfocus=alert(1) x="';
$breakout = '" autofocus';
$bare = '~\bauth\.[a-z_]+~';

$base = ['errors' => [], 'success_message' => '', 'error_message' => '', 'backup_codes' => []];
$setup = $base + ['two_factor_on' => false, 'otpauth_uri' => 'otpauth://totp/Site:a?secret=ABC', 'secret_readable' => 'ABCD EFGH'];
$enabled = $base + ['two_factor_on' => true, 'backup_codes_left' => 8, 'passwordless' => false];
$qr = ['view' => 37, 'size' => 200, 'path' => 'M4 4h7v1h-7z' . $payload];

foreach ($locales as $locale) {
    try {
        $old = $fenom->fetch('auth/chunks/form.twoFactor', $setup);
        check("{$locale}: подключение со старым компонентом - без QR", !str_contains($old, '<svg') && str_contains($old, 'ABCD EFGH') && !preg_match($bare, $old));

        $page = $fenom->fetch('auth/chunks/form.twoFactor', $setup + ['otpauth_qr' => $qr, 'two_factor_required' => true]);
        check("{$locale}: QR в странице, путь экранирован", str_contains($page, 'viewBox="0 0 37 37"') && !str_contains($page, $breakout) && str_contains($page, '&quot; autofocus'));
        check("{$locale}: обязательный - предупреждение, без голых ключей", str_contains($page, 'role="alert"') && !preg_match($bare, $page));

        $on = $fenom->fetch('auth/chunks/form.twoFactor', $enabled);
        $required = $fenom->fetch('auth/chunks/form.twoFactor', $enabled + ['two_factor_required' => true]);
        check("{$locale}: обычному - кнопка выключения есть", str_contains($on, 'action="/twoFactorDisable"'));
        check("{$locale}: обязательному - кнопки нет", !str_contains($required, 'action="/twoFactorDisable"') && str_contains($required, 'action="/twoFactorBackupCodes"') && !preg_match($bare, $required));

        $challenge = $fenom->fetch('auth/chunks/form.twoFactorChallenge', $base);
        check("{$locale}: шаг кода со старым компонентом - без флажка", !str_contains($challenge, 'trust_device') && !preg_match($bare, $challenge));
        $trust = $fenom->fetch('auth/chunks/form.twoFactorChallenge', $base + ['trust_device_days' => 30]);
        check("{$locale}: флажок доверия с числом дней", str_contains($trust, 'name="trust_device"') && str_contains($trust, '30') && !preg_match($bare, $trust));

        $securityBase = ['log_enabled' => false, 'logout_everywhere' => true, 'entries' => [], 'success_message' => '', 'error_message' => ''];
        $oldSecurity = $fenom->fetch('auth/chunks/form.security', $securityBase);
        check("{$locale}: «Безопасность» со старым компонентом - без блока", !str_contains($oldSecurity, 'forgetTrustedDevices') && !preg_match($bare, $oldSecurity));
        $security = $fenom->fetch('auth/chunks/form.security', $securityBase + [
            'trust_enabled' => true,
            'trusted_count' => 1,
            'trusted_devices' => [['device' => $payload, 'ip' => '', 'added' => $payload, 'used' => $payload, 'current' => true]],
        ]);
        check("{$locale}: доверенные устройства - экранированы", !str_contains($security, $breakout) && substr_count($security, '&quot; autofocus') === 3 && !preg_match($bare, $security));
        check("{$locale}: «забыть все» - POST с csrf", str_contains($security, 'action="/forgetTrustedDevices" method="post"') && str_contains($security, 'value="token"'));
        $empty = $fenom->fetch('auth/chunks/form.security', $securityBase + ['trust_enabled' => true, 'trusted_count' => 0, 'trusted_devices' => []]);
        check("{$locale}: устройств нет - текст, без кнопки", !str_contains($empty, 'forgetTrustedDevices') && !preg_match($bare, $empty));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Каждая печать экранирована ---', PHP_EOL;

foreach (['form.twoFactor', 'form.twoFactorChallenge', 'form.security'] as $name) {
    $body = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($app . "elements/auth/chunks/{$name}.tpl"));
    preg_match_all('~\{(\$[^{}]*)\}~u', (string)$body, $m);
    $raw = array_values(array_filter($m[1], static fn($tag) => !preg_match('~\|\s*e(scape)?\b~u', $tag)));
    check("{$name}.tpl", $raw === [], implode(' | ', $raw));
}

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
