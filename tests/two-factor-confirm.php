<?php
/**
 * Второй фактор в профиле подтверждается паролем или кодом.
 *
 * `TwoFactorController::disable()` и `backupCodes()` требовали только текущий
 * пароль, а у заведённого соцсетью пароль случайный - его не знает никто.
 * Такой человек не мог ни выключить второй фактор, ни перевыпустить коды.
 * Теперь годится и действующий код из приложения или резервный код; выбор -
 * `Support\TwoFactorConfirm::method()`, попытки кода идут в счётчик входа.
 *
 *   php tests/two-factor-confirm.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/TwoFactorConfirm.php';

use Boshnik\PbAuth\Support\TwoFactorConfirm as C;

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

echo '--- Выбор способа ---', PHP_EOL;

check('пароль - сверяется пароль', C::method('secret', null, false) === C::PASSWORD);
check('код - сверяется код', C::method(null, '123456', false) === C::CODE);
check('пустой пароль и код - код', C::method('', '123456', false) === C::CODE);
check('оба - пароль первым', C::method('secret', '123456', false) === C::PASSWORD);
check('ничего - отказ', C::method(null, null, false) === C::NONE && C::method('', '  ', false) === C::NONE);
check('без пароля: код - сверяется код', C::method(null, 'ABCDE-FGHIJ', true) === C::CODE);
check('без пароля: присланный пароль не читается', C::method('guess', null, true) === C::NONE);
check('без пароля: пароль и код - код', C::method('guess', '123456', true) === C::CODE);
check('пароль из пробелов - всё же пароль', C::method('   ', null, false) === C::PASSWORD);

echo PHP_EOL, '--- Контроллер, правило, шаблоны ---', PHP_EOL;

$root = __DIR__ . '/../core/components/pbauth/';
$controller = (string) file_get_contents($root . 'src/Http/Controllers/Auth/TwoFactorController.php');
$defaults = (string) file_get_contents($root . 'config/defaults.php');

foreach (['disable', 'backupCodes'] as $action) {
    preg_match('~public function ' . $action . '\(.*?\n    }\n~s', $controller, $m);
    check("{$action}() подтверждает через confirmOwner()", str_contains($m[0] ?? '', '$this->confirmOwner($user, $request)'));
}

preg_match('~function confirmOwner\(.*?\n    }\n~s', $controller, $m);
$confirm = $m[0] ?? '';
check('код считается тем же счётчиком, что при входе', str_contains($confirm, 'codeAttemptAllowed($user)'));
check('верный код сбрасывает счётчик', str_contains($confirm, 'RateLimiter::clear(static::attemptsKey($user))'));
preg_match('~public function verify\(.*?\n    }\n~s', $controller, $m);
check('вход считает попытки тем же методом', str_contains($m[0] ?? '', 'codeAttemptAllowed($user)'));
check('страница знает, есть ли пароль', str_contains($controller, "'passwordless' => SocialAccounts::isPasswordless(\$user)"));

preg_match("~'two_factor_disable' => \[(.*?)\n        \],~s", $defaults, $m);
$rule = $m[1] ?? '';
check('правило: пароль необязателен', (bool) preg_match("~'password' => 'nullable\|~", $rule), $rule);
check('правило: код необязателен', (bool) preg_match("~'code' => 'nullable\|~", $rule), $rule);

$templates = [
    'компонент' => $root . 'elements/auth/chunks/form.twoFactor.tpl',
    'сайт' => __DIR__ . '/../../../App/elements/auth/chunks/form.twoFactor.tpl',
];
foreach ($templates as $label => $path) {
    if (!is_file($path)) {
        continue;
    }
    $tpl = (string) file_get_contents($path);
    check("{$label}: поле кода в обеих формах", substr_count($tpl, 'name="code"') === 3, 'ждём 3 с формой включения');
    check("{$label}: пароль только тем, у кого он есть", substr_count($tpl, '{if !$passwordless}') === 2);
    check("{$label}: пароль не обязателен в разметке", !preg_match('~name="password"[^>]*required~', $tpl));
}

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
