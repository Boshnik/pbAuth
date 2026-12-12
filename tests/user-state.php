<?php
/**
 * Служебное состояние pbAuth - в своей таблице `pba_user_state`.
 *
 * Раньше второй фактор, закреплённая сессия и признак `social_only` жили в
 * `modx_user_attributes.extended` под ключом `pbauth`: их было видно в
 * менеджере, а сохранение давно открытой формы пользователя откатывало их.
 * Теперь их читает и пишет только `Support\UserState`; миграция переносит
 * старые данные и умеет вернуть их обратно.
 *
 * Базы здесь нет - проверяются правила, которые от неё не зависят, и то, что
 * код больше не трогает `extended`.
 *
 *   php tests/user-state.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/UserState.php';

use Boshnik\PbAuth\Support\UserState;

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

$root = __DIR__ . '/../';
$src = $root . 'core/components/pbauth/src/';

echo '--- Сессия хранится хешем ---', PHP_EOL;

$sid = 'k3j4h5g6f7d8s9a0';
$stored = UserState::hashSession($sid);
check('хеш - sha256 идентификатора', $stored === hash('sha256', $sid));
check('своя сессия совпадает', UserState::sessionMatches($stored, $sid));
check('чужая сессия не совпадает', !UserState::sessionMatches($stored, 'other'));
check('пустой хеш не совпадает ни с чем', !UserState::sessionMatches('', $sid));
check('пустая сессия не совпадает', !UserState::sessionMatches($stored, ''));
check('открытый идентификатор вместо хеша не совпадает', !UserState::sessionMatches($sid, $sid));

echo PHP_EOL, '--- Резервные коды: формат для условного UPDATE ---', PHP_EOL;

$codes = [hash('sha256', 'A'), hash('sha256', 'B')];
$encoded = UserState::encodeCodes($codes);
check('кодирование стабильно', $encoded === UserState::encodeCodes($codes));
check('совпадает с json_encode миграции', $encoded === json_encode(array_values($codes)));
check('декодирование - тот же список', UserState::decodeCodes($encoded) === $codes);
check('ключи списка не влияют', UserState::encodeCodes([5 => $codes[0], 9 => $codes[1]]) === $encoded);
check('мусор декодируется в пустой список', UserState::decodeCodes('{oops') === [] && UserState::decodeCodes(null) === []);
check('не-строки отбрасываются', UserState::decodeCodes('["a",1,null,"b"]') === ['a', 'b']);

echo PHP_EOL, '--- extended больше не трогается ---', PHP_EOL;

foreach (['Support/TwoFactor.php', 'Support/SingleSession.php', 'Social/SocialAccounts.php'] as $file) {
    $code = (string) file_get_contents($src . $file);
    check("{$file}: без extended", !preg_match("/get\\('extended'\\)|set\\('extended'/", $code));
    check("{$file}: через UserState", str_contains($code, 'UserState::'));
}

$two = (string) file_get_contents($src . 'Support/TwoFactor.php');
check('интервал TOTP - условным UPDATE', str_contains($two, 'UserState::advanceCounter('));
check('резервный код - условным UPDATE', str_contains($two, 'UserState::replaceCodes('));

$state = (string) file_get_contents($src . 'Support/UserState.php');
check('advanceCounter: только если новее записанного', str_contains($state, "->where('totp_last_counter', '<', \$counter)"));
check('replaceCodes: только если список прежний', str_contains($state, "->where('backup_codes', static::encodeCodes(\$expected))"));

$public = [
    'Boshnik\PbAuth\Support\TwoFactor' => ['state', 'isEnabled', 'enable', 'disable', 'regenerateBackupCodes', 'verify', 'backupCodesLeft'],
    'Boshnik\PbAuth\Support\SingleSession' => ['enabled', 'claim', 'exempt', 'isExempt', 'check'],
    'Boshnik\PbAuth\Social\SocialAccounts' => ['markPasswordless', 'isPasswordless', 'link', 'username'],
];
foreach ($public as $class => $methods) {
    $file = $src . str_replace(['Boshnik\PbAuth\\', '\\'], ['', '/'], $class) . '.php';
    $code = (string) file_get_contents($file);
    foreach ($methods as $method) {
        check(basename($file, '.php') . "::{$method}() на месте", (bool) preg_match('/public static function ' . $method . '\(/', $code));
    }
}

echo PHP_EOL, '--- Миграция и удаление ---', PHP_EOL;

$migration = $src . 'Database/migrations/10000000000001_create_pba_user_state_table.php';
$code = (string) file_get_contents($migration);
check('миграция pba_user_state есть', $code !== '');
check('up() переносит из extended', str_contains($code, 'function up()') && str_contains($code, 'rowsWithKey()'));
check('down() возвращает в extended и удаляет таблицу', str_contains($code, 'function down()') && str_contains($code, "->drop()"));
check('сессия переезжает хешем', str_contains($code, "hash('sha256', \$session)"));

// Валидатор удаления откатывает набор pbauth целиком (rollback --target=0),
// поэтому новая таблица уходит, если у каждой миграции есть обратный ход.
foreach (glob($src . 'Database/migrations/*.php') as $file) {
    $body = (string) file_get_contents($file);
    check('обратный ход: ' . basename($file), str_contains($body, 'function change()') || str_contains($body, 'function down()'));
}

$validator = (string) file_get_contents($root . '_build/validators/uninstall.php');
check('валидатор откатывает весь набор', str_contains($validator, "pageblocks_run_migrations(\$modx, 'pbauth', 'rollback')") && str_contains($validator, '--target=0'));

echo PHP_EOL, '--- OnUserRemove ---', PHP_EOL;

$plugins = include $root . '_build/elements/plugins.php';
check('событие прикреплено к плагину при сборке', isset($plugins['pbAuth']['events']['OnUserRemove']));
$handler = (string) file_get_contents($src . 'Events/OnUserRemove.php');
check('обработчик зовёт AccountCleanup::forget()', str_contains($handler, 'AccountCleanup::forget($id)'));
check('обработчик проверяет, что пользователь удалён', str_contains($handler, 'getCount(\modUser::class'));
$cleanup = (string) file_get_contents($src . 'Support/AccountCleanup.php');
check('чистка: привязки и строка состояния', str_contains($cleanup, 'PbaSocialAccount::query()') && str_contains($cleanup, 'UserState::forget('));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
