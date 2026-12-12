<?php
/**
 * Предзахват аккаунта: что можно удалить и что сбросить.
 *
 * Сценарий: атакующий регистрируется на чужую почту и не подтверждает.
 * Настоящий владелец позже приходит через соцсеть или регистрируется сам - и
 * не должен получить аккаунт с паролем атакующего.
 *
 * - `Support\StaleRegistration::removable()` - неподтверждённый аккаунт с
 *   истёкшим `verify_expires` удаляется регистрацией формой на тот же логин
 *   или почту. Аккаунты без `verify_expires` (перенесённые, заведённые
 *   менеджером, старые) не удаляются никогда.
 * - `SocialController::confirmEmail()` перед активацией меняет пароль на
 *   случайный, помечает аккаунт беспарольным, выключает второй фактор и
 *   снимает привязки других сетей.
 *
 *   php tests/stale-registration.php
 */

$support = __DIR__ . '/../core/components/pbauth/src/Support/';
require $support . 'VerifyToken.php';
require $support . 'StaleRegistration.php';

use Boshnik\PbAuth\Support\StaleRegistration;
use Boshnik\PbAuth\Support\VerifyToken;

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

echo '--- Удаляется ---', PHP_EOL;

check('неактивен, срок вышел (строкой)', StaleRegistration::removable(false, VerifyToken::remoteData($now - 1), $now));
check('неактивен, срок вышел (массивом)', StaleRegistration::removable(false, ['verify_expires' => $now - 3600], $now));

echo PHP_EOL, '--- Не удаляется никогда ---', PHP_EOL;

$kept = [
    'срок ещё идёт' => [false, VerifyToken::remoteData($now + 1), false],
    'срок ровно сейчас' => [false, VerifyToken::remoteData($now), false],
    'активный, срок вышел' => [true, VerifyToken::remoteData($now - 1), false],
    'перенесённый: remote_data null' => [false, null, false],
    'перенесённый: remote_data ""' => [false, '', false],
    'старый токен pbAuth без срока' => [false, [], false],
    'ждёт сброса пароля (expires)' => [false, json_encode(['expires' => $now - 1]), false],
    'чужие данные в remote_data' => [false, ['source' => 'import'], false],
    'verify_expires = 0' => [false, ['verify_expires' => 0], false],
    'суперпользователь со сроком' => [false, VerifyToken::remoteData($now - 1), true],
];

foreach ($kept as $name => [$active, $data, $sudo]) {
    check($name, !StaleRegistration::removable($active, $data, $now, $sudo));
}

echo PHP_EOL, '--- Проводка ---', PHP_EOL;

$controllers = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$register = (string) file_get_contents($controllers . 'RegisterController.php');
$social = (string) file_get_contents($controllers . 'SocialController.php');

$release = strpos($register, '$this->releaseStaleRegistrations(');
$validate = strpos($register, "\$request->validate(Config::rules('register'))");
check('регистрация освобождает до валидации', $release !== false && $validate !== false && $release < $validate);
check('удаляет только по StaleRegistration::removable()', str_contains($register, 'StaleRegistration::removable('));
check('вместе с привязками соцсетей', str_contains($register, 'AccountCleanup::forget('));

$confirm = substr($social, (int) strpos($social, 'protected function confirmEmail('));
$confirm = substr($confirm, 0, (int) strpos($confirm, 'protected function storeAvatar('));
check('соцсеть: пароль меняется на случайный', str_contains($confirm, "\$user->set('password', bin2hex(random_bytes(16)))"));
check('соцсеть: аккаунт помечен беспарольным', str_contains($confirm, 'SocialAccounts::markPasswordless($user)'));
check('соцсеть: второй фактор выключен', str_contains($confirm, 'TwoFactor::disable($user)'));
check('соцсеть: сброс до активации', strpos($confirm, "set('password'") < strpos($confirm, '->save()'));

$resend = (string) file_get_contents($controllers . 'ResendVerificationController.php');
check('повторная отправка продлевает срок', str_contains($resend, '$this->issueVerifyToken($user)'));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
