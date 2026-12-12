<?php
/**
 * Адрес возврата после входа — только путь внутри сайта.
 *
 * Было две копии фильтра (`LoginController::loginRedirect()` и
 * `SocialController::safeRedirect()`), и обе отсекали лишь `//host` и схему.
 * Браузер же считает `\` за `/` и выбрасывает из адреса табуляции и переводы
 * строк, поэтому `/\evil.com` и `/<TAB>/evil.com` уводили на чужой хост.
 * Теперь правило одно — `Support\SafeRedirect::path()`, — и оба контроллера
 * зовут его через `AuthController::safeRedirect()`.
 *
 *   php tests/safe-redirect.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/SafeRedirect.php';

use Boshnik\PbAuth\Support\SafeRedirect;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 56 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Отклоняется ---', PHP_EOL;

$rejected = [
    '/\\evil.com' => '/\\evil.com',
    '\\/evil.com' => '\\/evil.com',
    '/\\/evil.com' => '/\\/evil.com',
    '/<TAB>/evil.com' => "/\t/evil.com",
    '/<LF>/evil.com' => "/\n/evil.com",
    '/<CR>/evil.com' => "/\r/evil.com",
    '/<NUL>/evil.com' => "/\0/evil.com",
    '/<DEL>/evil.com' => "/\x7F/evil.com",
    '<TAB>//evil.com' => "\t//evil.com",
    '//evil.com' => '//evil.com',
    '///evil.com' => '///evil.com',
    'https://evil.com' => 'https://evil.com',
    'HTTP://evil.com' => 'HTTP://evil.com',
    'javascript:alert(1)' => 'javascript:alert(1)',
    'data:text/html,x' => 'data:text/html,x',
    'evil.com' => 'evil.com',
    'profile (без ведущего /)' => 'profile',
    'пустая строка' => '',
    'пробелы' => '   ',
    'не строка (массив)' => ['/profile'],
    'null' => null,
];

foreach ($rejected as $name => $value) {
    $got = SafeRedirect::path($value);
    check("отклонён: {$name}", $got === '', 'пропущено как ' . var_export($got, true));
}

echo PHP_EOL, '--- Пропускается как есть ---', PHP_EOL;

$accepted = [
    '/',
    '/profile',
    '/profile?x=1',
    '/profile?x=1&next=//evil.com',
    '/cargo/123#phone',
    '/javascript:alert(1)',
];

foreach ($accepted as $value) {
    $got = SafeRedirect::path($value);
    check("пропущен: {$value}", $got === $value, 'вернулось ' . var_export($got, true));
}

check('пробелы по краям срезаются', SafeRedirect::path("  /profile \n") === '/profile');

echo PHP_EOL, '--- Контроллеры зовут общий фильтр ---', PHP_EOL;

$controllers = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$auth = (string) file_get_contents($controllers . 'AuthController.php');
$login = (string) file_get_contents($controllers . 'LoginController.php');
$social = (string) file_get_contents($controllers . 'SocialController.php');

check('AuthController::safeRedirect() ведёт в SafeRedirect', str_contains($auth, 'return SafeRedirect::path($target);'));
check('loginRedirect() через safeRedirect()', str_contains($login, '$this->safeRedirect($request->get($param, \'\'))'));
check('своей копии фильтра в LoginController нет', !str_contains($login, "str_starts_with(\$target, '//')"));
check('своей копии фильтра в SocialController нет', !str_contains($social, 'function safeRedirect'));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
