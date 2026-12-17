<?php
/**
 * Пакет «Вход из письма» в компоненте: ключи в четырёх локалях и шаблоны.
 *
 * Ключи (tests/support/email-login-keys.php) есть в en/ru/uk/de, с теми же
 * подстановками, что в en, и без разметки. Шаблоны страниц и письмо
 * собираются настоящим движком на каждой локали: без голых ключей, нагрузка
 * в почте, токене и сообщении экранирована. Форма входа показывает ссылку
 * только при `email_login_available`. Каждая печать в новых шаблонах — через
 * |escape.
 *
 *   php tests/email-login-lang.php
 */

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
$locales = ['en', 'ru', 'uk', 'de'];
$keys = email_login_keys($root);

echo '--- Ключи в четырёх локалях ---', PHP_EOL;

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $root . "lang/{$locale}/auth.php";
}

foreach ($strings as $locale => $set) {
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key]) && email_login_placeholders($set[$key]) !== email_login_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

check('у «проверьте почту» есть :email и :minutes', email_login_placeholders($strings['en']['form_email_login_code_sent'] ?? '') === ['email', 'minutes']);
check('у срока в письме есть :minutes', email_login_placeholders($strings['en']['email_login_ttl'] ?? '') === ['minutes']);

echo PHP_EOL, '--- Шаблоны ---', PHP_EOL;

function lang_stub(string $key, array $replace = []): string
{
    global $root, $locale;
    static $loaded = [];

    [$group, $item] = explode('.', $key, 2);
    $loaded[$locale][$group] ??= include $root . "lang/{$locale}/{$group}.php";
    $text = $loaded[$locale][$group][$item] ?? $key;

    uksort($replace, static fn ($a, $b): int => strlen((string) $b) <=> strlen((string) $a));
    foreach ($replace as $name => $value) {
        $text = str_replace(":{$name}", (string) $value, $text);
    }

    return $text;
}

class EmailLoginProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-email-login-' . getmypid() . '/';
mkdir($cache, 0700, true);

$fenom = pbFenom::factory(new EmailLoginProvider($root . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new EmailLoginProvider($root . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => lang_stub($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => lang_stub((string) $key, $params));
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$payload = '" autofocus onfocus=alert(1) x="';
$breakout = '" autofocus';
$bare = '~\bauth\.[a-z_]+~';
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => '', 'social_providers' => []];

foreach ($locales as $locale) {
    try {
        $request = $fenom->fetch('auth/chunks/form.emailLogin', ['redirect' => '/x' . $payload, 'old_input' => ['email' => $payload]] + $base);
        check("{$locale}: запрос - форма на emailLoginRequest", str_contains($request, 'action="/emailLoginRequest" method="post"') && str_contains($request, 'value="token"') && !preg_match($bare, $request));
        check("{$locale}: запрос - адрес возврата и почта экранированы", !str_contains($request, $breakout) && substr_count($request, '&quot; autofocus') === 2);

        $code = $fenom->fetch('auth/chunks/form.emailLoginCode', ['email' => $payload, 'minutes' => 15, 'redirect' => '', 'errors' => ['code' => $payload]] + $base);
        check("{$locale}: код - форма кода и повторная отправка", str_contains($code, 'action="/emailLoginCode"') && str_contains($code, 'action="/emailLoginRequest"') && str_contains($code, '15') && !preg_match($bare, $code));
        // В самом шаблоне есть `autocomplete="..." autofocus`, поэтому сырая
        // нагрузка ищется по хвосту.
        check("{$locale}: код - почта и ошибка экранированы", !str_contains($code, 'alert(1) x="') && substr_count($code, '&quot; autofocus') === 3);

        $confirm = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => $payload, 'link_invalid' => false, 'link_error' => ''] + $base);
        check("{$locale}: чужой браузер - кнопка POST с токеном", str_contains($confirm, 'action="/emailLoginConfirm" method="post"') && str_contains($confirm, 'name="token"') && !preg_match($bare, $confirm));
        check("{$locale}: токен экранирован", !str_contains($confirm, $breakout) && str_contains($confirm, '&quot; autofocus'));

        $invalid = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => '', 'link_invalid' => true, 'link_error' => ''] + $base);
        check("{$locale}: недействительна - текст и «запросить новое»", str_contains($invalid, lang_stub('auth.email_login_link_invalid')) && str_contains($invalid, 'href="/pageEmailLogin"') && !str_contains($invalid, '<form') && !preg_match($bare, $invalid));

        $denied = $fenom->fetch('auth/chunks/form.emailLoginLink', ['token' => '', 'link_invalid' => false, 'link_error' => $payload] + $base);
        check("{$locale}: отказ аккаунта - экранирован, без кнопки", !str_contains($denied, $breakout) && str_contains($denied, '&quot; autofocus') && !str_contains($denied, '<form'));

        $mail = $fenom->fetch('auth/chunks/email.emailLogin', ['username' => $payload, 'email' => 'a@example.com', 'link' => 'https://example.com/login/email/abc?x=1&y=2', 'code' => '012345', 'minutes' => 15]);
        check("{$locale}: письмо - ссылка, код и срок", str_contains($mail, 'href="https://example.com/login/email/abc?x=1&amp;y=2"') && str_contains($mail, '012345') && str_contains($mail, '15') && !preg_match($bare, $mail));
        check("{$locale}: письмо - имя экранировано", !str_contains($mail, $breakout) && str_contains($mail, '&quot; autofocus'));

        $login = $fenom->fetch('auth/chunks/form.login', $base);
        $loginOn = $fenom->fetch('auth/chunks/form.login', ['email_login_available' => true] + $base);
        check("{$locale}: форма входа - ссылки нет, пока выключено", !str_contains($login, 'pageEmailLogin'));
        check("{$locale}: форма входа - ссылка, когда включено", str_contains($loginOn, 'href="/pageEmailLogin"') && !preg_match($bare, $loginOn));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Каждая печать экранирована ---', PHP_EOL;

foreach (['form.emailLogin', 'form.emailLoginCode', 'form.emailLoginLink', 'email.emailLogin'] as $name) {
    $body = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($root . "elements/auth/chunks/{$name}.tpl"));
    preg_match_all('~\{(\$[^{}]*)\}~u', (string)$body, $m);
    $raw = array_values(array_filter($m[1], static fn($tag) => !preg_match('~\|\s*e(scape)?\b~u', $tag)));
    check("{$name}.tpl", $raw === [], implode(' | ', $raw));
}

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
