<?php
/**
 * Проверка пароля по базе утечек (Support\PasswordLeak).
 *
 * Сеть не трогается: транспорт подменён (`PasswordLeak::$transport`), он
 * записывает каждый «поход наружу» и отвечает тем, что задал случай. Разбор
 * ответа: найден, не найден, набивка с нулём, порог, мусор, пустой ответ, не
 * 200, сбой транспорта. Что уходит наружу: адрес с ровно пятью знаками SHA-1
 * и два заголовка — ни пароля, ни хвоста хеша. Предохранитель: после сбоя
 * PAUSE секунд без походов (и метка в кэше MODX), строка в лог без пароля и
 * хеша. Выключенные настройки — ни одного похода. При входе — один раз на
 * пароль: отпечаток в `pba_user_state`, повторный вход наружу не ходит,
 * смена хеша (менеджером) и смена пароля через pbAuth проверяют заново,
 * предупреждение держится, только пока отпечаток совпадает. Где проверка
 * стоит в контроллерах — по исходникам.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки — заглушкой Config, MODX —
 * заглушкой с логом и кэшем.
 *
 *   php tests/password-leak.php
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
    class FakeCache
    {
        public array $items = [];

        public function get(string $key)
        {
            return $this->items[$key][0] ?? null;
        }

        public function set(string $key, $value, int $ttl = 0): bool
        {
            $this->items[$key] = [$value, $ttl];

            return true;
        }
    }

    class modX
    {
        public const LOG_LEVEL_ERROR = 1;

        public array $logs = [];
        public FakeCache $cache;

        public function __construct()
        {
            $this->cache = new FakeCache();
        }

        public function log(int $level, string $message): void
        {
            $this->logs[] = $message;
        }

        public function getCacheManager()
        {
            return $this->cache;
        }
    }

    class UserStub
    {
        public array $fields;

        public function __construct(int $id, string $hash, string $salt = '')
        {
            $this->fields = ['id' => $id, 'password' => $hash, 'salt' => $salt];
        }

        public function get(string $key)
        {
            return $this->fields[$key] ?? null;
        }
    }

    $root = __DIR__ . '/../core/components/pbauth/';

    require __DIR__ . '/fakes/user-state-db.php';
    foreach (['UserState', 'PasswordLeak'] as $class) {
        require $root . "src/Support/{$class}.php";
    }

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\PasswordLeak as P;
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

    /** Сброс между случаями: свежий MODX, пустая база, без паузы. */
    function fresh(array $config = []): void
    {
        $GLOBALS['modx'] = new modX();
        Config::$values = $config;
        FakeDb::reset();
        UserState::flush();
        P::flush();
        $GLOBALS['calls'] = [];
    }

    /** Транспорт: пишет поход и отвечает `$reply` (или результатом функции). */
    function answer($reply): void
    {
        P::$transport = static function (string $url, array $headers, int $timeout) use ($reply) {
            $GLOBALS['calls'][] = ['url' => $url, 'headers' => $headers, 'timeout' => $timeout];

            return is_callable($reply) ? $reply($url) : $reply;
        };
    }

    /** Ответ сервиса на диапазон: строки `хвост => число` плюс набивка. */
    function range_body(array $lines, int $padding = 3): string
    {
        $out = [];
        foreach ($lines as $suffix => $count) {
            $out[] = strtoupper($suffix) . ':' . $count;
        }
        for ($i = 0; $i < $padding; $i++) {
            $out[] = strtoupper(substr(sha1('padding' . $i), 0, 35)) . ':0';
        }

        return implode("\r\n", $out) . "\r\n";
    }

    $password = 'correct horse battery staple';
    $hash = strtoupper(sha1($password));
    $prefix = substr($hash, 0, 5);
    $suffix = substr($hash, 5);
    $on = ['password_leak_check' => true];
    $onLogin = ['password_leak_check' => true, 'password_leak_check_on_login' => true];

    echo '--- Разбор ответа ---', PHP_EOL;

    check('найден - число вхождений', P::parse(range_body([$suffix => 42]), $suffix) === 42);
    check('хвост в нижнем регистре - тоже найден', P::parse(strtolower(range_body([$suffix => 7])), $suffix) === 7);
    check('не найден - 0', P::parse(range_body([substr(sha1('x'), 5) => 9]), $suffix) === 0);
    check('набивка с нулём - не находка', P::parse(range_body([$suffix => 0]), $suffix) === 0);
    check('переводы строк LF - разбирается', P::parse(str_replace("\r\n", "\n", range_body([$suffix => 3])), $suffix) === 3);
    check('пустой ответ - null', P::parse('', $suffix) === null);
    check('одни пробелы - null', P::parse(" \r\n \r\n", $suffix) === null);
    check('HTML вместо списка - null', P::parse("<html><body>Error</body></html>", $suffix) === null);
    check('мусорная строка среди годных - null', P::parse(range_body([$suffix => 5]) . "garbage\r\n", $suffix) === null);
    check('короткий хвост - null', P::parse("ABC:5\r\n", $suffix) === null);

    echo PHP_EOL, '--- Порог ---', PHP_EOL;

    check('1 при пороге 1 - слит', P::leaked(1, 1));
    check('0 - не слит', !P::leaked(0, 1));
    check('null - не слит', !P::leaked(null, 1));
    check('5 при пороге 10 - не слит', !P::leaked(5, 10));
    check('10 при пороге 10 - слит', P::leaked(10, 10));
    check('порог 0 считается как 1', !P::leaked(0, 0) && P::leaked(1, 0));

    fresh();
    check('по умолчанию выключено', !P::enabled() && !P::onLoginEnabled());
    check('по умолчанию порог 1, таймаут 2, адрес HIBP', P::threshold() === 1 && P::timeout() === 2 && P::endpoint() === 'https://api.pwnedpasswords.com/range/');
    fresh(['password_leak_check_on_login' => true]);
    check('при входе - только вместе с основной', !P::onLoginEnabled());
    fresh(['password_leak_timeout' => 60, 'password_leak_threshold' => -3]);
    check('таймаут не больше 10, порог не меньше 1', P::timeout() === 10 && P::threshold() === 1);
    fresh(['password_leak_timeout' => 0, 'password_leak_endpoint' => '']);
    check('таймаут не меньше 1, пустой адрес - поставочный', P::timeout() === 1 && P::endpoint() === P::DEFAULT_ENDPOINT);

    echo PHP_EOL, '--- Что уходит наружу ---', PHP_EOL;

    fresh($on);
    answer(['status' => 200, 'body' => range_body([$suffix => 3])]);
    $count = P::count($password);
    $call = $GLOBALS['calls'][0] ?? ['url' => '', 'headers' => [], 'timeout' => 0];
    $sent = $call['url'] . "\n" . implode("\n", $call['headers']);
    check('одна поездка, ответ разобран', count($GLOBALS['calls']) === 1 && $count === 3);
    check('адрес - endpoint и ровно 5 знаков', $call['url'] === 'https://api.pwnedpasswords.com/range/' . $prefix, $call['url']);
    check('в адресе после /range/ ровно 5 знаков hex', (bool)preg_match('~/range/[0-9A-F]{5}$~', $call['url']));
    check('пароля в запросе нет', !str_contains($sent, $password));
    check('хвоста и полного хеша в запросе нет', !str_contains(strtoupper($sent), $suffix) && !str_contains(strtoupper($sent), $hash));
    check('заголовки - Add-Padding и нейтральный User-Agent', $call['headers'] === ['Add-Padding: true', 'User-Agent: ' . P::USER_AGENT]);
    check('таймаут из настройки', $call['timeout'] === 2);
    check('удачный ответ - лог пуст', $GLOBALS['modx']->logs === []);

    fresh($on + ['password_leak_endpoint' => 'https://mirror.example/hibp/range', 'password_leak_timeout' => 4]);
    answer(['status' => 200, 'body' => range_body([])]);
    P::count($password);
    check('своё зеркало - адрес и таймаут', ($GLOBALS['calls'][0]['url'] ?? '') === 'https://mirror.example/hibp/range/' . $prefix && ($GLOBALS['calls'][0]['timeout'] ?? 0) === 4);

    echo PHP_EOL, '--- Сбой и предохранитель ---', PHP_EOL;

    $failures = [
        'не 200' => ['status' => 503, 'body' => 'Service Unavailable'],
        '429' => ['status' => 429, 'body' => ''],
        'мусор с 200' => ['status' => 200, 'body' => '<html>oops</html>'],
        'пустой 200' => ['status' => 200, 'body' => ''],
        'сбой транспорта (null)' => null,
        'исключение транспорта' => static function () {
            throw new \RuntimeException('boom');
        },
    ];
    foreach ($failures as $name => $reply) {
        fresh($on);
        answer($reply);
        $result = P::count($password);
        $logs = $GLOBALS['modx']->logs;
        $log = implode("\n", $logs);
        check("{$name} - null", $result === null);
        check("{$name} - одна строка в лог", count($logs) === 1, $log);
        check("{$name} - в логе нет пароля, хеша и его начала", !str_contains($log, $password) && !str_contains(strtoupper($log), $prefix) && !str_contains(strtoupper($log), $suffix));
        check("{$name} - пароль не отвергнут", !P::rejects($password));
    }

    fresh($on);
    answer(null);
    P::count($password);
    $stamp = $GLOBALS['modx']->cache->items[P::CACHE_KEY] ?? [0, 0];
    check('после сбоя - метка в кэше MODX на PAUSE секунд', $stamp[1] === P::PAUSE && (int)$stamp[0] >= time() + P::PAUSE - 1);
    answer(['status' => 200, 'body' => range_body([$suffix => 99])]);
    $GLOBALS['calls'] = [];
    $paused = [P::count($password), P::count('другой пароль'), P::rejects($password)];
    check('во время паузы - ни одного похода', $GLOBALS['calls'] === [] && $paused === [null, null, false]);
    check('во время паузы - лог не растёт', count($GLOBALS['modx']->logs) === 1);

    // Другой процесс: метку он читает из кэша MODX, а не из памяти.
    P::flush();
    check('пауза видна другому процессу через кэш', P::paused() && P::count($password) === null && $GLOBALS['calls'] === []);
    $GLOBALS['modx']->cache->items[P::CACHE_KEY] = [time() - 1, P::PAUSE];
    P::flush();
    check('пауза кончилась - снова ходим', P::count($password) === 99 && count($GLOBALS['calls']) === 1);

    echo PHP_EOL, '--- Новый пароль ---', PHP_EOL;

    fresh($on);
    answer(['status' => 200, 'body' => range_body([$suffix => 1])]);
    check('слит - отвергнуть', P::rejects($password));
    answer(['status' => 200, 'body' => range_body([])]);
    check('не найден - принять', !P::rejects($password));
    fresh($on + ['password_leak_threshold' => 100]);
    answer(['status' => 200, 'body' => range_body([$suffix => 99])]);
    check('99 при пороге 100 - принять', !P::rejects($password));
    answer(['status' => 200, 'body' => range_body([$suffix => 100])]);
    check('100 при пороге 100 - отвергнуть', P::rejects($password));
    fresh($on);
    answer(['status' => 200, 'body' => range_body([$suffix => 1])]);
    check('пустой пароль - наружу не ходим', P::count('') === null && $GLOBALS['calls'] === []);

    echo PHP_EOL, '--- Выключено - ни одного похода ---', PHP_EOL;

    $user = new UserStub(7, '$2y$10$stored-hash', 'salt');
    foreach (['всё выключено' => [], 'только при входе' => ['password_leak_check_on_login' => true]] as $name => $config) {
        fresh($config);
        answer(['status' => 200, 'body' => range_body([$suffix => 1])]);
        $rejected = P::rejects($password);
        P::checkOnLogin($user, $password);
        $flagged = P::flagged($user);
        P::forget(7);
        check("{$name} - ни похода, ни запроса в базу", $GLOBALS['calls'] === [] && !$rejected && !$flagged && array_sum(FakeDb::$queries) === 0, json_encode(FakeDb::$queries));
    }
    fresh($on);
    answer(['status' => 200, 'body' => range_body([$suffix => 1])]);
    P::checkOnLogin($user, $password);
    check('только новый пароль - вход наружу не ходит', $GLOBALS['calls'] === [] && !P::flagged($user));

    echo PHP_EOL, '--- При входе: один раз на пароль ---', PHP_EOL;

    $fingerprint = P::fingerprint('$2y$10$stored-hash', 'salt');
    check('отпечаток - sha256, не пароль и не SHA-1', strlen($fingerprint) === 64 && $fingerprint !== hash('sha256', $password) && !str_contains(strtoupper($fingerprint), $hash));
    check('отпечаток зависит от соли', $fingerprint !== P::fingerprint('$2y$10$stored-hash', 'other'));

    fresh($onLogin);
    answer(['status' => 200, 'body' => range_body([$suffix => 5])]);
    P::checkOnLogin($user, $password);
    $row = FakeDb::$tables[UserState::TABLE][7] ?? [];
    check('первый вход - поход и запись', count($GLOBALS['calls']) === 1 && ($row['password_leak_fingerprint'] ?? '') === $fingerprint && (int)($row['password_leaked'] ?? 0) === 1);
    check('в строке нет пароля и его SHA-1', !str_contains(json_encode($row), $password) && !str_contains(strtoupper(json_encode($row)), $hash));
    check('слитый - предупреждение', P::flagged($user));

    UserState::flush();
    P::checkOnLogin($user, $password);
    P::checkOnLogin($user, $password);
    check('тот же пароль - наружу больше не ходим', count($GLOBALS['calls']) === 1);

    $manager = new UserStub(7, '$2y$10$changed-by-manager', 'salt');
    check('хеш сменён менеджером - предупреждения нет', !P::flagged($manager));
    answer(['status' => 200, 'body' => range_body([])]);
    P::checkOnLogin($manager, 'new strong password');
    $row = FakeDb::$tables[UserState::TABLE][7] ?? [];
    check('новый хеш - проверка заново, результат «чист»', count($GLOBALS['calls']) === 2 && ($row['password_leak_fingerprint'] ?? '') === P::fingerprint('$2y$10$changed-by-manager', 'salt') && (int)$row['password_leaked'] === 0);
    check('чистый пароль - без предупреждения', !P::flagged($manager));

    fresh($onLogin);
    answer(['status' => 200, 'body' => range_body([$suffix => 5])]);
    P::checkOnLogin($user, $password);
    P::forget(7);
    $row = FakeDb::$tables[UserState::TABLE][7] ?? [];
    check('смена через pbAuth - отметка снята', array_key_exists('password_leak_fingerprint', $row) && $row['password_leak_fingerprint'] === null && (int)$row['password_leaked'] === 0 && !P::flagged($user));
    P::checkOnLogin($user, $password);
    check('после снятия - следующий вход проверяет снова', count($GLOBALS['calls']) === 2 && P::flagged($user));

    fresh($onLogin);
    answer(null);
    P::checkOnLogin($user, $password);
    check('сервис не ответил - ничего не записано', !isset(FakeDb::$tables[UserState::TABLE][7]) && count($GLOBALS['calls']) === 1);
    P::checkOnLogin($user, $password);
    check('следующий вход в паузу - наружу не ходит', count($GLOBALS['calls']) === 1);

    fresh($onLogin);
    answer(['status' => 200, 'body' => range_body([$suffix => 5])]);
    P::forget(9);
    check('снять отметку без строки - строку не заводит', !isset(FakeDb::$tables[UserState::TABLE][9]));
    P::checkOnLogin($user, $password);
    UserState::forget(7);
    check('удаление пользователя - строки нет', !isset(FakeDb::$tables[UserState::TABLE][7]) && !P::flagged($user));
    P::checkOnLogin(new UserStub(0, 'h'), $password);
    P::checkOnLogin($user, '');
    check('без id и без пароля - ничего', !isset(FakeDb::$tables[UserState::TABLE][0]) && count($GLOBALS['calls']) === 1);

    fresh($onLogin);
    FakeDb::$missing = [UserState::TABLE];
    answer(['status' => 200, 'body' => range_body([$suffix => 5])]);
    $ok = true;
    try {
        P::checkOnLogin($user, $password);
        $ok = !P::flagged($user);
        P::forget(7);
    } catch (\Throwable $e) {
        $ok = false;
    }
    check('нет таблицы (миграция не прошла) - вход не ломается', $ok && count($GLOBALS['modx']->logs) === 2);

    echo PHP_EOL, '--- Где стоит проверка (исходники) ---', PHP_EOL;

    $src = static fn(string $name) => (string)file_get_contents($root . "src/Http/Controllers/Auth/{$name}.php");
    $before = static function (string $body, string $first, string $second): bool {
        $a = strpos($body, $first);
        $b = strpos($body, $second);

        return $a !== false && $b !== false && $a < $b;
    };

    $auth = $src('AuthController');
    check('одна точка - AuthController::passwordLeakError()', str_contains($auth, 'protected function passwordLeakError(string $password)') && str_contains($auth, 'PasswordLeak::rejects($password)') && str_contains($auth, "'password' => lang('auth.password_leak_error')"));

    $register = $src('RegisterController');
    check('регистрация: после правил, до счёта и создания', $before($register, "Config::rules('register')", 'passwordLeakError(') && $before($register, 'passwordLeakError(', '$this->throttled($this->registerLimitKey($request)') && $before($register, 'passwordLeakError(', 'newObject($this->userClassKey)'));

    $reset = $src('ResetPasswordController');
    check('сброс: после поиска токена, до смены и гашения', $before($reset, 'findUserByToken((string)$request->token)', 'passwordLeakError(') && $before($reset, 'passwordLeakError(', "set('password'") && $before($reset, 'passwordLeakError(', "set('remote_key', null)"));

    $change = $src('ChangePasswordController');
    check('смена: после сверки текущего, до changePassword()', $before($change, 'passwordMatches(', 'passwordLeakError(') && $before($change, 'passwordLeakError(', '->changePassword('));

    check('соцсеть свой пароль не проверяет', !str_contains($src('SocialController'), 'passwordLeak') && !str_contains($src('SocialController'), 'PasswordLeak'));

    $login = $src('LoginController');
    check('вход паролем: после процессора', substr_count($login, 'PasswordLeak::checkOnLogin($user, $plainPassword)') === 2 && $before($login, "runProcessor(\$this->getProccesorPath('login')", 'PasswordLeak::checkOnLogin('));
    check('второй фактор: на шаге пароля, до ожидания кода', (bool)preg_match('~passwordMatches\(\$request->password\).*?PasswordLeak::checkOnLogin\(.*?beginTwoFactor\(~s', $login));
    foreach (['EmailLoginController', 'TwoFactorController', 'SocialController', 'ResetPasswordController', 'ImpersonateController'] as $name) {
        check("{$name}: проверки при входе нет", !str_contains($src($name), 'checkOnLogin'));
    }
    check('смена и сброс снимают отметку', (bool)preg_match('~function closeOtherSessions\(.*?PasswordLeak::forget\(\$userId\)~s', $auth));
    check('страницы получают password_leaked из контроллера', str_contains($change, "'password_leaked' => PasswordLeak::flagged(\$this->modx->user)") && str_contains($src('SecurityController'), "'password_leaked' => PasswordLeak::flagged(\$this->modx->user)"));
    $logSrc = (string)file_get_contents($root . 'src/Support/LoginLog.php') . (string)file_get_contents($root . 'src/Support/SecurityNotice.php');
    check('в журнал и письма ничего не добавлено', !str_contains($logSrc, 'leak'));

    $migration = (string)file_get_contents($root . 'src/Database/migrations/10000000000007_add_password_leak_to_pba_user_state.php');
    check('миграция: up добавляет, down убирает обе колонки', substr_count($migration, "addColumn('password_leak") === 2 && substr_count($migration, "removeColumn('password_leak") === 2);

    // Файл целиком не подключить: в нём константы Dispatcher, а с ним и MODX.
    $defaults = (string)file_get_contents($root . 'config/defaults.php');
    check('настройки в defaults.php, всё выключено', str_contains($defaults, "'password_leak_check' => false,") && str_contains($defaults, "'password_leak_check_on_login' => false,") && str_contains($defaults, "'password_leak_threshold' => 1,") && str_contains($defaults, "'password_leak_timeout' => 2,") && str_contains($defaults, "'password_leak_endpoint' => '" . P::DEFAULT_ENDPOINT . "',"));

    P::$transport = null;

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
