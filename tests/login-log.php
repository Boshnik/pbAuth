<?php
/**
 * Журнал входов `pba_login_log`: что пишется, как обрезается присланное
 * клиентом и как чистится по сроку.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки - заглушкой Config.
 *
 *   php tests/login-log.php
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
    require __DIR__ . '/fakes/user-state-db.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/LoginLog.php';

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\LoginLog;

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

    $table = LoginLog::TABLE;
    $rows = static fn(): array => array_values(FakeDb::$tables[$table] ?? []);

    echo '--- Обрезка присланного клиентом ---', PHP_EOL;

    $long = str_repeat('Mozilla/5.0 ', 100);
    check('User-Agent - не длиннее 255 знаков', mb_strlen(LoginLog::clip($long, 255)) === 255);
    check('короткий User-Agent не меняется', LoginLog::clip('Firefox/133.0', 255) === 'Firefox/133.0');
    check('управляющие символы вычищены', LoginLog::clip("Chrome\r\nX-Evil: 1\0", 255) === 'Chrome X-Evil: 1');
    $cyr = str_repeat('я', 300);
    check('режется по знакам, а не байтам', LoginLog::clip($cyr, 255) === str_repeat('я', 255));
    check('битый UTF-8 не уезжает в базу', mb_check_encoding(LoginLog::clip("ab\xC3\x28cd", 255), 'UTF-8'));

    check('IPv4 сохраняется', LoginLog::cleanIp('203.0.113.7') === '203.0.113.7');
    check('IPv6 сохраняется', LoginLog::cleanIp('2001:db8::1') === '2001:db8::1');
    $v6 = '0000:0000:0000:0000:0000:ffff:192.168.100.228';
    check('самый длинный IPv6 (45 знаков) влезает', strlen($v6) === 45 && LoginLog::cleanIp($v6) === $v6);
    check('мусор вместо IP - пусто', LoginLog::cleanIp('<script>') === '');
    check('список через запятую - пусто', LoginLog::cleanIp('1.1.1.1, 2.2.2.2') === '');
    check('пустой IP - пусто', LoginLog::cleanIp('') === '');

    $row = LoginLog::row(7, 'login', str_repeat('m', 100), 'nope', $long, 1700000000);
    check('строка: обрезан способ до 64', mb_strlen($row['method']) === 64);
    check('строка: обрезан User-Agent до 255', mb_strlen($row['user_agent']) === 255);
    check('строка: негодный IP пуст', $row['ip'] === '');
    check('строка: время как есть', $row['created_at'] === 1700000000);

    echo PHP_EOL, '--- Запись ---', PHP_EOL;

    FakeDb::reset();
    Config::$values = [];

    LoginLog::record(7, LoginLog::LOGIN_FAILED, LoginLog::METHOD_PASSWORD, '203.0.113.7', 'Firefox/133.0');
    check('событие записано', count($rows()) === 1 && $rows()[0]['event'] === 'login_failed' && $rows()[0]['user_id'] === 7);
    check('IP и устройство записаны', $rows()[0]['ip'] === '203.0.113.7' && $rows()[0]['user_agent'] === 'Firefox/133.0');

    LoginLog::record(0, LoginLog::LOGIN, LoginLog::METHOD_PASSWORD, '203.0.113.7', '');
    check('без пользователя не пишется', count($rows()) === 1);

    Config::$values = ['login_log_enabled' => false];
    LoginLog::record(7, LoginLog::LOGIN, LoginLog::METHOD_PASSWORD, '203.0.113.7', '');
    check('login_log_enabled = false - не пишется', count($rows()) === 1);
    Config::$values = [];

    echo PHP_EOL, '--- Последние записи пользователя ---', PHP_EOL;

    FakeDb::reset();
    for ($i = 1; $i <= 25; $i++) {
        FakeDb::$tables[$table][$i] = LoginLog::row(7, 'login', 'password', '10.0.0.' . $i, '', 1700000000 + $i) + ['id' => $i];
    }
    FakeDb::$tables[$table][26] = LoginLog::row(8, 'login', 'password', '10.0.1.1', '', 1800000000) + ['id' => 26];

    $recent = LoginLog::recent(7, 20);
    check('не больше двадцати', count($recent) === 20);
    check('новые сверху', $recent[0]['created_at'] === 1700000025 && $recent[19]['created_at'] === 1700000006);
    check('только свои', !in_array(8, array_column($recent, 'user_id'), true));
    check('несуществующий id - пусто', LoginLog::recent(0) === []);

    LoginLog::forget(7);
    check('forget убирает журнал пользователя', count($rows()) === 1 && $rows()[0]['user_id'] === 8);

    echo PHP_EOL, '--- Чистка по сроку ---', PHP_EOL;

    $now = 1800000000;
    check('граница - now минус срок', LoginLog::cutoff(90, $now) === $now - 90 * 86400);
    check('срок 0 - хранить вечно', LoginLog::cutoff(0, $now) === 0);
    check('отрицательный срок - тоже вечно', LoginLog::cutoff(-5, $now) === 0);

    FakeDb::reset();
    $old = $now - 91 * 86400;
    $fresh = $now - 10 * 86400;
    $edge = $now - 90 * 86400;
    foreach ([[1, $old], [2, $old - 5], [3, $fresh], [4, $edge], [5, $old - 9]] as [$id, $time]) {
        FakeDb::$tables[$table][$id] = LoginLog::row(9, 'login', 'password', '', '', $time) + ['id' => $id];
    }

    check('срок 0 ничего не удаляет', LoginLog::prune(0, $now) === 0 && count($rows()) === 5);
    FakeDb::resetCounts();
    check('за раз - не больше лимита', LoginLog::prune(90, $now, 2) === 2 && count($rows()) === 3);
    check('один DELETE', FakeDb::$queries['delete'] === 1 && FakeDb::$queries['select'] === 0);
    check('хвост дочищает следующий прогон', LoginLog::prune(90, $now, 2) === 1);
    $left = array_column($rows(), 'created_at');
    sort($left);
    check('остались свежая и ровно на границе', $left === [$edge, $fresh]);
    check('повторный прогон ничего не удаляет', LoginLog::prune(90, $now) === 0);

    require __DIR__ . '/../core/components/pbauth/src/Events/Dispatcher.php';
    $defaults = require __DIR__ . '/../core/components/pbauth/config/defaults.php';
    check('в поставке - 90 дней, журнал включён', $defaults['login_log_days'] === 90 && $defaults['login_log_enabled'] === true);

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
