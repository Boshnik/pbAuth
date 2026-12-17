<?php
/**
 * Вход из письма (Support\EmailLogin).
 *
 * Решения «принять ссылку» и «принять код» — функции без MODX, они
 * проверяются таблицей случаев: нет строки, просрочена, использована, чужой
 * браузер, свой браузер; верный и неверный код, предел промахов, пустышка
 * незнакомой почты. Затем таблица на подставной базе: в ней хеши, а не
 * ссылка и код, одноразовость и гонка (второе использование не проходит),
 * новый запрос гасит прежние, чистка просроченных, выключенная настройка, и
 * что без таблицы (миграция не прошла) ничего не падает. Одинаковость ответа
 * для знакомой и незнакомой почты — на уровне записи в сессии и ответов на
 * код. Где запросы гасятся и что адреса закрыты выключателем — по исходникам.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки — заглушкой Config.
 *
 *   php tests/email-login.php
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
    $root = __DIR__ . '/../core/components/pbauth/';

    require __DIR__ . '/fakes/user-state-db.php';
    foreach (['Token', 'SecurityNotice', 'LoginLog', 'EmailLogin'] as $class) {
        require $root . "src/Support/{$class}.php";
    }

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\EmailLogin as E;
    use Boshnik\PbAuth\Support\LoginLog;
    use Boshnik\PbAuth\Support\Token;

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

    function rows(): array
    {
        return array_values(FakeDb::$tables[E::TABLE] ?? []);
    }

    $now = 1_800_000_000;
    $ttl = 900;

    echo '--- Код и его хеш ---', PHP_EOL;

    $formatOk = true;
    $leadingZero = false;
    for ($i = 0; $i < 3000; $i++) {
        $c = E::generateCode();
        $formatOk = $formatOk && preg_match('~^\d{6}\z~', $c) === 1;
        $leadingZero = $leadingZero || $c[0] === '0';
    }
    check('код - шесть цифр', $formatOk);
    check('ведущие нули не теряются', $leadingZero);
    $th = Token::hash(Token::generate());
    check('в базе HMAC кода на хеше токена', E::codeHash('123456', $th) === hash_hmac('sha256', '123456', $th));
    check('другой токен - другой хеш того же кода', E::codeHash('123456', $th) !== E::codeHash('123456', Token::hash(Token::generate())));
    check('хеш - не голый sha256 кода', E::codeHash('123456', $th) !== hash('sha256', '123456'));
    check('пробелы и дефисы в коде убираются', E::normalizeCode(' 123 456 ') === '123456' && E::normalizeCode('12-34-56') === '123456');
    check('не шесть цифр - пусто', E::normalizeCode('12345') === '' && E::normalizeCode('1234567') === '' && E::normalizeCode('abcdef') === '');

    echo PHP_EOL, '--- Настройки и выключатель ---', PHP_EOL;

    Config::$values = [];
    check('по умолчанию выключено', !E::enabled());
    check('по умолчанию 900 секунд и 5 промахов', E::ttl() === 900 && E::attempts() === 5);
    Config::$values = ['email_login_ttl' => 5];
    check('срок меньше минуты не бывает', E::ttl() === 60);

    FakeDb::reset();
    FakeDb::$tables[E::TABLE] = [1 => ['id' => 1, 'user_id' => 7, 'expires_at' => $now + 10, 'used_at' => null]];
    Config::$values = [];
    FakeDb::resetCounts();
    check('выключено - forgetAll не трогает таблицу', E::forgetAll(7) === 0 && array_sum(FakeDb::$queries) === 0 && count(rows()) === 1);
    Config::$values = ['email_login_enabled' => true];
    check('включено - forgetAll удаляет строки пользователя', E::forgetAll(7) === 1 && rows() === []);

    echo PHP_EOL, '--- Запрос ---', PHP_EOL;

    FakeDb::reset();
    $a = E::issue(7, str_repeat('Mozilla/5.0 ', 40), '203.0.113.7', $now, $now + $ttl);
    $row = rows()[0] ?? [];
    check('выданы id, токен и код', is_array($a) && $a['id'] === 1 && Token::wellFormed($a['token']) && preg_match('~^\d{6}\z~', $a['code']) === 1);
    check('в базе хеш токена', ($row['token_hash'] ?? '') === Token::hash($a['token']));
    check('в базе HMAC кода', ($row['code_hash'] ?? '') === E::codeHash($a['code'], $row['token_hash']));
    check('ни токена, ни кода в открытом виде', !in_array($a['token'], $row, true) && !in_array($a['code'], $row, true));
    check('промахов 0, не использован, срок записан', $row['attempts'] === 0 && $row['used_at'] === null && $row['expires_at'] === $now + $ttl && $row['created_at'] === $now);
    check('User-Agent обрезан до 255, IP записан', mb_strlen($row['user_agent']) === 255 && $row['ip'] === '203.0.113.7');
    check('без пользователя не выдаётся', E::issue(0, '', '', $now, $now + $ttl) === null);
    check('с прошедшим сроком не выдаётся', E::issue(7, '', '', $now, $now) === null);

    $other = E::issue(8, '', '', $now, $now + $ttl);
    $b = E::issue(7, '', '', $now + 1, $now + 1 + $ttl);
    check('новый запрос гасит прежний: старой ссылки нет', E::find($a['token']) === null && E::find($b['token']) !== null);
    check('у пользователя одна строка, чужая цела', count(array_filter(rows(), static fn($r) => $r['user_id'] === 7)) === 1 && E::find($other['token']) !== null);
    [$v] = E::useCode($a['id'], $a['code'], 5, $now + 2);
    check('старый код мёртв', $v === E::EXPIRED);

    echo PHP_EOL, '--- Чистка просроченных ---', PHP_EOL;

    FakeDb::reset();
    for ($i = 1; $i <= 5; $i++) {
        FakeDb::$tables[E::TABLE][$i] = ['id' => $i, 'user_id' => 100 + $i, 'token_hash' => "h{$i}", 'expires_at' => $now - $i, 'used_at' => null];
    }
    FakeDb::$tables[E::TABLE][6] = ['id' => 6, 'user_id' => 200, 'token_hash' => 'h6', 'expires_at' => $now + 100, 'used_at' => null];
    check('prune удаляет не больше лимита', E::prune($now, 2) === 2 && count(rows()) === 4);
    E::issue(300, '', '', $now, $now + $ttl);
    $ids = array_column(rows(), 'id');
    check('запись нового запроса чистит просроченные', !array_intersect([1, 2, 3, 4, 5], $ids) && in_array(6, $ids, true));

    echo PHP_EOL, '--- Решение «принять ссылку» ---', PHP_EOL;

    $live = ['id' => 4, 'user_id' => 7, 'expires_at' => $now + 10, 'used_at' => null, 'attempts' => 0];
    check('строки нет - недействительна', E::linkVerdict(null, 4, $now) === E::INVALID);
    check('просрочена - недействительна', E::linkVerdict(['expires_at' => $now] + $live, 4, $now) === E::INVALID);
    check('использована - недействительна', E::linkVerdict(['used_at' => $now - 1] + $live, 4, $now) === E::INVALID);
    check('чужой браузер (нет запроса) - подтверждение', E::linkVerdict($live, 0, $now) === E::CONFIRM);
    check('чужой браузер (другой запрос) - подтверждение', E::linkVerdict($live, 5, $now) === E::CONFIRM);
    check('свой браузер - вход', E::linkVerdict($live, 4, $now) === E::LOGIN);

    echo PHP_EOL, '--- Ссылка: одноразовость и гонка ---', PHP_EOL;

    FakeDb::reset();
    $r = E::issue(7, '', '', $now, $now + $ttl);
    FakeDb::resetCounts();
    check('ссылка не нашего вида - без запроса', E::find('abc') === null && FakeDb::$queries['select'] === 0);
    check('ссылка находится по токену', (E::find($r['token'])['user_id'] ?? 0) === 7);
    $first = E::consume($r['id'], $now + 1);
    $second = E::consume($r['id'], $now + 2);
    check('два использования подряд - вход один', $first === true && $second === false);
    check('потраченная ссылка недействительна', E::linkVerdict(E::find($r['token']), $r['id'], $now + 2) === E::INVALID);
    [$v] = E::useCode($r['id'], $r['code'], 5, $now + 2);
    check('после ссылки код мёртв', $v === E::EXPIRED);
    $r2 = E::issue(9, '', '', $now, $now + $ttl);
    check('просроченная ссылка не тратится', E::consume($r2['id'], $now + $ttl) === false);

    echo PHP_EOL, '--- Решение «принять код» ---', PHP_EOL;

    $th = Token::hash('t');
    $codeRow = ['id' => 4, 'token_hash' => $th, 'code_hash' => E::codeHash('654321', $th), 'attempts' => 0, 'expires_at' => $now + 10, 'used_at' => null];
    check('верный - вход', E::codeVerdict($codeRow, '654321', $now, 5) === E::LOGIN);
    check('верный с пробелом - вход', E::codeVerdict($codeRow, '654 321', $now, 5) === E::LOGIN);
    check('неверный - промах', E::codeVerdict($codeRow, '000000', $now, 5) === E::INVALID);
    check('пятый промах - предел', E::codeVerdict(['attempts' => 4] + $codeRow, '000000', $now, 5) === E::TOO_MANY);
    check('верный на пятой попытке - вход', E::codeVerdict(['attempts' => 4] + $codeRow, '654321', $now, 5) === E::LOGIN);
    check('предел выбран - даже верный не принимается', E::codeVerdict(['attempts' => 5] + $codeRow, '654321', $now, 5) === E::TOO_MANY);
    check('без запроса (чужой браузер) - устарел', E::codeVerdict(null, '654321', $now, 5) === E::EXPIRED);
    check('просрочен - устарел', E::codeVerdict(['expires_at' => $now] + $codeRow, '654321', $now, 5) === E::EXPIRED);
    check('потрачен - устарел', E::codeVerdict(['used_at' => $now] + $codeRow, '654321', $now, 5) === E::EXPIRED);
    check('предел 0 - без предела', E::codeVerdict(['attempts' => 99] + $codeRow, '000000', $now, 0) === E::INVALID);
    check('сверка через hash_equals', str_contains((string)file_get_contents($root . 'src/Support/EmailLogin.php'), 'hash_equals('));

    echo PHP_EOL, '--- Код на таблице ---', PHP_EOL;

    FakeDb::reset();
    $q = E::issue(7, '', '', $now, $now + $ttl);
    $wrong = $q['code'] === '000000' ? '111111' : '000000';
    [$v] = E::useCode($q['id'], $wrong, 5, $now + 1);
    check('промах засчитан', $v === E::INVALID && rows()[0]['attempts'] === 1);
    [$v, $row] = E::useCode($q['id'], $q['code'], 5, $now + 1);
    check('верный код - вход и строка пользователя', $v === E::LOGIN && ($row['user_id'] ?? 0) === 7);
    [$v] = E::useCode($q['id'], $q['code'], 5, $now + 1);
    check('тот же код второй раз не проходит', $v === E::EXPIRED);
    check('после кода ссылка мертва', E::linkVerdict(E::find($q['token']), $q['id'], $now + 2) === E::INVALID);

    FakeDb::reset();
    $q = E::issue(7, '', '', $now, $now + $ttl);
    $wrong = $q['code'] === '000000' ? '111111' : '000000';
    $seen = [];
    for ($i = 0; $i < 5; $i++) {
        [$seen[]] = E::useCode($q['id'], $wrong, 5, $now + 1);
    }
    check('пять промахов: четыре «неверно», пятый - предел', $seen === [E::INVALID, E::INVALID, E::INVALID, E::INVALID, E::TOO_MANY], implode(',', $seen));
    check('запрос погашен целиком', rows()[0]['used_at'] === $now + 1);
    [$v] = E::useCode($q['id'], $q['code'], 5, $now + 2);
    check('после предела и верный код не проходит', $v === E::EXPIRED);
    check('после предела ссылка мертва', E::linkVerdict(E::find($q['token']), 0, $now + 2) === E::INVALID);

    FakeDb::reset();
    $q = E::issue(7, '', '', $now, $now + $ttl);
    $p = E::issue(8, '', '', $now, $now + $ttl);
    [$v] = E::useCode($p['id'], $q['code'], 5, $now + 1);
    check('код чужого запроса к своему не подходит', $v === E::INVALID || $q['code'] === $p['code']);

    FakeDb::reset();
    $q = E::issue(7, '', '', $now, $now + $ttl);
    FakeDb::$tables[E::TABLE][$q['id']]['attempts'] = 4;
    check('гонка за последнюю попытку: засчитана одна', E::countAttempt($q['id'], $now + 1, 5) === true && E::countAttempt($q['id'], $now + 1, 5) === false);
    FakeDb::$tables[E::TABLE][$q['id']]['attempts'] = 4;
    FakeDb::$tables[E::TABLE][$q['id']]['used_at'] = null;
    check('потраченный запрос попыток не принимает', E::consume($q['id'], $now + 1) && E::countAttempt($q['id'], $now + 1, 5) === false);

    echo PHP_EOL, '--- Одинаково для знакомой и незнакомой почты ---', PHP_EOL;

    $known = E::pending(12, 'a@example.com', '/x', $now + $ttl);
    $unknown = E::pending(0, 'a@example.com', '/x', $now + $ttl);
    check('запись в сессии одной формы', array_keys($known) === array_keys($unknown));
    $diff = array_keys(array_diff_assoc($known, $unknown));
    check('отличается только id запроса', $diff === ['id'], implode(',', $diff));
    check('id не бывает отрицательным', E::pending(-3, '', '', $now)['id'] === 0);
    check('живая запись читается, просроченная - нет', E::livePending($known, $now) === $known && E::livePending($known, $now + $ttl) === null && E::livePending('x', $now) === null);

    // Пять неверных кодов: настоящий запрос на таблице и пустышка так, как
    // их ведёт контроллер (промахи пустышки - в записи сессии).
    FakeDb::reset();
    $q = E::issue(7, '', '', $now, $now + $ttl);
    $wrong = $q['code'] === '000000' ? '111111' : '000000';
    $dummy = E::pending(0, 'nobody@example.com', '', $now + $ttl);
    $real = $fake = [];
    for ($i = 0; $i < 6; $i++) {
        [$real[]] = E::useCode($q['id'], $wrong, 5, $now + 1);
        $fake[] = E::codeVerdict(E::dummyRow($dummy), $wrong, $now + 1, 5);
        $dummy['attempts']++;
    }
    check('ответы на промахи совпадают (вплоть до шестого)', array_slice($real, 0, 5) === array_slice($fake, 0, 5), implode(',', $real) . ' / ' . implode(',', $fake));
    $any = E::codeVerdict(E::dummyRow(E::pending(0, '', '', $now + $ttl)), E::generateCode(), $now + 1, 5);
    check('пустышке не подходит никакой код', $any === E::INVALID);
    check('просроченная пустышка - устарел, как настоящий', E::codeVerdict(E::dummyRow(E::pending(0, '', '', $now)), '123456', $now, 5) === E::EXPIRED);

    echo PHP_EOL, '--- Без таблицы ---', PHP_EOL;

    FakeDb::reset();
    FakeDb::$missing = [E::TABLE];
    $ok = true;
    try {
        $issued = E::issue(7, '', '', $now, $now + $ttl);
        $found = E::find(Token::generate());
        $consumed = E::consume(1, $now);
        [$v] = E::useCode(1, '123456', 5, $now);
        $forgot = E::forgetAll(7);
    } catch (\Throwable $e) {
        $ok = false;
    }
    check('ничего не падает', $ok);
    check('запрос не выдан - ответ как для незнакомой почты', $ok && $issued === null);
    check('ссылки нет, код устарел, гасить нечего', $ok && $found === null && $consumed === false && $v === E::EXPIRED && $forgot === 0);
    FakeDb::reset();

    echo PHP_EOL, '--- Журнал входов ---', PHP_EOL;

    check('ссылка + второй фактор', LoginLog::afterTwoFactor(LoginLog::METHOD_EMAIL_LINK) === LoginLog::METHOD_EMAIL_LINK_TWO_FACTOR);
    check('код + второй фактор', LoginLog::afterTwoFactor(LoginLog::METHOD_EMAIL_CODE) === LoginLog::METHOD_EMAIL_CODE_TWO_FACTOR);
    check('пароль и прочее - two_factor, как прежде', LoginLog::afterTwoFactor('') === LoginLog::METHOD_TWO_FACTOR && LoginLog::afterTwoFactor('password') === LoginLog::METHOD_TWO_FACTOR);
    check('доверенное устройство не перекрывает вход из письма', LoginLog::isEmailMethod('email_link') && LoginLog::isEmailMethod('email_code_two_factor') && !LoginLog::isEmailMethod('password'));
    $all = array_map(static fn($m) => strlen($m), [LoginLog::METHOD_EMAIL_LINK_TWO_FACTOR, LoginLog::METHOD_EMAIL_CODE_TWO_FACTOR]);
    check('способ помещается в колонку', max($all) <= LoginLog::METHOD_LENGTH);

    echo PHP_EOL, '--- По исходникам ---', PHP_EOL;

    $src = static fn(string $path): string => (string)file_get_contents($root . $path);
    $body = static function (string $code, string $method): string {
        return preg_match('~function ' . $method . '\(.*?\n    \}\n~s', $code, $m) ? $m[0] : '';
    };

    $controller = $src('src/Http/Controllers/Auth/EmailLoginController.php');
    preg_match_all('~public function (\w+)\(~', $controller, $m);
    $unguarded = array_values(array_filter($m[1], static fn($name) => !str_contains($body($controller, $name), '$this->guardEnabled();')));
    check('каждый адрес закрыт выключателем', $unguarded === [], implode(', ', $unguarded));

    $request = $body($controller, 'request');
    check('запрос: один ответ успеха - страница кода', substr_count($request, 'response()->success(') === 1 && str_contains($request, "response()->success('', route('pageEmailLoginCode'))"));
    $pendingAt = strpos($request, '$_SESSION[static::PENDING] = EmailLogin::pending(');
    $ifEnd = strpos($request, "        }\n\n        \$_SESSION");
    check('запрос: запись в сессии и для незнакомой почты', $pendingAt !== false && $ifEnd !== false && $ifEnd < $pendingAt);
    check('код берёт id запроса из сессии, не из формы', str_contains($body($controller, 'code'), "EmailLogin::useCode((int)\$pending['id']") && !str_contains($body($controller, 'code'), "request->input('id')"));
    check('вход из письма проходит второй фактор', str_contains($body($controller, 'emailSignIn'), 'requiresTwoFactor($user)') && str_contains($body($controller, 'emailSignIn'), 'checkIsBlocked($user)') && str_contains($body($controller, 'emailSignIn'), 'beforeWebLogin('));
    check('«запомнить меня» не даётся', str_contains($body($controller, 'emailSignIn'), 'loginAttributes(false)'));
    check('вошедший уходит, не тратя ссылку', strpos($body($controller, 'link'), 'signedIn()') < strpos($body($controller, 'link'), 'EmailLogin::consume('));

    check('смена и сброс пароля гасят запросы', str_contains($body($src('src/Http/Controllers/Auth/AuthController.php'), 'closeOtherSessions'), 'EmailLogin::forgetAll($userId)'));
    check('«выйти на всех устройствах» гасит запросы', str_contains($body($src('src/Http/Controllers/Auth/SecurityController.php'), 'logoutEverywhere'), 'EmailLogin::forgetAll('));
    check('удаление пользователя гасит запросы', str_contains($src('src/Support/AccountCleanup.php'), 'EmailLogin::forgetAll($userId, true)'));
    check('способ первого шага доезжает до журнала после 2FA', str_contains($src('src/Http/Controllers/Auth/TwoFactorController.php'), "LoginLog::afterTwoFactor((string)(\$pending['method'] ?? ''))"));

    $routes = $src('routes/auth.php');
    $guest = substr($routes, 0, (int)strpos($routes, "Route::middleware('auth')"));
    foreach (['pageEmailLogin', 'emailLoginRequest', 'pageEmailLoginCode', 'emailLoginCode'] as $name) {
        check("маршрут {$name} - под guest", str_contains($guest, "->name('{$name}')"));
    }
    $outside = substr($routes, (int)strpos($routes, "Route::get('/verify-email"));
    check('ссылка и подтверждение - вне guest', str_contains($outside, "->name('emailLoginLink')") && str_contains($outside, "->name('emailLoginConfirm')"));

    $defaults = $src('config/defaults.php');
    check('в компоненте по умолчанию выключено', str_contains($defaults, "'email_login_enabled' => false,"));
    check('контроллер подменяется сайтом', str_contains($defaults, "'email_login' => \\Boshnik\\PbAuth\\Http\\Controllers\\Auth\\EmailLoginController::class"));

    $migration = $src('src/Database/migrations/10000000000006_create_pba_email_logins_table.php');
    check('миграция: уникальный token_hash, индексы user_id и expires_at', str_contains($migration, "addIndex(['token_hash'], ['name' => 'token_hash', 'unique' => true])") && str_contains($migration, "addIndex(['user_id']") && str_contains($migration, "addIndex(['expires_at']"));
    check('миграция: used_at допускает null, down() удаляет таблицу', str_contains($migration, "'used_at', 'integer', ['signed' => false, 'null' => true") && str_contains($migration, "->drop()->save()"));

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
