<?php
/**
 * Вход со вторым фактором идёт мимо процессора MODX - и должен решать так же.
 *
 * `LoginController::startTwoFactorChallenge()` и `TwoFactorController::verify()`
 * открывают сессию сами, и по пути терялись «запомнить меня», настройки
 * пользователя `allowed_ip` / `allowed_days` и события `OnBeforeWebLogin` /
 * `OnWebLogin`. Решения процессора вынесены в `Support\WebLogin`, здесь они
 * сверяются с `Security/Login.php`; ниже - текстом, что контроллеры их зовут.
 *
 *   php tests/web-login.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/WebLogin.php';

use Boshnik\PbAuth\Support\WebLogin;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 60 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Ответ OnBeforeWebLogin ---', PHP_EOL;

check('нет обработчиков - вход разрешён', WebLogin::denial(null) === null && WebLogin::denial([]) === null);
check('все ответили true - разрешён', WebLogin::denial([true, true]) === null);
check('текст - отказ с этим текстом', WebLogin::denial([true, 'Закрыто']) === 'Закрыто');
check('false не останавливает вход', WebLogin::denial([false]) === null);
check('пустая строка и null не останавливают', WebLogin::denial(['']) === null && WebLogin::denial([null]) === null);
check('решает первый не-true, как процессор', WebLogin::denial(['', 'Закрыто']) === null);
check('число - отказ', WebLogin::denial([1]) === '1');
check('массив - отказ без текста', WebLogin::denial([['x']]) === '');
check('ключи ответа не важны', WebLogin::denial(['plugin' => 'Нет']) === 'Нет');

echo PHP_EOL, '--- Настройки пользователя ---', PHP_EOL;

check('без настроек - разрешён', WebLogin::settingsDenial([], '1.2.3.4', 1) === null);
check('IP в списке - разрешён', WebLogin::settingsDenial([['allowed_ip', '10.0.0.1, 1.2.3.4']], '1.2.3.4', 1) === null);
check('IP не в списке - login_blocked_ip', WebLogin::settingsDenial([['allowed_ip', '10.0.0.1']], '1.2.3.4', 1) === 'login_blocked_ip');
check('IP сравнивается целиком, не подстрокой', WebLogin::settingsDenial([['allowed_ip', '1.2.3.45']], '1.2.3.4', 1) === 'login_blocked_ip');
// Процессор: getdate()['wday'] + 1, то есть воскресенье - 1, суббота - 7.
check('понедельник (wday 1) в «2» - разрешён', WebLogin::settingsDenial([['allowed_days', '2,3,4,5,6']], '', 1) === null);
check('воскресенье (wday 0) не в «2-6» - login_blocked_time', WebLogin::settingsDenial([['allowed_days', '2,3,4,5,6']], '', 0) === 'login_blocked_time');
check('суббота (wday 6) - день 7', WebLogin::settingsDenial([['allowed_days', '7']], '', 6) === null);
check('прочие настройки не мешают', WebLogin::settingsDenial([['manager_language', 'ru']], '', 0) === null);
check(
    'первая запрещающая решает',
    WebLogin::settingsDenial([['allowed_days', '1'], ['allowed_ip', '9.9.9.9']], '1.2.3.4', 3) === 'login_blocked_time'
);

echo PHP_EOL, '--- Срок cookie ---', PHP_EOL;

check('с «запомнить меня» - lifetime', WebLogin::cookieLifetime(true, 604800) === 604800);
check('без него - до закрытия браузера', WebLogin::cookieLifetime(false, 604800) === 0);

echo PHP_EOL, '--- Контроллеры ---', PHP_EOL;

$src = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$login = (string) file_get_contents($src . 'LoginController.php');
$auth = (string) file_get_contents($src . 'AuthController.php');
$twoFactor = (string) file_get_contents($src . 'TwoFactorController.php');
$social = (string) file_get_contents($src . 'SocialController.php');
$impersonate = (string) file_get_contents($src . 'ImpersonateController.php');

preg_match('~function startTwoFactorChallenge.*?\n    }\n~s', $login, $m);
$challenge = $m[0] ?? '';
$order = [];
foreach (['beforeWebLogin(', 'checkIsBlocked(', 'userSettingsDenial(', 'passwordMatches(', 'beginTwoFactor('] as $call) {
    $order[$call] = strpos($challenge, $call);
}
check('шаг пароля зовёт все проверки процессора', !in_array(false, $order, true), json_encode($order));
$positions = array_values($order);
$sorted = $positions;
sort($sorted);
check('и в его порядке', $positions === $sorted, json_encode($order));
check('«запомнить меня» уходит в ожидание кода', (bool) preg_match('~beginTwoFactor\([^;]*\$attributes\)~', $challenge));

check('после кода - сессия с атрибутами', (bool) preg_match('~authenticate\(\$user, \$attributes\)~', $twoFactor));
check('после кода - OnWebLogin', str_contains($twoFactor, 'fireWebLogin($user, $attributes)'));
check('authenticate() выставляет срок cookie', str_contains($auth, ".session.cookie.lifetime'] = \$lifetime"));
check('подтверждение почты - OnWebLogin', (bool) preg_match('~function confirmVerifyEmail.*?fireWebLogin\(\$user, \$attributes\).*?\n    }\n~s', $auth));
check('соцсеть - OnWebLogin', (bool) preg_match('~function signIn.*?fireWebLogin\(\$user, \$attributes\).*?\n    }\n~s', $social));
check('вход менеджера под пользователем - без OnWebLogin', !str_contains($impersonate, 'fireWebLogin') && !str_contains($impersonate, 'OnWebLogin'));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
