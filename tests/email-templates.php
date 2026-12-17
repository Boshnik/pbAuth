<?php
/**
 * Письма компонента: тексты из `lang/<локаль>/auth.php`.
 *
 * Шаблоны писем раньше выбирали язык `{switch $modx->config.cultureKey}`
 * и держали тексты в себе. Теперь они зовут `lang()`, а локаль у `Lang`
 * PageBlocks - тот же `cultureKey`. Проверяется, что каждое письмо на каждом
 * из четырёх языков собирается без голых ключей `auth.*`, подставляет имя и
 * почту ровно один раз экранированными и печатает ссылку.
 *
 *   php tests/email-templates.php
 */

$vendor = __DIR__ . '/vendor/autoload.php';
if (!is_readable($vendor)) {
    fwrite(STDERR, "Нет зависимостей тестов: запустите composer install в tests/.\n");

    exit(1);
}

require $vendor;

if (!class_exists(pbFenom::class)) {
    fwrite(STDERR, "Нет pageblocks/fenom: запустите composer install в tests/.\n");

    exit(1);
}

$root = __DIR__ . '/../core/components/pbauth/';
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

/** Дописывает `.tpl`, как FileProvider PageBlocks. */
class EmailProvider extends pbFenom\Provider
{
    protected function _getTemplatePath(string $tpl): string
    {
        if (!preg_match('/\.(tpl|html)$/', $tpl)) {
            $tpl .= '.tpl';
        }

        return parent::_getTemplatePath($tpl);
    }
}

/** То же, что `Lang::get()` PageBlocks: строка группы и подстановка `:имя`. */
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

$cache = sys_get_temp_dir() . '/pbauth-mail-' . getmypid() . '/';
mkdir($cache, 0700, true);

$fenom = pbFenom::factory(new EmailProvider($root . 'elements/'), $cache, [
    'auto_reload' => true,
    'force_compile' => true,
    'force_include' => true,
    'force_verify' => true,
]);
// PageBlocks заводит `lang` и тегом, и модификатором - формы `{lang 'x'}` и
// `{lang('x', [...])}` разбираются по-разному.
$fenom->addFunction('lang', static fn (array $params) => lang_stub($params[0] ?? '', $params[1] ?? []));
$fenom->addModifier('lang', static fn ($key, array $params = []) => lang_stub((string) $key, $params));

$name = 'Ann <b>&"';
$nameOnce = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$email = 'ann+<i>@example.com';
$emailOnce = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
$link = 'https://example.com/x?a=1&b=2';
$linkOnce = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

$emails = [
    'email.verifyEmail' => [['username' => $name, 'verifyUrl' => $link], false],
    'email.resetPassword' => [['username' => $name, 'link' => $link], false],
    'email.confirmEmailChange' => [['username' => $name, 'email' => $email, 'confirmUrl' => $link], true],
    'email.emailChangeRequested' => [['username' => $name, 'email' => $email, 'profileUrl' => $link], true],
    // Текст события собирает SecurityNotice::data() - здесь он подставляется
    // на каждой локали заново, с почтой внутри: она должна уехать в письмо
    // экранированной один раз.
    'email.securityNotice' => [['username' => $name, 'time' => '01.01.2027 10:00 UTC', 'ip' => '203.0.113.7', 'forgotUrl' => $link], true],
];

foreach (['en', 'ru', 'uk', 'de'] as $locale) {
    echo PHP_EOL, "--- {$locale} ---", PHP_EOL;

    $emails['email.securityNotice'][0]['text'] = lang_stub('auth.security_text_email_changed', ['email' => $email]);

    foreach ($emails as $template => [$data, $withEmail]) {
        try {
            $html = $fenom->fetch("auth/chunks/{$template}", $data);
        } catch (\Throwable $e) {
            check("{$template}: собирается", false, $e->getMessage());
            continue;
        }

        $greeting = str_replace(':username', $nameOnce, lang_stub('auth.email_greeting'));
        check("{$template}: без голых ключей", !preg_match('~auth\.\w+~', $html), $html);
        check("{$template}: приветствие с именем", str_contains($html, "<p>{$greeting}</p>"));
        check("{$template}: имя не экранировано дважды", !str_contains($html, '&amp;lt;'));
        check("{$template}: ссылка", str_contains($html, ">{$linkOnce}</a>"));
        if ($withEmail) {
            check("{$template}: новая почта", substr_count($html, $emailOnce) === 1);
        }
        if ($template === 'email.securityNotice') {
            check("{$template}: время и IP", str_contains($html, '01.01.2027 10:00 UTC') && str_contains($html, '203.0.113.7'));
            $noIp = $fenom->fetch("auth/chunks/{$template}", ['ip' => ''] + $emails[$template][0]);
            check("{$template}: без IP строки нет", !str_contains($noIp, '<br>'));
        }
    }
}

echo PHP_EOL, '--- Ключи писем во всех локалях ---', PHP_EOL;

$sets = [];
foreach (['en', 'ru', 'uk', 'de'] as $language) {
    $strings = include $root . "lang/{$language}/auth.php";
    $sets[$language] = array_keys(array_filter(
        $strings,
        static fn ($key) => preg_match('~^(email_(greeting|verify_|reset_|change_confirm_|change_notice_(text|action))|security_(subject|text|when|ip|not_you))~', $key),
        ARRAY_FILTER_USE_KEY
    ));
}
foreach (['ru', 'uk', 'de'] as $language) {
    check("{$language}: те же ключи, что в en", $sets[$language] === $sets['en']);
}

array_map('unlink', glob($cache . '*') ?: []);
rmdir($cache);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
