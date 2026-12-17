<?php
/**
 * «Не спрашивать код на этом устройстве N дней» (Support\TrustedDevices).
 *
 * Решение «пропустить шаг кода или нет» и «запомнить ли устройство» —
 * функции без MODX, они проверяются таблицей случаев: нет cookie, чужой
 * пользователь, просрочено, выключено настройкой, не разрешено обязательной
 * группе, резервный код, всё сходится. Затем таблица на подставной базе: в
 * ней хеш, а не токен, поиск по хешу, вытеснение по лимиту, чистка
 * просроченных, список, «забыть все», и что без таблицы (миграция не прошла)
 * вход не ломается. Параметры cookie. Код приложения и резервный код
 * различаются (TwoFactor::verifyMethod()). Где устройства забываются —
 * по исходникам контроллеров.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки — заглушкой Config.
 *
 *   php tests/trusted-devices.php
 */

namespace Boshnik\PbAuth\Support {
    class Config
    {
        public static array $values = [];

        public static function get(string $key, $default = null)
        {
            return array_key_exists($key, static::$values) ? static::$values[$key] : $default;
        }
    }
}

namespace {
    class UserStub
    {
        public int $id;

        public function __construct(int $id)
        {
            $this->id = $id;
        }

        public function get(string $key)
        {
            return $key === 'id' ? $this->id : null;
        }
    }

    $root = __DIR__ . '/../core/components/pbauth/';

    require __DIR__ . '/fakes/user-state-db.php';
    foreach (['Token', 'Totp', 'UserState', 'TwoFactor', 'LoginLog', 'SecurityNotice', 'TrustedDevices'] as $class) {
        require $root . "src/Support/{$class}.php";
    }

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\Token;
    use Boshnik\PbAuth\Support\Totp;
    use Boshnik\PbAuth\Support\TrustedDevices as T;
    use Boshnik\PbAuth\Support\TwoFactor;
    use Boshnik\PbAuth\Support\UserState;

    $fail = 0;

    function check(string $name, bool $ok, string $detail = ''): void
    {
        global $fail;

        $pad = str_repeat(' ', max(1, 62 - mb_strlen($name)));

        echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

        if (!$ok) {
            $fail++;
        }
    }

    $now = 1_800_000_000;
    $token = Token::generate();
    $row = ['id' => 1, 'user_id' => 7, 'token_hash' => Token::hash($token), 'expires_at' => $now + 100];

    echo '--- Пропустить ли шаг кода ---', PHP_EOL;

    check('нет cookie - спросить', T::verdict(true, true, '', null, 7, $now) === T::ASK);
    check('всё сходится - пропустить', T::verdict(true, true, $token, $row, 7, $now) === T::SKIP);
    check('чужой пользователь - спросить и погасить', T::verdict(true, true, $token, $row, 8, $now) === T::DISCARD);
    check('просрочено - спросить и погасить', T::verdict(true, true, $token, ['expires_at' => $now] + $row, 7, $now) === T::DISCARD);
    check('хеша нет в базе - спросить и погасить', T::verdict(true, true, $token, null, 7, $now) === T::DISCARD);
    check('выключено настройкой - спросить, cookie не трогать', T::verdict(false, true, $token, $row, 7, $now) === T::ASK);
    check('обязательной группе не разрешено - спросить', T::verdict(true, false, $token, $row, 7, $now) === T::ASK);
    check('без пользователя - не пропускать', T::verdict(true, true, $token, ['user_id' => 0] + $row, 0, $now) === T::DISCARD);

    echo PHP_EOL, '--- Запомнить ли устройство ---', PHP_EOL;

    check('флажок, код приложения - запомнить', T::mayTrust(true, true, true, false));
    check('резервный код - нет', !T::mayTrust(true, true, true, true));
    check('флажка нет - нет', !T::mayTrust(true, true, false, false));
    check('выключено - нет', !T::mayTrust(false, true, true, false));
    check('не разрешено - нет', !T::mayTrust(true, false, true, false));

    echo PHP_EOL, '--- Настройки ---', PHP_EOL;

    Config::$values = [];
    check('по умолчанию 30 дней, включено', T::days() === 30 && T::enabled());
    check('по умолчанию лимит 10', T::limit() === 10);
    check('обязательным разрешено по умолчанию', T::allowedFor(true) && T::allowedFor(false));
    Config::$values = ['two_factor_trust_for_required' => false];
    check('two_factor_trust_for_required = false - обязательным нет', !T::allowedFor(true) && T::allowedFor(false));
    Config::$values = ['two_factor_trust_days' => 0];
    check('0 дней - выключено', !T::enabled());
    Config::$values = ['two_factor_enabled' => false];
    check('второй фактор выключен - выключено', !T::enabled());
    Config::$values = ['two_factor_trust_cookie' => 'my;cookie=x'];
    check('имя cookie очищается', T::cookieName() === 'mycookiex');
    Config::$values = ['two_factor_trust_cookie' => ''];
    check('пустое имя - по умолчанию', T::cookieName() === T::DEFAULT_COOKIE);
    Config::$values = [];

    echo PHP_EOL, '--- Параметры cookie ---', PHP_EOL;

    $options = T::cookieOptions($now + 30 * 86400, true);
    check('HttpOnly, SameSite=Lax, путь /', $options['httponly'] === true && $options['samesite'] === 'Lax' && $options['path'] === '/');
    check('Secure на https', $options['secure'] === true && T::cookieOptions($now, false)['secure'] === false);
    check('срок = сроку доверия', $options['expires'] === $now + 30 * 86400);
    check('погасить - срок в прошлом', T::cookieOptions(0, true)['expires'] === 1);
    check('без domain: cookie только этого хоста', !array_key_exists('domain', $options));

    echo PHP_EOL, '--- Таблица ---', PHP_EOL;

    FakeDb::reset();
    $issued = T::issue(7, str_repeat('Mozilla/5.0 ', 40), '203.0.113.7', $now, $now + 86400);
    $stored = array_values(FakeDb::$tables[T::TABLE]);
    check('выдан токен вида Token', Token::wellFormed($issued));
    check('в базе хеш, а не токен', $stored[0]['token_hash'] === Token::hash($issued) && !in_array($issued, $stored[0], true));
    check('User-Agent обрезан до 255', mb_strlen($stored[0]['user_agent']) === 255);
    check('IP и сроки записаны', $stored[0]['ip'] === '203.0.113.7' && $stored[0]['created_at'] === $now && $stored[0]['last_used_at'] === $now && $stored[0]['expires_at'] === $now + 86400);
    check('поиск по токену', (T::find($issued)['user_id'] ?? null) === 7);
    check('чужой токен не находится', T::find(Token::generate()) === null);
    FakeDb::resetCounts();
    check('токен не нашего вида - без запроса', T::find('abc') === null && FakeDb::$queries['select'] === 0);
    check('без пользователя не выдаётся', T::issue(0, '', '', $now, $now + 10) === null);
    check('с прошедшим сроком не выдаётся', T::issue(7, '', '', $now, $now) === null);

    echo PHP_EOL, '--- Вытеснение по лимиту ---', PHP_EOL;

    FakeDb::reset();
    Config::$values = ['two_factor_trust_limit' => 3];
    $tokens = [];
    for ($i = 0; $i < 5; $i++) {
        $tokens[] = T::issue(7, "UA {$i}", '', $now + $i, $now + 86400);
    }
    T::issue(8, 'other', '', $now, $now + 86400);
    $mine = array_values(array_filter(FakeDb::$tables[T::TABLE], static fn($r) => $r['user_id'] === 7));
    check('у пользователя осталось 3', count($mine) === 3, (string)count($mine));
    check('вытеснены два самых старых', T::find($tokens[0]) === null && T::find($tokens[1]) === null && T::find($tokens[4]) !== null);
    check('чужие строки не тронуты', count(array_filter(FakeDb::$tables[T::TABLE], static fn($r) => $r['user_id'] === 8)) === 1);
    Config::$values = [];

    echo PHP_EOL, '--- Чистка просроченных ---', PHP_EOL;

    FakeDb::reset();
    for ($i = 0; $i < 4; $i++) {
        FakeDb::$tables[T::TABLE][$i + 1] = ['id' => $i + 1, 'user_id' => 20 + $i, 'token_hash' => "h{$i}", 'created_at' => 1, 'last_used_at' => 1, 'expires_at' => $now - 10];
    }
    FakeDb::$tables[T::TABLE][5] = ['id' => 5, 'user_id' => 30, 'token_hash' => 'live', 'created_at' => 1, 'last_used_at' => 1, 'expires_at' => $now + 10];
    check('prune с пределом удаляет не больше предела', T::prune($now, 2) === 2 && count(FakeDb::$tables[T::TABLE]) === 3);
    T::issue(7, '', '', $now, $now + 86400);
    $left = array_column(FakeDb::$tables[T::TABLE], 'token_hash');
    check('запись новой чистит просроченные всех', !in_array('h2', $left, true) && !in_array('h3', $left, true));
    check('живые не тронуты', in_array('live', $left, true) && count($left) === 2);

    echo PHP_EOL, '--- Список, отметка, «забыть все» ---', PHP_EOL;

    FakeDb::reset();
    $a = T::issue(7, 'A', '', $now, $now + 86400);
    $b = T::issue(7, 'B', '', $now + 1, $now + 86400);
    T::issue(9, 'D', '', $now, $now + 86400);
    FakeDb::$tables[T::TABLE][10] = ['id' => 10, 'user_id' => 7, 'token_hash' => 'old', 'user_agent' => 'C', 'ip' => '', 'created_at' => 1, 'last_used_at' => 1, 'expires_at' => $now - 1];
    T::touch((int)T::find($a)['id'], $now + 50);
    $list = T::listFor(7, $now);
    check('в списке только действующие свои', count($list) === 2);
    check('недавно использованные сверху', $list[0]['user_agent'] === 'A' && $list[1]['user_agent'] === 'B');
    check('touch обновил время', $list[0]['last_used_at'] === $now + 50);
    check('forgetAll - сколько было своих', T::forgetAll(7) === 3);
    check('чужие остались', count(FakeDb::$tables[T::TABLE]) === 1 && T::listFor(9, $now) !== []);

    echo PHP_EOL, '--- Узнать устройство при входе ---', PHP_EOL;

    FakeDb::reset();
    Config::$values = [];
    $good = T::issue(7, 'A', '', time(), time() + 86400);
    $cookie = T::cookieName();

    $_COOKIE = [$cookie => $good];
    check('своё действующее - узнано', (T::recognize(7, false)['user_id'] ?? null) === 7);
    check('и cookie на месте', ($_COOKIE[$cookie] ?? '') === $good);

    $_COOKIE = [$cookie => $good];
    check('чужой пользователь - не узнано', T::recognize(8, false) === null);
    check('cookie погашен', !isset($_COOKIE[$cookie]));

    $expired = T::issue(7, 'A', '', time(), time() + 86400);
    FakeDb::$tables[T::TABLE][array_key_last(FakeDb::$tables[T::TABLE])]['expires_at'] = time() - 1;
    $_COOKIE = [$cookie => $expired];
    check('просроченное - не узнано, cookie погашен', T::recognize(7, false) === null && !isset($_COOKIE[$cookie]));

    $_COOKIE = [$cookie => Token::generate()];
    check('забытое (хеша нет) - не узнано, cookie погашен', T::recognize(7, false) === null && !isset($_COOKIE[$cookie]));

    $_COOKIE = [];
    FakeDb::resetCounts();
    check('нет cookie - не узнано, без запроса', T::recognize(7, false) === null && FakeDb::$queries['select'] === 0);

    Config::$values = ['two_factor_trust_days' => 0];
    $_COOKIE = [$cookie => $good];
    FakeDb::resetCounts();
    check('выключено - cookie не читается и не гасится', T::recognize(7, false) === null && FakeDb::$queries['select'] === 0 && isset($_COOKIE[$cookie]));

    Config::$values = ['two_factor_trust_for_required' => false];
    FakeDb::resetCounts();
    check('обязательному не разрешено - без запроса', T::recognize(7, true) === null && FakeDb::$queries['select'] === 0);
    check('а обычному с тем же cookie - узнано', T::recognize(7, false) !== null);
    Config::$values = [];

    echo PHP_EOL, '--- Без таблицы вход не ломается ---', PHP_EOL;

    FakeDb::reset();
    FakeDb::$missing = [T::TABLE];
    $_COOKIE = [$cookie => $good];
    check('recognize - спросить код', T::recognize(7, false) === null);
    check('issue - null, без исключения', T::issue(7, '', '', $now, $now + 10) === null);
    check('trust - false', T::trust(7) === false);
    check('listFor - пусто', T::listFor(7) === []);
    check('forgetAll - 0', T::forgetAll(7) === 0);
    T::touch(1);
    check('touch - молча', true);
    FakeDb::$missing = [];

    echo PHP_EOL, '--- Код приложения и резервный код различаются ---', PHP_EOL;

    FakeDb::reset();
    UserState::flush();
    $secret = Totp::generateSecret();
    $codes = ['ABCDE-FGHJK', 'KLMNP-QRSTU'];
    UserState::saveTotp(7, TwoFactor::enabledState($secret, $codes, 0, $now));
    $user = new UserStub(7);
    $code = Totp::codeAt($secret, Totp::counter());
    check('код приложения - BY_APP', TwoFactor::verifyMethod($user, $code) === TwoFactor::BY_APP);
    check('тот же код второй раз - null', TwoFactor::verifyMethod($user, $code) === null);
    check('резервный - BY_BACKUP', TwoFactor::verifyMethod($user, $codes[0]) === TwoFactor::BY_BACKUP);
    check('резервный второй раз - null', TwoFactor::verifyMethod($user, $codes[0]) === null);
    check('verify() по-прежнему bool', TwoFactor::verify($user, $codes[1]) === true && TwoFactor::verify($user, '000000') === false);

    echo PHP_EOL, '--- Поставка ---', PHP_EOL;

    require $root . 'src/Events/Dispatcher.php';
    $defaults = require $root . 'config/defaults.php';
    check('настройки по умолчанию', $defaults['two_factor_trust_days'] === 30 && $defaults['two_factor_trust_limit'] === 10
        && $defaults['two_factor_trust_for_required'] === true && $defaults['two_factor_trust_cookie'] === T::DEFAULT_COOKIE);
    check('письма о доверенных устройствах включены', $defaults['notifications']['trusted_device_added'] === true && $defaults['notifications']['trusted_devices_forgotten'] === true);

    $migration = (string)file_get_contents($root . 'src/Database/migrations/10000000000005_create_pba_trusted_devices_table.php');
    foreach (["'user_id'", "'token_hash', 'string', ['limit' => 64", "'user_agent', 'string', ['limit' => 255", "'ip', 'string', ['limit' => 45", "'created_at'", "'last_used_at'", "'expires_at'"] as $column) {
        check("миграция: {$column}", str_contains($migration, "->addColumn({$column}"));
    }
    check('миграция: token_hash уникальный', str_contains($migration, "addIndex(['token_hash'], ['name' => 'token_hash', 'unique' => true])"));
    check('миграция: индексы user_id и expires_at', str_contains($migration, "addIndex(['user_id']") && str_contains($migration, "addIndex(['expires_at']"));
    check('миграция: down() удаляет таблицу', str_contains($migration, "table('pba_trusted_devices')->drop()"));

    $source = static fn(string $file): string => (string)file_get_contents($root . $file);
    $method = static function (string $code, string $name): string {
        return preg_match('~function ' . $name . '\(.*?\n    \}~s', $code, $m) ? $m[0] : '';
    };
    $twoFactor = $source('src/Http/Controllers/Auth/TwoFactorController.php');
    $auth = $source('src/Http/Controllers/Auth/AuthController.php');
    $security = $source('src/Http/Controllers/Auth/SecurityController.php');

    check('забываются при выключении', str_contains($method($twoFactor, 'disable'), 'dropTrustedDevices'));
    check('забываются при включении', str_contains($method($twoFactor, 'enable'), 'dropTrustedDevices'));
    check('не забываются при перевыпуске кодов', !str_contains($method($twoFactor, 'backupCodes'), 'dropTrustedDevices'));
    check('забываются при смене и сбросе пароля', str_contains($method($auth, 'closeOtherSessions'), 'dropTrustedDevices'));
    check('смена пароля зовёт closeOtherSessions', str_contains($source('src/Http/Controllers/Auth/ChangePasswordController.php'), 'closeOtherSessions'));
    check('сброс пароля зовёт closeOtherSessions до шага кода', preg_match('~closeOtherSessions.*requiresTwoFactor~s', $source('src/Http/Controllers/Auth/ResetPasswordController.php')) === 1);
    check('забываются при «выйти на всех устройствах»', str_contains($method($security, 'logoutEverywhere'), 'dropTrustedDevices'));
    check('кнопка «забыть все» пишет журнал, шлёт событие и письмо', str_contains($method($security, 'forgetDevices'), 'TRUSTED_DEVICES_FORGOTTEN') && substr_count($method($security, 'forgetDevices'), 'TRUSTED_DEVICES_FORGOTTEN') === 3);
    check('забываются при удалении пользователя', str_contains($source('src/Support/AccountCleanup.php'), 'TrustedDevices::forgetAll($userId)'));
    check('маршрут «забыть все» - POST под auth', preg_match("~middleware\('auth'\).*Route::post\('/profile/security/trusted-devices/forget'.*->name\('forgetTrustedDevices'\)~s", $source('routes/auth.php')) === 1);
    check('шаг кода: резервный код в mayTrust', str_contains($method($twoFactor, 'trustDevice'), 'TwoFactor::BY_BACKUP'));
    check('вход с устройства пишется своим способом', str_contains($method($auth, 'recordLogin'), 'METHOD_TRUSTED_DEVICE'));

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
