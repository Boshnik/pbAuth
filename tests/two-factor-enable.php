<?php
/**
 * Код, которым включили второй фактор, второй раз не годится.
 *
 * `TwoFactor::enable()` писал `last_counter = 0`, и тот же шестизначный код,
 * только что введённый для включения, ещё полминуты открывал вход. Теперь
 * интервал, который вернул `Totp::verify()`, записывается как использованный
 * (`TwoFactor::enabledState()`), а вход принимает только интервал позже
 * (`TwoFactor::counterFresh()`).
 *
 *   php tests/two-factor-enable.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/Totp.php';
require __DIR__ . '/../core/components/pbauth/src/Support/TwoFactor.php';

use Boshnik\PbAuth\Support\Totp;
use Boshnik\PbAuth\Support\TwoFactor;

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

$secret = Totp::generateSecret();
$now = 1_800_000_000;
$code = Totp::codeAt($secret, Totp::counter($now));
$counter = Totp::verify($secret, $code, 1, $now);

echo '--- Включение ---', PHP_EOL;

check('код включения подошёл', $counter === Totp::counter($now));

$state = TwoFactor::enabledState($secret, ['AAAAA-BBBBB', 'CCCCC-DDDDD'], (int)$counter, $now);
check('интервал кода записан как использованный', $state['last_counter'] === $counter);
check('проверка включена с этим секретом', $state['enabled'] === true && $state['secret'] === $secret);
check('время подтверждения - переданное', $state['confirmed_at'] === $now);
check('резервные коды - хешами, не открытым текстом', count($state['backup']) === 2 && !in_array('AAAAA-BBBBB', $state['backup'], true) && strlen($state['backup'][0]) === 64);
check('отрицательный интервал не пишется', TwoFactor::enabledState($secret, [], -5, $now)['last_counter'] === 0);

echo PHP_EOL, '--- Вход сразу после включения ---', PHP_EOL;

$again = Totp::verify($secret, $code, 1, $now + 5);
check('тот же код снова совпадает с интервалом', $again === $counter);
check('но этот интервал уже использован', !TwoFactor::counterFresh((int)$again, $state));
check('интервал раньше - тоже нет', !TwoFactor::counterFresh((int)$counter - 1, $state));
check('следующий интервал - да', TwoFactor::counterFresh((int)$counter + 1, $state));
check('без записи (старое состояние) любой интервал свежий', TwoFactor::counterFresh((int)$counter, ['last_counter' => 0]));

echo PHP_EOL, '--- Код ---', PHP_EOL;

$root = __DIR__ . '/../core/components/pbauth/src/';
$controller = (string) file_get_contents($root . 'Http/Controllers/Auth/TwoFactorController.php');
$twoFactor = (string) file_get_contents($root . 'Support/TwoFactor.php');
check('контроллер передаёт интервал в enable()', (bool) preg_match('~TwoFactor::enable\([^;]*\$counter\);~', $controller));
check("enable() не пишет 'last_counter' => 0", !str_contains($twoFactor, "'last_counter' => 0"));
check('verify() решает через counterFresh()', str_contains($twoFactor, 'static::counterFresh($counter, $state)'));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
