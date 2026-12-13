<?php
/**
 * «Выйти на всех устройствах» без таблицы сессий.
 *
 * У пользователя - момент `sessions_valid_after`, у сессии - время входа.
 * Решение «закрыть или нет» - функция без MODX: она и проверяется таблицей
 * случаев. Затем проверка на каждом запросе на заглушках `modX` и
 * пользователя: закрывает устаревшую сессию, не трогает менеджера под
 * пользователем и контекст `mgr`, и вместе с «одним входом» читает строку
 * `pba_user_state` один раз. Пользователю без строки ничего не заводит.
 *
 * Базы нет: построитель запросов подменён таблицей в памяти
 * (`tests/fakes/user-state-db.php`), настройки - заглушкой Config.
 *
 *   php tests/logout-everywhere.php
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
    }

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

        public function isAuthenticated(string $context): bool
        {
            return isset($_SESSION['modx.user.contextTokens'][$context]);
        }

        public function removeSessionContext(string $context): void
        {
            unset($_SESSION['modx.user.contextTokens'][$context]);
        }
    }

    require __DIR__ . '/fakes/user-state-db.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/UserState.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/SingleSession.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/LogoutEverywhere.php';

    use Boshnik\PbAuth\Support\Config;
    use Boshnik\PbAuth\Support\LogoutEverywhere;
    use Boshnik\PbAuth\Support\SingleSession;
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

    echo '--- Закрыть ли сессию ---', PHP_EOL;

    check('порог 0 - никого не трогает', !LogoutEverywhere::shouldClose(100, 0, false));
    check('порог 0 и нет метки - тоже не трогает', !LogoutEverywhere::shouldClose(null, 0, false));
    check('нет метки - закрыть', LogoutEverywhere::shouldClose(null, 1000, false));
    check('метка раньше порога - закрыть', LogoutEverywhere::shouldClose(999, 1000, false));
    check('метка равна порогу - оставить', !LogoutEverywhere::shouldClose(1000, 1000, false));
    check('метка позже порога - оставить', !LogoutEverywhere::shouldClose(1001, 1000, false));
    check('менеджер под пользователем - оставить', !LogoutEverywhere::shouldClose(null, 1000, true));
    check('менеджер и метка раньше - оставить', !LogoutEverywhere::shouldClose(5, 1000, true));
    check('метка 0 - закрыть', LogoutEverywhere::shouldClose(0, 1, false));

    echo PHP_EOL, '--- Метка сессии ---', PHP_EOL;

    $_SESSION = [];
    check('метки нет - null', LogoutEverywhere::startedAt(7) === null);
    LogoutEverywhere::stamp(7, 1500);
    check('метка своего пользователя', LogoutEverywhere::startedAt(7) === 1500);
    check('метка чужого пользователя не годится', LogoutEverywhere::startedAt(8) === null);
    LogoutEverywhere::stamp(0, 1600);
    check('без пользователя метка не ставится', LogoutEverywhere::startedAt(7) === 1500);

    echo PHP_EOL, '--- Выйти везде ---', PHP_EOL;

    FakeDb::reset();
    UserState::flush();
    $_SESSION = [];

    LogoutEverywhere::revoke(7, 2000);
    check('порог записан', UserState::sessionsValidAfter(7) === 2000);
    check('текущая сессия получила то же время', LogoutEverywhere::startedAt(7) === 2000);
    check('и остаётся жить', !LogoutEverywhere::shouldClose(LogoutEverywhere::startedAt(7), UserState::sessionsValidAfter(7), false));
    check('без строки порог 0', UserState::sessionsValidAfter(99) === 0);

    echo PHP_EOL, '--- Проверка на каждом запросе ---', PHP_EOL;

    $login = static function (int $userId, ?int $started) {
        $_SESSION = ['modx.user.contextTokens' => ['web' => $userId, 'mgr' => 1], 'webValidated' => 1];
        if ($started !== null) {
            LogoutEverywhere::stamp($userId, $started);
        }
        UserState::flush();
        FakeDb::resetCounts();

        return new UserStub($userId);
    };

    Config::$values = [];
    FakeDb::reset();
    FakeDb::$tables[UserState::TABLE][7] = ['user_id' => 7, 'session_hash' => null, 'sessions_valid_after' => 2000];

    $user = $login(7, 1999);
    LogoutEverywhere::check(new modX('web', $user));
    check('вошедшая раньше - закрыта', !$user->isAuthenticated('web') && !isset($_SESSION['webValidated']));
    check('менеджерскую сессию не трогает', $user->isAuthenticated('mgr'));
    check('флаг для страницы входа', !empty($_SESSION[LogoutEverywhere::REVOKED]));
    check('метка снята', !isset($_SESSION[LogoutEverywhere::STARTED]));

    $user = $login(7, 2000);
    LogoutEverywhere::check(new modX('web', $user));
    check('вошедшая в момент нажатия - жива', $user->isAuthenticated('web'));

    $user = $login(7, null);
    LogoutEverywhere::check(new modX('web', $user));
    check('без метки - закрыта', !$user->isAuthenticated('web'));

    $user = $login(7, 1);
    SingleSession::exempt();
    LogoutEverywhere::check(new modX('web', $user));
    check('менеджер под пользователем - жив', $user->isAuthenticated('web'));

    $user = $login(7, 1);
    LogoutEverywhere::check(new modX('mgr', $user));
    check('контекст mgr не проверяется', $user->isAuthenticated('web') && FakeDb::$queries['select'] === 0);

    $user = $login(7, 1);
    Config::$values = ['logout_everywhere' => false];
    LogoutEverywhere::check(new modX('web', $user));
    check('logout_everywhere = false - ни проверки, ни запроса', $user->isAuthenticated('web') && FakeDb::$queries['select'] === 0);
    Config::$values = [];

    $user = $login(7, 1);
    unset($_SESSION['modx.user.contextTokens']['web']);
    LogoutEverywhere::check(new modX('web', $user));
    check('гость - без запроса', FakeDb::$queries['select'] === 0);

    echo PHP_EOL, '--- Один запрос к pba_user_state за запрос сайта ---', PHP_EOL;

    Config::$values = ['single_session' => true];
    FakeDb::$tables[UserState::TABLE][7] = ['user_id' => 7, 'session_hash' => UserState::hashSession('sid-1'), 'sessions_valid_after' => 2000];
    $user = $login(7, 2500);
    $modx = new modX('web', $user);
    LogoutEverywhere::check($modx);
    SingleSession::check($modx);
    check('обе проверки - один select', FakeDb::$queries['select'] === 1, 'select: ' . FakeDb::$queries['select']);

    Config::$values = [];
    $user = $login(42, null);
    LogoutEverywhere::check(new modX('web', $user));
    check('пользователь без строки: один select', FakeDb::$queries['select'] === 1);
    check('и ни одной записи', FakeDb::$queries['insert'] === 0 && FakeDb::$queries['update'] === 0);
    check('строка не заведена', !isset(FakeDb::$tables[UserState::TABLE][42]));
    check('сессия жива', $user->isAuthenticated('web'));

    echo PHP_EOL, '--- Настройки в поставке ---', PHP_EOL;

    require __DIR__ . '/../core/components/pbauth/src/Events/Dispatcher.php';
    $defaults = require __DIR__ . '/../core/components/pbauth/config/defaults.php';
    check('logout_everywhere включено', $defaults['logout_everywhere'] === true);
    check('logout_others_on_password_change включено', $defaults['logout_others_on_password_change'] === true);
    Config::$values = ['logout_everywhere' => false];
    check('без logout_everywhere смена пароля сессии не закрывает', !LogoutEverywhere::onPasswordChange());
    Config::$values = ['logout_others_on_password_change' => false];
    check('выключено отдельно', !LogoutEverywhere::onPasswordChange());
    Config::$values = [];
    check('по умолчанию закрывает', LogoutEverywhere::onPasswordChange());

    echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
    exit($fail === 0 ? 0 : 1);
}
