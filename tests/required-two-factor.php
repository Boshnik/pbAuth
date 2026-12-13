<?php
/**
 * Обязательный второй фактор для групп (Support\RequiredTwoFactor).
 *
 * Решение «пускать или вести на подключение» — функция без MODX, она
 * проверяется таблицей случаев: в группе и вне, фактор включён и нет,
 * разрешённые адреса, менеджер под пользователем. Затем проверка запроса на
 * заглушках `modX` и пользователя: сколько раз читается состав групп (один
 * раз за вход), что запоминается в сессии, что пустой список ничего не
 * стоит. И отказ запросу, ждущему JSON, — дочерним процессом: он завершает
 * скрипт.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки — заглушкой Config.
 *
 *   php tests/required-two-factor.php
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
    class modX
    {
        public $context;
        public $user;

        public function __construct(string $context, $user)
        {
            $this->context = (object)['key' => $context];
            $this->user = $user;
        }

        public function getOption(string $key, $options = null, $default = null)
        {
            return $key === 'cultureKey' ? 'ru' : $default;
        }
    }

    class UserStub
    {
        public int $id;
        public array $groups;
        public int $memberCalls = 0;

        public function __construct(int $id, array $groups = [])
        {
            $this->id = $id;
            $this->groups = $groups;
        }

        public function get(string $key)
        {
            return $key === 'id' ? $this->id : null;
        }

        public function isAuthenticated(string $context): bool
        {
            return isset($_SESSION['modx.user.contextTokens'][$context]);
        }

        public function isMember($groups, bool $matchAll = false): bool
        {
            $this->memberCalls++;

            return (bool)array_intersect((array)$groups, $this->groups);
        }
    }

    require __DIR__ . '/fakes/user-state-db.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/UserState.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/TwoFactor.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/SingleSession.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/LogoutEverywhere.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/Impersonation.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/RequiredTwoFactor.php';

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\Impersonation;
    use Boshnik\PbAuth\Support\LogoutEverywhere;
    use Boshnik\PbAuth\Support\RequiredTwoFactor as R;
    use Boshnik\PbAuth\Support\UserState;

    // Дочерний режим: отказ запросу, ждущему JSON.
    if (($argv[1] ?? '') === '--refuse-json') {
        Config::$values = ['two_factor_required_groups' => ['Admins']];
        FakeDb::reset();
        $_SESSION = ['modx.user.contextTokens' => ['web' => 5]];
        $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
        $_SERVER['REQUEST_URI'] = '/cabinet/orders';
        R::check(new modX('web', new UserStub(5, ['Admins'])));
        echo 'НЕ ОСТАНОВИЛСЯ';
        exit(0);
    }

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

    echo '--- Решение без MODX ---', PHP_EOL;

    check('вне группы - пускать', R::decide(false, false, false, false) === R::ALLOW);
    check('в группе, фактор включён - пускать', R::decide(true, true, false, false) === R::ALLOW);
    check('в группе, фактора нет - на подключение', R::decide(true, false, false, false) === R::SETUP);
    check('в группе, фактора нет, адрес разрешён - пускать', R::decide(true, false, false, true) === R::ALLOW);
    check('менеджер под пользователем - пускать', R::decide(true, false, true, false) === R::ALLOW);

    echo PHP_EOL, '--- Разрешённые адреса ---', PHP_EOL;

    foreach (['profile/two-factor', '/profile/two-factor/', 'profile/two-factor/disable', 'profile/two-factor/backup-codes', 'logout', 'impersonate/stop', 'two-factor'] as $path) {
        check("открыт: {$path}", R::pathAllowed($path));
    }
    foreach (['', 'profile', 'profile/security', 'profile/two-factorx', 'cabinet', 'impersonate/5', 'logout/x', 'profile/password'] as $path) {
        check('закрыт: ' . ($path === '' ? '(главная)' : $path), !R::pathAllowed($path));
    }

    echo PHP_EOL, '--- Список групп ---', PHP_EOL;

    check('пусто - пусто', R::groups([]) === [] && R::groups('') === [] && R::groups(null) === []);
    check('строка через запятую', R::groups(' Admins, Managers ,,Admins') === ['Admins', 'Managers']);
    check('список с мусором', R::groups(['Admins', '', ' ', ['x'], 'Editors']) === ['Admins', 'Editors']);
    Config::$values = [];
    check('по умолчанию возможность выключена', !R::active());
    Config::$values = ['two_factor_required_groups' => ['Admins']];
    check('группы заданы - включена', R::active());
    Config::$values = ['two_factor_required_groups' => ['Admins'], 'two_factor_enabled' => false];
    check('второй фактор выключен целиком - требования нет', !R::active());

    echo PHP_EOL, '--- Проверка запроса ---', PHP_EOL;

    $login = static function (int $userId, array $groups, int $started = 1000) {
        $_SESSION = ['modx.user.contextTokens' => ['web' => $userId]];
        LogoutEverywhere::stamp($userId, $started);
        UserState::flush();
        FakeDb::resetCounts();

        return new UserStub($userId, $groups);
    };
    $enable = static function (int $userId): void {
        FakeDb::$tables[UserState::TABLE][$userId] = ['user_id' => $userId, 'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_enabled' => 1, 'totp_confirmed_at' => 1, 'totp_last_counter' => 0, 'backup_codes' => '[]'];
        UserState::flush();
    };

    FakeDb::reset();
    Config::$values = [];
    $user = $login(5, ['Admins']);
    check('групп нет - пускать', R::evaluate(new modX('web', $user), 'cabinet') === R::ALLOW);
    check('групп нет - ни групп, ни базы, ни записи в сессию', $user->memberCalls === 0 && FakeDb::$queries['select'] === 0 && !isset($_SESSION[R::KEY]));

    Config::$values = ['two_factor_required_groups' => ['Admins']];

    $user = $login(6, ['Users']);
    $modx = new modX('web', $user);
    check('вне группы - пускать', R::evaluate($modx, 'cabinet') === R::ALLOW);
    R::evaluate($modx, 'cabinet');
    R::evaluate($modx, 'profile');
    check('вне группы - группы читаются один раз', $user->memberCalls === 1, (string)$user->memberCalls);
    check('вне группы - база не читается', FakeDb::$queries['select'] === 0);
    check('запомнено «не требуется»', R::remembered(6, 1000) === R::NOT_REQUIRED);

    $user = $login(5, ['Admins']);
    $modx = new modX('web', $user);
    check('в группе без фактора - на подключение', R::evaluate($modx, 'cabinet') === R::SETUP);
    check('в группе без фактора - главная закрыта', R::evaluate($modx, '') === R::SETUP);
    check('страница подключения открыта', R::evaluate($modx, 'profile/two-factor') === R::ALLOW);
    check('форма включения открыта', R::evaluate($modx, 'profile/two-factor') === R::ALLOW);
    check('выход открыт', R::evaluate($modx, 'logout') === R::ALLOW);
    check('группы читаются один раз', $user->memberCalls === 1, (string)$user->memberCalls);
    check('запомнено «требуется»', R::remembered(5, 1000) === R::REQUIRED);

    $enable(5);
    FakeDb::resetCounts();
    check('подключил - пускать', R::evaluate($modx, 'cabinet') === R::ALLOW);
    check('запомнено «выполнено»', R::remembered(5, 1000) === R::MET);
    FakeDb::resetCounts();
    R::evaluate($modx, 'cabinet');
    check('после «выполнено» ни базы, ни групп', FakeDb::$queries['select'] === 0 && $user->memberCalls === 1);

    FakeDb::reset();
    $user = $login(5, ['Admins'], 2000);
    $modx = new modX('web', $user);
    $_SESSION[R::KEY] = ['user' => 5, 'since' => 1000, 'state' => R::MET];
    check('новый вход - запомненное от прошлого не годится', R::evaluate($modx, 'cabinet') === R::SETUP && $user->memberCalls === 1);
    $_SESSION[R::KEY] = ['user' => 9, 'since' => 2000, 'state' => R::NOT_REQUIRED];
    check('чужое запомненное не годится', R::evaluate($modx, 'cabinet') === R::SETUP);

    $user = $login(5, ['Admins']);
    Impersonation::start(1, 5, time());
    $_SESSION['modx.user.contextTokens']['mgr'] = 1;
    $modx = new modX('web', $user);
    check('менеджер под пользователем - пускать', R::evaluate($modx, 'cabinet') === R::ALLOW && $user->memberCalls === 0);

    $user = $login(5, ['Admins']);
    check('контекст mgr не проверяется', R::evaluate(new modX('mgr', $user), 'cabinet') === R::ALLOW && $user->memberCalls === 0);

    $user = $login(5, ['Admins']);
    unset($_SESSION['modx.user.contextTokens']['web']);
    check('гость - пускать без проверки', R::evaluate(new modX('web', $user), 'cabinet') === R::ALLOW && $user->memberCalls === 0);

    echo PHP_EOL, '--- Для страницы и выключения ---', PHP_EOL;

    $user = new UserStub(5, ['Admins']);
    check('в группе - обязателен', R::requiredFor($user));
    check('вне группы - нет', !R::requiredFor(new UserStub(6, ['Users'])));
    check('без пользователя - нет', !R::requiredFor(null));
    Config::$values = [];
    check('групп нет - нет', !R::requiredFor($user));

    echo PHP_EOL, '--- Отказ запросу, ждущему JSON ---', PHP_EOL;

    $output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --refuse-json 2>&1');
    $json = json_decode($output, true);
    check('JSON, а не HTML и не продолжение', is_array($json) && !str_contains($output, 'НЕ ОСТАНОВИЛСЯ'), substr($output, 0, 200));
    check('success = false, адрес подключения', is_array($json) && $json['success'] === false && str_ends_with((string)$json['redirect'], '/profile/two-factor'));
    check('есть сообщение', is_array($json) && is_string($json['message']) && $json['message'] !== '');

    echo PHP_EOL, '--- Настройка в поставке ---', PHP_EOL;

    require __DIR__ . '/../core/components/pbauth/src/Events/Dispatcher.php';
    $defaults = require __DIR__ . '/../core/components/pbauth/config/defaults.php';
    check('two_factor_required_groups по умолчанию пуст', ($defaults['two_factor_required_groups'] ?? null) === []);

    $handler = (string)file_get_contents(__DIR__ . '/../core/components/pbauth/src/Events/OnHandleRequest.php');
    check('проверка - последней в OnHandleRequest', preg_match('~SingleSession::check\(\$this->modx\);\s*RequiredTwoFactor::check\(\$this->modx\);~', $handler) === 1);

    $controller = (string)file_get_contents(__DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/TwoFactorController.php');
    check('disable() отказывает до подтверждения', preg_match('~RequiredTwoFactor::requiredFor\(\$user\).*?confirmOwner~s', $controller) === 1);

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
