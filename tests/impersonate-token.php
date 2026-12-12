<?php
/**
 * Метка входа менеджера под пользователем.
 *
 * `/impersonate/{id}` открывается GET-ом, и без метки его сделала бы за
 * менеджера любая картинка на сайте: `<img src="/impersonate/5">` в
 * комментарии переключала бы открывшего страницу менеджера на чужой аккаунт.
 * Теперь страница менеджера кладёт метку в сессию, кнопка подставляет её в
 * адрес, контроллер сверяет (`Support\ImpersonateToken`).
 *
 *   php tests/impersonate-token.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/ImpersonateToken.php';

use Boshnik\PbAuth\Support\ImpersonateToken;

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

echo '--- Выдача ---', PHP_EOL;

$token = ImpersonateToken::issue();
check('метка - 64 шестнадцатеричных знака', (bool) preg_match('/^[a-f0-9]{64}$/', $token), $token);
check('лежит в сессии', ($_SESSION[ImpersonateToken::KEY] ?? null) === $token);
check('повторная выдача - та же метка', ImpersonateToken::issue() === $token);

$_SESSION[ImpersonateToken::KEY] = 'мусор';
$fresh = ImpersonateToken::issue();
check('испорченная метка в сессии заменяется', $fresh !== 'мусор' && ImpersonateToken::valid($fresh));

echo PHP_EOL, '--- Сверка ---', PHP_EOL;

$_SESSION = [ImpersonateToken::KEY => $token];

check('своя метка принимается', ImpersonateToken::verify($token));
check('без метки - отказ', !ImpersonateToken::verify(null));
check('пустая строка - отказ', !ImpersonateToken::verify(''));
check('чужая метка - отказ', !ImpersonateToken::verify(str_repeat('a', 64)));
check('метка с хвостом - отказ', !ImpersonateToken::verify($token . 'x'));
check('обрезанная метка - отказ', !ImpersonateToken::verify(substr($token, 0, 63)));
check('массив вместо строки - отказ', !ImpersonateToken::verify([$token]));

$_SESSION = [];
check('в сессии метки нет - отказ любой', !ImpersonateToken::verify($token));

$_SESSION = [ImpersonateToken::KEY => ''];
check('пустая метка в сессии не совпадает с пустой', !ImpersonateToken::verify(''));

echo PHP_EOL, '--- Проводка ---', PHP_EOL;

$root = __DIR__ . '/../';
$controller = (string) file_get_contents($root . 'core/components/pbauth/src/Http/Controllers/Auth/ImpersonateController.php');
$event = (string) file_get_contents($root . 'core/components/pbauth/src/Events/OnManagerPageBeforeRender.php');
$js = (string) file_get_contents($root . 'assets/components/pbauth/js/mgr/user.js');

check('контроллер сверяет метку', str_contains($controller, "ImpersonateToken::verify(\$request->get('token'))"));
check('контроллер пишет журнал менеджера', str_contains($controller, 'logManagerAction('));
check('страница менеджера отдаёт метку', str_contains($event, "'impersonateToken' =>"));
check('кнопка только у sudo', str_contains($event, '$this->isSudo()'));
check('кнопка открывает адрес с меткой', str_contains($js, "'?token=' + encodeURIComponent(cfg.impersonateToken)"));
// Сайт в подкаталоге: адрес от корня домена (`'/impersonate/'`) вёл мимо него.
check('адрес собирается от site_url', str_contains($js, "siteUrl() + 'impersonate/'") && str_contains($js, 'MODx.config.site_url'));
check('адреса от корня домена нет', !str_contains($js, "'/impersonate/'"));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
