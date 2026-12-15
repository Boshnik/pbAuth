<?php
/**
 * Пакет «Проверка пароля по базе утечек» в компоненте: ключи в четырёх
 * локалях и шаблоны.
 *
 * Ключи (tests/support/password-leak-keys.php) есть в en/ru/uk/de, без
 * подстановок и без разметки; в тексте ошибки нет числа вхождений. Страницы
 * «Безопасность» и смены пароля собираются настоящим движком на каждой
 * локали: без `password_leaked` блока нет, с ним — заголовок, текст и ссылка
 * на смену пароля, голых ключей нет.
 *
 *   php tests/password-leak-lang.php
 */

$vendor = __DIR__ . '/vendor/autoload.php';
if (!is_readable($vendor)) {
    fwrite(STDERR, "Нет зависимостей тестов: запустите composer install в tests/.\n");

    exit(1);
}

require $vendor;
require __DIR__ . '/support/password-leak-keys.php';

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
$locales = ['en', 'ru', 'uk', 'de'];
$keys = password_leak_keys($root);

echo '--- Ключи в четырёх локалях ---', PHP_EOL;

$expected = ['password_leak_error', 'password_leak_warning_link', 'password_leak_warning_text', 'password_leak_warning_title'];
check('ключи пакета собраны из шаблонов и кода', $keys === $expected, implode(', ', $keys));

foreach ($locales as $locale) {
    $set = include $root . "lang/{$locale}/auth.php";

    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $placeholders = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && preg_match('~:[a-z_]+~', $set[$key])));
    check("{$locale}: без подстановок", $placeholders === [], implode(', ', $placeholders));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));

    check("{$locale}: в ошибке нет числа вхождений", isset($set['password_leak_error']) && !preg_match('~\d~', $set['password_leak_error']));
}

echo PHP_EOL, '--- Шаблоны ---', PHP_EOL;

function lang_stub(string $key, array $replace = []): string
{
    global $root, $locale;
    static $loaded = [];

    [$group, $item] = explode('.', $key, 2);
    $loaded[$locale][$group] ??= include $root . "lang/{$locale}/{$group}.php";
    $text = $loaded[$locale][$group][$item] ?? $key;

    foreach ($replace as $name => $value) {
        $text = str_replace(":{$name}", (string) $value, $text);
    }

    return $text;
}

class PasswordLeakProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-password-leak-' . getmypid() . '/';
mkdir($cache, 0777, true);

$fenom = pbFenom::factory(new PasswordLeakProvider($root . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new PasswordLeakProvider($root . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => lang_stub($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => lang_stub((string) $key, $params));
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$bare = '~\bauth\.[a-z_]+~';
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => ''];
$security = ['log_enabled' => false, 'entries' => [], 'trust_enabled' => false, 'trusted_devices' => [], 'trusted_count' => 0, 'logout_everywhere' => false] + $base;

foreach ($locales as $locale) {
    try {
        $title = lang_stub('auth.password_leak_warning_title');
        $text = lang_stub('auth.password_leak_warning_text');

        $off = $fenom->fetch('auth/chunks/form.security', $security);
        $offFalse = $fenom->fetch('auth/chunks/form.security', ['password_leaked' => false] + $security);
        check("{$locale}: «Безопасность» без отметки - блока нет", !str_contains($off, $title) && !str_contains($offFalse, $title) && !preg_match($bare, $off));
        $on = $fenom->fetch('auth/chunks/form.security', ['password_leaked' => true] + $security);
        check("{$locale}: «Безопасность» - блок, текст и ссылка на смену", str_contains($on, $title) && str_contains($on, $text) && str_contains($on, 'href="/pageChangePassword"') && str_contains($on, lang_stub('auth.password_leak_warning_link')) && !preg_match($bare, $on));

        $off = $fenom->fetch('auth/chunks/form.changePassword', $base);
        check("{$locale}: смена пароля без отметки - блока нет", !str_contains($off, $title) && !preg_match($bare, $off));
        $on = $fenom->fetch('auth/chunks/form.changePassword', ['password_leaked' => true] + $base);
        check("{$locale}: смена пароля - блок и ссылка к полю", str_contains($on, $title) && str_contains($on, $text) && str_contains($on, 'href="#password"') && str_contains($on, 'id="password"') && !preg_match($bare, $on));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
