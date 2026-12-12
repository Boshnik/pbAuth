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
 * Базы здесь нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), которая заодно считает запросы. Так
 * проверяется, что строка читается один раз за запрос, а любая запись это
 * прочитанное забывает.
 *
 *   php tests/user-state.php
 */

require __DIR__ . '/fakes/user-state-db.php';
require __DIR__ . '/../core/components/pbauth/src/Support/UserState.php';
require __DIR__ . '/../core/components/pbauth/src/Support/Totp.php';
require __DIR__ . '/../core/components/pbauth/src/Support/TwoFactor.php';

use Boshnik\PbAuth\Support\Totp;
use Boshnik\PbAuth\Support\TwoFactor;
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

echo PHP_EOL, '--- Одно чтение строки за запрос ---', PHP_EOL;

FakeDb::reset();
UserState::flush();
$table = UserState::TABLE;
$selects = static fn(): int => FakeDb::$queries['select'];

check('строки нет - null', UserState::row(7) === null);
check('нет строки - тоже запомнено', UserState::row(7) === null && $selects() === 1, 'select: ' . $selects());
check('несуществующий id в базу не ходит', UserState::row(0) === null && $selects() === 1);

UserState::claimSession(7, 'sid-1');
check('после записи читается новое', UserState::sessionMatches(UserState::sessionHash(7), 'sid-1'));
FakeDb::resetCounts();
UserState::sessionHash(7);
UserState::totp(7);
UserState::socialOnly(7);
UserState::row(7);
check('четыре чтения - один запрос', $selects() === 0, 'select: ' . $selects());

FakeDb::$tables[$table][7]['session_hash'] = UserState::hashSession('sid-2');
check('чужая запись мимо класса не видна до flush()', UserState::sessionMatches(UserState::sessionHash(7), 'sid-1'));
UserState::flush(7);
check('flush(id) - читается из базы', UserState::sessionMatches(UserState::sessionHash(7), 'sid-2') && $selects() === 1);
UserState::row(8);
FakeDb::resetCounts();
UserState::flush();
UserState::row(7);
UserState::row(8);
check('flush() - забыты все', $selects() === 2, 'select: ' . $selects());

echo PHP_EOL, '--- Каждая запись забывает прочитанное ---', PHP_EOL;

$secret = Totp::generateSecret();
$codes = [hash('sha256', 'A'), hash('sha256', 'B')];

UserState::row(7);
UserState::saveTotp(7, ['secret' => $secret, 'enabled' => true, 'confirmed_at' => 100, 'last_counter' => 5, 'backup' => $codes]);
check('saveTotp', (UserState::totp(7)['last_counter'] ?? null) === 5);

check('advanceCounter: новее - принят', UserState::advanceCounter(7, 6));
check('advanceCounter: читается новый интервал', UserState::totp(7)['last_counter'] === 6);
FakeDb::$tables[$table][7]['totp_last_counter'] = 9;
check('advanceCounter: не новее - отказ', !UserState::advanceCounter(7, 8));
check('advanceCounter: отказ тоже забывает прочитанное', UserState::totp(7)['last_counter'] === 9);

check('replaceCodes: список прежний - заменён', UserState::replaceCodes(7, $codes, [$codes[1]]));
check('replaceCodes: читается новый список', UserState::totp(7)['backup'] === [$codes[1]]);
check('replaceCodes: список устарел - отказ', !UserState::replaceCodes(7, $codes, []));
check('resetCodes: новый список', UserState::resetCodes(7, $codes) && UserState::totp(7)['backup'] === $codes);

UserState::sessionHash(7);
UserState::claimSession(7, 'sid-3');
check('claimSession', UserState::sessionMatches(UserState::sessionHash(7), 'sid-3'));

UserState::setSocialOnly(7, true);
check('setSocialOnly(true)', UserState::socialOnly(7));
UserState::setSocialOnly(7, false);
check('setSocialOnly(false)', !UserState::socialOnly(7));

UserState::requestEmailChange(7, 'new@example.com', 'hash-1', 2000);
check('requestEmailChange', (UserState::row(7)['pending_email'] ?? '') === 'new@example.com');
UserState::cancelEmailChange(7);
check('cancelEmailChange', UserState::row(7)['pending_email'] === null);
UserState::requestEmailChange(7, 'new@example.com', 'hash-2', 2000);
UserState::row(7);
check('takeEmailChange: свой токен - забран', UserState::takeEmailChange(7, 'hash-2'));
check('takeEmailChange: читается без запроса', UserState::row(7)['pending_email_token'] === null);
check('takeEmailChange: второй раз - отказ', !UserState::takeEmailChange(7, 'hash-2'));

UserState::saveTotp(7, null);
check('saveTotp(null): секрет забыт', UserState::totp(7) === []);

UserState::row(7);
UserState::forget(7);
check('forget: строки нет', UserState::row(7) === null);

echo PHP_EOL, '--- Без строки строку не заводим ---', PHP_EOL;

UserState::row(9);
UserState::saveTotp(9, null);
UserState::setSocialOnly(9, false);
UserState::cancelEmailChange(9);
check('выключить нечего - строки нет', !isset(FakeDb::$tables[$table][9]) && UserState::row(9) === null);
(new FakeQuery($table))->insertOrIgnore(['user_id' => 9, 'social_only' => 1]);
UserState::setSocialOnly(9, false);
check('строка появилась в другом процессе - запись дошла', UserState::row(9)['social_only'] === 0);
UserState::forget(9);

echo PHP_EOL, '--- Код принимает UPDATE, а не запомненное ---', PHP_EOL;

$user = new class {
    public function get($key)
    {
        return $key === 'id' ? 11 : null;
    }
};
$now = time();
UserState::saveTotp(11, ['secret' => $secret, 'enabled' => true, 'confirmed_at' => $now, 'last_counter' => 0, 'backup' => []]);
$backup = TwoFactor::regenerateBackupCodes($user, 2);
check('перевыпуск кодов', count($backup) === 2 && TwoFactor::backupCodesLeft($user) === 2);

$code = Totp::codeAt($secret, Totp::counter());
check('код подошёл', TwoFactor::isEnabled($user) && TwoFactor::verify($user, $code));
check('тот же код второй раз - нет', !TwoFactor::verify($user, $code));

FakeDb::$tables[$table][11]['totp_last_counter'] = 0;
UserState::flush(11);
TwoFactor::isEnabled($user);
FakeDb::$tables[$table][11]['totp_last_counter'] = Totp::counter() + 1;
check('интервал занял другой запрос после чтения - нет', !TwoFactor::verify($user, $code));

TwoFactor::backupCodesLeft($user);
check('резервный код подошёл', TwoFactor::verify($user, $backup[0]) && TwoFactor::backupCodesLeft($user) === 1);
check('тот же резервный код второй раз - нет', !TwoFactor::verify($user, $backup[0]));

TwoFactor::backupCodesLeft($user);
FakeDb::$tables[$table][11]['backup_codes'] = UserState::encodeCodes([]);
check('резервный код потрачен другим запросом после чтения - нет', !TwoFactor::verify($user, $backup[1]));

$stale = UserState::totp(11);
FakeDb::$tables[$table][11]['totp_last_counter'] = 777;
TwoFactor::regenerateBackupCodes($user, 2);
check('перевыпуск не возвращает старый интервал', FakeDb::$tables[$table][11]['totp_last_counter'] === 777 && $stale['last_counter'] !== 777);

TwoFactor::isEnabled($user);
FakeDb::$tables[$table][11]['totp_secret'] = null;
check('перевыпуск после выключения в другом запросе - пусто', TwoFactor::regenerateBackupCodes($user, 2) === []);
check('и проверку не включил обратно', FakeDb::$tables[$table][11]['totp_secret'] === null);

echo PHP_EOL, '--- Пишущие методы забывают прочитанное ---', PHP_EOL;

$state = (string) file_get_contents($src . 'Support/UserState.php');
preg_match_all('/function (\w+)\([^)]*\)[^{]*\{(.*?)\n    \}/s', $state, $methods, PREG_SET_ORDER);
$writers = 0;
foreach ($methods as [, $name, $body]) {
    $writes = preg_match('/->(update|delete|insertOrIgnore)\(|static::(update|updateExisting)\(/', $body);
    if (!$writes) {
        continue;
    }
    $writers++;
    check("{$name}(): пишет - забывает", str_contains($body, 'static::flush(') || preg_match('/static::(update|updateExisting)\(/', $body) === 1);
}
check('пишущих методов нашлось', $writers >= 11, (string)$writers);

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
