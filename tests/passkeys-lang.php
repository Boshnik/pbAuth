<?php
/**
 * Пакет «Ключи доступа» в компоненте: ключи в четырёх локалях и шаблоны.
 *
 * Ключи (tests/support/passkeys-keys.php) есть в en/ru/uk/de, с теми же
 * подстановками, что в en, и без разметки; в русском и украинском текстах
 * для людей нет слова «passkey». Шаблоны собираются настоящим движком на
 * каждой локали: раздел на «Безопасности» есть только при включённой
 * возможности и рисует список, подтверждение тем, что у человека есть, и
 * предел; имя ключа экранировано везде, включая вопрос об удалении и письмо.
 * Кнопка входа на странице входа — по переменной страницы, в окне входа — по
 * плейсхолдеру; без них кнопки нет. Каждая печать в шаблонах — через |escape.
 *
 *   php tests/passkeys-lang.php
 */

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
$locales = ['en', 'ru', 'uk', 'de'];
$keys = passkeys_keys($root);

echo '--- Ключи в четырёх локалях ---', PHP_EOL;

check('ключей набралось', count($keys) >= 40, (string)count($keys));

$strings = [];
foreach ($locales as $locale) {
    $strings[$locale] = include $root . "lang/{$locale}/auth.php";
}

foreach ($strings as $locale => $set) {
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key]) && passkeys_placeholders($set[$key]) !== passkeys_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

foreach (['ru', 'uk'] as $locale) {
    $latin = array_values(array_filter($keys, static fn($key) => isset($strings[$locale][$key]) && stripos($strings[$locale][$key], 'passkey') !== false));
    check("{$locale}: «ключ доступа», без слова passkey", $latin === [], implode(', ', $latin));
}

check('предел — с :limit, свежий вход — с :minutes', passkeys_placeholders($strings['en']['passkeys_limit'] ?? '') === ['limit'] && passkeys_placeholders($strings['en']['passkeys_relogin'] ?? '') === ['minutes'] && passkeys_placeholders($strings['en']['passkeys_fresh_hint'] ?? '') === ['minutes']);
check('письма и вопрос об удалении — с :name', passkeys_placeholders($strings['en']['security_text_passkey_added'] ?? '') === ['name'] && passkeys_placeholders($strings['en']['security_text_passkey_removed'] ?? '') === ['name'] && passkeys_placeholders($strings['en']['passkeys_delete_confirm'] ?? '') === ['name']);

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

/** `$modx` окна входа: только плейсхолдеры. */
class PasskeysModxStub
{
    public array $placeholders = [];

    public function getPlaceholder(string $key)
    {
        return $this->placeholders[$key] ?? null;
    }
}

class PasskeysProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

$cache = sys_get_temp_dir() . '/pbauth-passkeys-' . getmypid() . '/';
mkdir($cache, 0700, true);

$fenom = pbFenom::factory(new PasskeysProvider($root . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
$fenom->addProvider('file', new PasskeysProvider($root . 'elements/'));
$fenom->addFunction('lang', static fn (array $params) => lang_stub($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => lang_stub((string) $key, $params));
$fenom->addFunction('route', static fn (array $params) => '/' . ($params[0] ?? ''));
$fenom->addFunction('csrf_token', static fn () => 'token');

$payload = '" autofocus onfocus=alert(1) x="';
$raw = 'alert(1) x="';
$bare = '~(?<![\w.])auth\.[a-z_]+~';
$base = ['errors' => [], 'old_input' => [], 'success_message' => '', 'error_message' => '', 'social_providers' => []];
$security = ['log_enabled' => false, 'entries' => [], 'trust_enabled' => false, 'trusted_devices' => [], 'trusted_count' => 0, 'logout_everywhere' => false] + $base;
$section = [
    'passkeys_enabled' => true,
    'passkeys' => [],
    'passkeys_can_add' => true,
    'passkeys_limit' => 10,
    'passkeys_password' => true,
    'passkeys_code' => false,
    'passkeys_fresh_minutes' => 10,
    'passkeys_script' => '/assets/components/pbauth/js/passkeys.js',
] + $security;
$listed = ['passkeys' => [
    ['id' => 3, 'name' => $payload, 'added' => '01.12.2026 10:00', 'used' => '', 'synced' => true],
    ['id' => 4, 'name' => 'Ноутбук', 'added' => '02.12.2026 11:00', 'used' => '03.12.2026 12:00', 'synced' => false],
]] + $section;

foreach ($locales as $locale) {
    try {
        $title = lang_stub('auth.passkeys_title');

        $off = $fenom->fetch('auth/chunks/form.security', $security);
        check("{$locale}: выключено - раздела и скрипта нет", !str_contains($off, $title) && !str_contains($off, 'passkeys.js') && !preg_match($bare, $off));

        $empty = $fenom->fetch('auth/chunks/form.security', $section);
        check("{$locale}: пусто - текст, форма спрятана до скрипта", str_contains($empty, lang_stub('auth.passkeys_empty')) && str_contains($empty, 'data-passkey-register data-options="/passkeyRegisterOptions" hidden') && str_contains($empty, 'action="/passkeyRegister"') && !preg_match($bare, $empty));
        check("{$locale}: скрипт подключён, «не поддерживается» спрятано", str_contains($empty, '<script src="/assets/components/pbauth/js/passkeys.js" defer>') && str_contains($empty, 'data-passkey-unsupported hidden'));
        check("{$locale}: с паролем - поле пароля, без кода", str_contains($empty, 'name="password"') && !str_contains($empty, 'name="code"'));

        $both = $fenom->fetch('auth/chunks/form.security', ['passkeys_code' => true] + $section);
        check("{$locale}: пароль и 2FA - «или код»", str_contains($both, 'name="password"') && str_contains($both, 'name="code"') && str_contains($both, lang_stub('auth.passkeys_code_or_label')));
        $codeOnly = $fenom->fetch('auth/chunks/form.security', ['passkeys_password' => false, 'passkeys_code' => true] + $section);
        check("{$locale}: без пароля, с 2FA - только код", !str_contains($codeOnly, 'name="password"') && str_contains($codeOnly, lang_stub('auth.passkeys_code_label')));
        $fresh = $fenom->fetch('auth/chunks/form.security', ['passkeys_password' => false, 'passkeys_code' => false] + $section);
        check("{$locale}: ни пароля, ни 2FA - свежий вход", !str_contains($fresh, 'name="password"') && !str_contains($fresh, 'name="code"') && str_contains($fresh, lang_stub('auth.passkeys_fresh_hint', ['minutes' => 10])));

        $list = $fenom->fetch('auth/chunks/form.security', $listed);
        check("{$locale}: список - имена, даты, «синхронизируется»", str_contains($list, 'Ноутбук') && str_contains($list, '03.12.2026 12:00') && str_contains($list, lang_stub('auth.passkeys_never_used')) && substr_count($list, lang_stub('auth.passkeys_synced')) === 1);
        check("{$locale}: удаление - POST своего id", substr_count($list, 'action="/passkeyDelete" method="post" data-passkey-delete') === 2 && str_contains($list, 'name="id" value="3"') && substr_count($list, 'name="_token" value="token"') === 5);
        check("{$locale}: имя экранировано и в вопросе об удалении", !str_contains($list, $raw) && substr_count($list, '&quot; autofocus') === 3 && !preg_match($bare, $list));

        $full = $fenom->fetch('auth/chunks/form.security', ['passkeys_can_add' => false] + $listed);
        check("{$locale}: предел - формы добавления нет, текст", !str_contains($full, 'data-passkey-register') && str_contains($full, lang_stub('auth.passkeys_limit', ['limit' => 10])));

        $login = $fenom->fetch('auth/chunks/form.login', $base);
        check("{$locale}: вход - без переменной кнопки нет", !str_contains($login, 'data-passkey-login'));
        $loginOn = $fenom->fetch('auth/chunks/form.login', ['passkeys_available' => true, 'passkeys_script' => '/s.js'] + $base);
        check("{$locale}: вход - кнопка спрятана до скрипта, адреса", str_contains($loginOn, 'data-passkey-login hidden') && str_contains($loginOn, 'data-options="/passkeyLoginOptions" data-submit="/passkeyLogin"') && str_contains($loginOn, lang_stub('auth.passkey_login_button')) && str_contains($loginOn, '<script src="/s.js" defer>') && !preg_match($bare, $loginOn));

        $modx = new PasskeysModxStub();
        $modal = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно без плейсхолдера - кнопки нет", !str_contains($modal, 'data-passkey-login') && !preg_match($bare, $modal));
        $modx->placeholders = [
            'pbauth.passkey_login' => '1',
            'pbauth.passkey_login_options' => 'https://example.com/login/passkey/options',
            'pbauth.passkey_login_submit' => 'https://example.com/login/passkey?' . $payload,
            'pbauth.passkey_login_script' => '/assets/components/pbauth/js/passkeys.js',
        ];
        $modalOn = $fenom->fetch('auth/chunks/modals/form.login', ['modx' => $modx] + $base);
        check("{$locale}: окно - кнопка с адресами из плейсхолдеров", str_contains($modalOn, 'data-options="https://example.com/login/passkey/options"') && str_contains($modalOn, lang_stub('auth.passkey_login_button')) && !preg_match($bare, $modalOn));
        check("{$locale}: окно - адрес экранирован", !str_contains($modalOn, $raw) && str_contains($modalOn, '&quot; autofocus'));

        $mail = $fenom->fetch('auth/chunks/email.securityNotice', [
            'username' => 'ivan',
            'text' => lang_stub('auth.security_text_passkey_added', ['name' => $payload]),
            'time' => '01.12.2026 10:00 UTC',
            'ip' => '203.0.113.7',
            'forgotUrl' => 'https://example.com/forgot-password',
        ]);
        check("{$locale}: письмо - имя ключа экранировано", !str_contains($mail, $raw) && str_contains($mail, '&quot; autofocus'));
    } catch (\Throwable $e) {
        check("{$locale}: шаблоны собираются", false, $e->getMessage());
    }
}

array_map('unlink', glob($cache . '*') ?: []);
@rmdir($cache);

echo PHP_EOL, '--- Каждая печать экранирована ---', PHP_EOL;

foreach (['form.security', 'form.login', 'modals/form.login'] as $name) {
    $body = preg_replace('~\{\*.*?\*\}~us', '', (string)file_get_contents($root . "elements/auth/chunks/{$name}.tpl"));
    preg_match_all('~\{(\$[^{}]*)\}~u', (string)$body, $m);
    $raw = array_values(array_filter($m[1], static fn($tag) => !preg_match('~\|\s*e(scape)?\b~u', $tag) && !preg_match('~^\$(old_input|errors)\.~', $tag) && !in_array($tag, ['$kicked_message', '$success_message', '$error_message'], true)));
    $passkeys = array_values(array_filter($raw, static fn($tag) => stripos($tag, 'passkey') !== false));
    check("{$name}.tpl: печать ключей", $passkeys === [], implode(' | ', $passkeys));
}

echo PHP_EOL, '--- Скрипт ---', PHP_EOL;

$js = (string)file_get_contents(__DIR__ . '/../assets/components/pbauth/js/passkeys.js');
check('без зависимостей и без eval', !preg_match('~\b(import|require)\s*\(|\beval\s*\(|new Function\b~', $js));
check('прячет без PublicKeyCredential', str_contains($js, 'window.PublicKeyCredential') && str_contains($js, 'el.hidden = !supported'));
check('отмена и «уже добавлен» различаются', str_contains($js, "'NotAllowedError'") && str_contains($js, "'InvalidStateError'"));
check('CSRF заголовком, повтор по свежему токену', str_contains($js, "'X-CSRF-TOKEN': token(form)") && str_contains($js, 'data.csrf_token'));
check('ответ браузера base64url', str_contains($js, 'attestationObject: toBase64url(') && str_contains($js, 'userHandle: toBase64url('));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
