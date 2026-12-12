<?php
/**
 * Смена почты с подтверждением.
 *
 * Новая почта из формы профиля в профиль сразу не пишется: она ждёт в
 * `pba_user_state` (адрес, sha256 токена, срок) и применяется только
 * переходом по ссылке из письма, ушедшего на новый адрес.
 *
 * - `Support\EmailChange` — правила без базы: меняет ли адрес почту, годна ли
 *   ссылка, показывать ли ожидание.
 * - Исходники: контроллер возвращает в профиль прежний адрес, снятие запроса
 *   условное (по токену), маршруты есть, токен в базе — хешем.
 *
 *   php tests/email-change.php
 */

$support = __DIR__ . '/../core/components/pbauth/src/Support/';
require $support . 'EmailChange.php';

use Boshnik\PbAuth\Support\EmailChange;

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

$now = 1_800_000_000;

echo '--- Меняет ли адрес почту ---', PHP_EOL;

check('другой адрес', EmailChange::differs('a@example.com', 'b@example.com'));
check('тот же адрес — нет', !EmailChange::differs('a@example.com', 'a@example.com'));
check('только регистр — нет', !EmailChange::differs('A@Example.com', 'a@example.com'));
check('пробелы по краям — нет', !EmailChange::differs('a@example.com', '  a@example.com '));
check('пустой ввод — нет', !EmailChange::differs('a@example.com', ''));
check('была пустая, ввели адрес', EmailChange::differs('', 'a@example.com'));

echo PHP_EOL, '--- Годна ли ссылка ---', PHP_EOL;

$row = ['user_id' => 7, 'pending_email' => 'new@example.com', 'pending_email_expires' => $now + 60];

check('свой запрос в срок', EmailChange::check($row, 7, $now) === EmailChange::VALID);
check('ровно в последнюю секунду', EmailChange::check(['pending_email_expires' => $now] + $row, 7, $now) === EmailChange::VALID);
check('срок вышел', EmailChange::check(['pending_email_expires' => $now - 1] + $row, 7, $now) === EmailChange::EXPIRED);
check('чужой запрос — недействительна', EmailChange::check($row, 8, $now) === EmailChange::INVALID);
check('не вошёл — недействительна', EmailChange::check($row, 0, $now) === EmailChange::INVALID);
check('строка не найдена', EmailChange::check(null, 7, $now) === EmailChange::INVALID);
check('адреса нет — недействительна', EmailChange::check(['pending_email' => ''] + $row, 7, $now) === EmailChange::INVALID);
check('id строкой из базы', EmailChange::check(['user_id' => '7'] + $row, 7, $now) === EmailChange::VALID);

echo PHP_EOL, '--- Что показать в профиле ---', PHP_EOL;

check('ожидание в срок', EmailChange::pending($row, $now) === ['email' => 'new@example.com', 'expires' => $now + 60]);
check('истёкшее не показываем', EmailChange::pending(['pending_email_expires' => $now - 1] + $row, $now) === null);
check('нет строки', EmailChange::pending(null, $now) === null);
check('нет адреса', EmailChange::pending(['pending_email' => null] + $row, $now) === null);

echo PHP_EOL, '--- Срок ---', PHP_EOL;

check('по умолчанию сутки', EmailChange::ttl(null) === 86400);
check('свой срок', EmailChange::ttl('3600') === 3600);
check('меньше минуты — по умолчанию', EmailChange::ttl(5) === 86400);

echo PHP_EOL, '--- Сообщение в сессии показывается один раз ---', PHP_EOL;

$_SESSION = [];
EmailChange::flash('success', 'готово');
$first = EmailChange::status(0);
$again = EmailChange::status(0);
check('первый запрос видит сообщение', ($first['message']['text'] ?? '') === 'готово');
check('из сессии убрано', !isset($_SESSION[EmailChange::FLASH]));
check('второй вызов на той же странице видит его же', $again === $first);

echo PHP_EOL, '--- Исходники ---', PHP_EOL;

$root = __DIR__ . '/../core/components/pbauth/';
$controller = file_get_contents($root . 'src/Http/Controllers/Auth/ProfileController.php');
$state = file_get_contents($root . 'src/Support/UserState.php');
$routes = file_get_contents($root . 'routes/auth.php');

check('в профиль уходит прежний адрес', strpos($controller, "\$validated['email'] = \$profile->get('email');") !== false);
check('в базе хеш токена', strpos($controller, 'Token::hash($token)') !== false);
check('снятие запроса условное — по токену', (bool)preg_match(
    "/function takeEmailChange.*?->where\('pending_email_token', \\\$tokenHash\).*?=== 1/s",
    $state
));
check('запрос забирается до записи почты', (bool)preg_match(
    "/takeEmailChange\(\\\$userId, \\\$hash\)\) \{.*?\\\$profile->set\('email'/s",
    $controller
));
check('занятость проверяется и при подтверждении', (bool)preg_match(
    "/function confirmEmailChange.*?emailTaken\(/s",
    $controller
));
check('маршрут подтверждения — под auth', (bool)preg_match(
    "/middleware\('auth'\).*?confirmEmailChange.*?\}\);/s",
    $routes
));
check('маршрут отмены — POST', strpos($routes, "Route::post('/profile/email/cancel'") !== false);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
