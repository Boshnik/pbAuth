<?php
/**
 * Привязка соцсети к удалённому пользователю чинится сама.
 *
 * `OnUserRemove` чистит привязки, но строки, осиротевшие раньше, остались, а
 * событие у плагина может быть не прикреплено. `SocialController::resolve()`
 * на такой привязке отвечал `auth.social_failed` - навсегда: ни войти этой
 * сетью, ни завести аккаунт заново. Теперь `findLiveAccount()` удаляет её, и
 * вход идёт так, будто привязки не было.
 *
 * Без базы контроллер не поднять, поэтому проверки текстовые.
 *
 *   php tests/social-orphan.php
 */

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

$src = (string) file_get_contents(__DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/SocialController.php');

preg_match('~protected function resolve\(.*?\n    }\n~s', $src, $m);
$resolve = $m[0] ?? '';
preg_match('~protected function findLiveAccount\(.*?\n    }\n~s', $src, $m);
$live = $m[0] ?? '';

check('resolve() ищет привязку через findLiveAccount()', str_contains($resolve, '$this->findLiveAccount($provider, $socialUser->id)'));
check('resolve() не берёт привязку в обход', !str_contains($resolve, 'PbaSocialAccount::findAccount('));
check('живой пользователь проверяется по user_id привязки', str_contains($live, "['id' => (int)\$account->user_id]"));
check('осиротевшая привязка удаляется', str_contains($live, '$account->delete();'));
check('и дальше её как будто нет', (bool) preg_match('~\$account->delete\(\);\s*\n\s*return null;~', $live));
check('удаление попадает в лог', str_contains($live, '->log('));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
