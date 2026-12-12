<?php
/**
 * Подпись Telegram не уходит в `raw`.
 *
 * `SocialAccounts` пишет `SocialUser::$raw` в `pba_social_accounts.properties`
 * как есть. У Telegram это поля виджета вместе с `hash` - подписью, по которой
 * вход принимается, пока `auth_date` не старше суток. Подпись проверяется и
 * отбрасывается, остальные поля сохраняются.
 *
 *   php tests/telegram-raw.php
 */

$src = __DIR__ . '/../core/components/pbauth/src/Social/';
require $src . 'SocialDriver.php';
require $src . 'SocialUser.php';
require $src . 'AbstractDriver.php';
require $src . 'Drivers/TelegramDriver.php';

use Boshnik\PbAuth\Social\Drivers\TelegramDriver;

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

function signed(array $fields, string $token): array
{
    ksort($fields);
    $pairs = [];
    foreach ($fields as $key => $value) {
        $pairs[] = $key . '=' . $value;
    }
    $fields['hash'] = hash_hmac('sha256', implode("\n", $pairs), hash('sha256', $token, true));

    return $fields;
}

$token = '123456:test-bot-token';
$driver = new TelegramDriver(['bot_name' => 'test_bot', 'bot_token' => $token]);

$fields = [
    'id' => '42',
    'first_name' => 'Иван',
    'last_name' => 'Петров',
    'username' => 'ivan',
    'photo_url' => 'https://t.me/i/userpic/320/ivan.jpg',
    'auth_date' => (string) time(),
];
$request = signed($fields, $token);
$request['state'] = 'session-state';

echo '--- Верная подпись ---', PHP_EOL;

$user = $driver->user($request, '');
check('пользователь получен', $user !== null);
check('в raw нет hash', $user !== null && !array_key_exists('hash', $user->raw), json_encode($user->raw ?? null));
foreach ($fields as $key => $value) {
    check("в raw осталось {$key}", ($user->raw[$key] ?? null) === $value);
}
check('id и имя разобраны', $user !== null && $user->id === '42' && $user->nickname === 'Иван Петров');

echo PHP_EOL, '--- Неверная подпись ---', PHP_EOL;

$forged = $request;
$forged['id'] = '43';
check('чужие данные отклонены', $driver->user($forged, '') === null);

$stale = signed(['id' => '42', 'auth_date' => (string) (time() - 86401)], $token);
check('устаревшие данные отклонены', $driver->user($stale, '') === null);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
