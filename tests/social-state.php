<?php
/**
 * Метка состояния у Telegram.
 *
 * Telegram приходит GET-запросом на `/auth/telegram/callback`, и раньше метку
 * у него не проверяли вовсе: подпись данных доказывает, что их выдал Telegram,
 * но не то, что их принёс владелец браузера. Чужие подписанные данные, открытые
 * по ссылке у вошедшей жертвы, привязывали чужой Telegram к её аккаунту.
 *
 * Теперь метку выдаёт страница с виджетом (`SocialState::issue()` в адресе
 * `data-auth-url`), а `callback()` её сверяет. Метка не одноразовая: две
 * вкладки со страницей входа должны работать обе.
 *
 *   php tests/social-state.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/SocialState.php';

use Boshnik\PbAuth\Support\SocialState;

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

$_SESSION = [];
$now = time();

echo '--- Сверка ---', PHP_EOL;

$state = SocialState::issue();

check('метка выдана', is_string($state) && strlen($state) === 32);
check('метка лежит в сессии своим ключом', ($_SESSION[SocialState::KEY]['state'] ?? '') === $state);
check('своя метка принимается', SocialState::verify($state));
check('метка не одноразовая', SocialState::verify($state));
check('вторая вкладка получает ту же метку', SocialState::issue() === $state);
check('первая вкладка после этого работает', SocialState::verify($state));
check('чужая метка отклоняется', !SocialState::verify(str_repeat('a', 32)));
check('пустая метка отклоняется', !SocialState::verify(''));
check('отсутствующая метка отклоняется', !SocialState::verify(null));
check('массив вместо метки отклоняется', !SocialState::verify([$state]));

$stored = ['state' => $state, 'expires' => $now - 1];
check('просроченная метка отклоняется', !SocialState::matches($stored, $state, $now));
check('метка без сессии отклоняется', !SocialState::matches(null, $state, $now));
check('пустая метка в сессии не совпадает с пустой', !SocialState::matches(['state' => '', 'expires' => $now + 60], '', $now));

$_SESSION[SocialState::KEY] = $stored;
check('просроченная заменяется новой', SocialState::issue() !== $state);

echo PHP_EOL, '--- Метка доходит до виджета и до проверки ---', PHP_EOL;

$root = __DIR__ . '/../core/components/pbauth/src/';
$auth = (string) file_get_contents($root . 'Http/Controllers/Auth/AuthController.php');
$social = (string) file_get_contents($root . 'Http/Controllers/Auth/SocialController.php');
$telegram = (string) file_get_contents($root . 'Social/Drivers/TelegramDriver.php');

check('адрес callback для виджета несёт метку', str_contains($auth, "\$callback .= '?state=' . SocialState::issue();"));
check('callback сверяет метку у провайдера без перенаправления', str_contains($social, "SocialState::verify(\$params['state'] ?? null)"));
check('метка исключена из подписи Telegram', (bool) preg_match("/unset\\([^)]*\\\$fields\\['state'\\]/", $telegram));

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
