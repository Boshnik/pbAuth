<?php
/**
 * Режим «менеджер под пользователем» (`Support\Impersonation`).
 *
 * Режим действует, только пока сходится всё: запись в сессии есть, на сайте
 * вошёл тот самый пользователь, токен `mgr` принадлежит тому самому менеджеру,
 * срок не вышел. Разошлось хоть что-то — проверка на каждом запросе закрывает
 * сессию сайта, и забытая вкладка не остаётся под чужой учётной записью.
 *
 *   php tests/impersonation.php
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
        public function __construct(public int $id, public string $username = '')
        {
        }

        public function get(string $key)
        {
            return $key === 'id' ? $this->id : ($key === 'username' ? $this->username : null);
        }

        public function removeSessionContext(string $context): void
        {
            if ((int)($_SESSION['modx.user.contextTokens'][$context] ?? 0) === $this->id) {
                unset($_SESSION['modx.user.contextTokens'][$context]);
            }
        }
    }

    function route(string $name): string
    {
        return $name === 'impersonateStop' ? '/impersonate/stop' : '/';
    }

    require __DIR__ . '/../core/components/pbauth/src/Support/SingleSession.php';
    require __DIR__ . '/../core/components/pbauth/src/Support/Impersonation.php';
    require __DIR__ . '/../core/components/pbauth/src/Events/Dispatcher.php';
}

namespace {

use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\SingleSession;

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
$record = ['manager' => 1, 'user' => 42, 'started' => $now - 600];

echo '--- Действует ли режим ---', PHP_EOL;

check('всё сходится', Impersonation::isActive($record, 42, 1, 7200, $now));
check('нет записи', !Impersonation::isActive(null, 42, 1, 7200, $now));
check('запись битая', !Impersonation::isActive(['manager' => 1, 'user' => 0, 'started' => $now], 42, 1, 7200, $now));
check('запись без времени', !Impersonation::isActive(['manager' => 1, 'user' => 42], 42, 1, 7200, $now));
check('на сайте другой пользователь', !Impersonation::isActive($record, 43, 1, 7200, $now));
check('на сайте гость', !Impersonation::isActive($record, 0, 1, 7200, $now));
check('в mgr другой менеджер', !Impersonation::isActive($record, 42, 2, 7200, $now));
check('менеджер вышел из панели', !Impersonation::isActive($record, 42, 0, 7200, $now));
check('срок истёк', !Impersonation::isActive($record, 42, 1, 600, $now));
check('секундой раньше срока ещё действует', Impersonation::isActive($record, 42, 1, 601, $now));
check('срок 0 - без срока', Impersonation::isActive(['manager' => 1, 'user' => 42, 'started' => 1], 42, 1, 0, $now));

echo PHP_EOL, '--- Запись в сессии ---', PHP_EOL;

$_SESSION = [];
Impersonation::start(1, 42, $now);
check('start() кладёт запись', Impersonation::record() === ['manager' => 1, 'user' => 42, 'started' => $now]);

Impersonation::start(1, 77, $now + 5);
check('повторный вход под другим заменяет запись', Impersonation::record() === ['manager' => 1, 'user' => 77, 'started' => $now + 5]);

$_SESSION['modx.user.contextTokens'] = ['mgr' => 1, 'web' => 77];
check('siteUserId() читает токен контекста', Impersonation::siteUserId('web') === 77);
check('siteUserId() не отдаёт менеджера за сайт', Impersonation::siteUserId('mgr') === 0);
check('managerId() читает токен mgr', Impersonation::managerId() === 1);

SingleSession::exempt();
Impersonation::forget();
check('forget() снимает запись', Impersonation::record() === null && !isset($_SESSION[Impersonation::KEY]));
check('forget() снимает пометку EXEMPT', !SingleSession::isExempt());
check('forget() не трогает токены', $_SESSION['modx.user.contextTokens'] === ['mgr' => 1, 'web' => 77]);

echo PHP_EOL, '--- Проверка на каждом запросе ---', PHP_EOL;

/** Сессия менеджера 1 под пользователем 42 на web. */
$impersonate = static function (int $started) use ($now): UserStub {
    $_SESSION = ['modx.user.contextTokens' => ['mgr' => 1, 'web' => 42]];
    SingleSession::exempt();
    Impersonation::start(1, 42, $started);

    return new UserStub(42, 'vasya');
};

Config::$values = [];
$user = $impersonate(time() - 60);
Impersonation::check(new modX('web', $user));
check('действующий режим не трогается', Impersonation::record() !== null && SingleSession::isExempt() && isset($_SESSION['modx.user.contextTokens']['web']));

$user = $impersonate(time() - 60);
Impersonation::check(new modX('mgr', new UserStub(1)));
check('запрос менеджера не проверяется', Impersonation::record() !== null);

$user = $impersonate(time() - 7201);
Impersonation::check(new modX('web', $user));
check('срок истёк: сессия сайта закрыта', !isset($_SESSION['modx.user.contextTokens']['web']));
check('срок истёк: mgr остался', ($_SESSION['modx.user.contextTokens']['mgr'] ?? 0) === 1);
check('срок истёк: запись и EXEMPT сняты', Impersonation::record() === null && !SingleSession::isExempt());

Config::$values = ['impersonate_ttl' => 0];
$user = $impersonate(1);
Impersonation::check(new modX('web', $user));
check('impersonate_ttl = 0: давний вход действует', Impersonation::record() !== null && isset($_SESSION['modx.user.contextTokens']['web']));
Config::$values = [];

$user = $impersonate(time() - 60);
unset($_SESSION['modx.user.contextTokens']['mgr']);
Impersonation::check(new modX('web', $user));
check('менеджер вышел из панели: сессия сайта закрыта', !isset($_SESSION['modx.user.contextTokens']['web']));
check('менеджер вышел из панели: запись снята', Impersonation::record() === null && !SingleSession::isExempt());

$impersonate(time() - 60);
$_SESSION['modx.user.contextTokens']['web'] = 43;
$other = new UserStub(43, 'petya');
Impersonation::check(new modX('web', $other));
check('на сайте другой: его сессия не тронута', ($_SESSION['modx.user.contextTokens']['web'] ?? 0) === 43);
check('на сайте другой: запись и EXEMPT сняты', Impersonation::record() === null && !SingleSession::isExempt());

$_SESSION = ['modx.user.contextTokens' => ['mgr' => 1, 'web' => 42], Impersonation::KEY => 'мусор'];
SingleSession::exempt();
Impersonation::check(new modX('web', new UserStub(42)));
check('битая запись снимается, сессию не трогаем', !isset($_SESSION[Impersonation::KEY]) && !SingleSession::isExempt() && isset($_SESSION['modx.user.contextTokens']['web']));

$_SESSION = ['modx.user.contextTokens' => ['web' => 42]];
Impersonation::check(new modX('web', new UserStub(42)));
check('без записи ничего не делает', ($_SESSION['modx.user.contextTokens']['web'] ?? 0) === 42);

echo PHP_EOL, '--- Данные для плашки ---', PHP_EOL;

$off = Impersonation::statusFor(null, false, '', '', 7200);
check('нет записи: не действует, всё пустое', $off === ['active' => false, 'id' => 0, 'username' => '', 'manager_id' => 0, 'started' => 0, 'expires' => 0, 'action' => '']);
check('запись есть, режим не действует: всё пустое', Impersonation::statusFor($record, false, 'vasya', '/x', 7200) === $off);

$on = Impersonation::statusFor($record, true, 'vasya', '/impersonate/stop', 7200);
check('действует: логин, id, адрес возврата', $on['active'] === true && $on['username'] === 'vasya' && $on['id'] === 42 && $on['action'] === '/impersonate/stop');
check('действует: менеджер и срок', $on['manager_id'] === 1 && $on['started'] === $now - 600 && $on['expires'] === $now - 600 + 7200);
check('срок 0: expires = 0', Impersonation::statusFor($record, true, 'vasya', '/x', 0)['expires'] === 0);

$user = $impersonate(time() - 60);
$status = Impersonation::status(new modX('web', $user));
check('status() в действующем режиме', $status['active'] && $status['username'] === 'vasya' && $status['id'] === 42 && $status['action'] === '/impersonate/stop');

$_SESSION['modx.user.contextTokens']['mgr'] = 2;
check('status() при чужом менеджере - не действует', Impersonation::status(new modX('web', $user))['active'] === false);

$_SESSION = ['modx.user.contextTokens' => ['web' => 42]];
check('status() у обычного пользователя - не действует', Impersonation::status(new modX('web', $user)) === $off);

echo PHP_EOL, '--- Возврат в админку: маршрут и настройки ---', PHP_EOL;

$root = __DIR__ . '/../core/components/pbauth/';
$routes = (string)file_get_contents($root . 'routes/impersonate.php');
check('POST /impersonate/stop с именем impersonateStop', (bool)preg_match("~Route::post\\('/impersonate/stop',\\s*Controllers::action\\('impersonate',\\s*'stop'\\)\\)(?:\\s*->withoutMiddleware\\([^)]+\\))?\\s*->name\\('impersonateStop'\\)~", $routes));
check('без middleware: права проверяет контроллер', !str_contains($routes, "middleware('auth')"));

$defaults = include $root . 'config/defaults.php';
check('impersonate_ttl по умолчанию 7200', ($defaults['impersonate_ttl'] ?? null) === 7200);
check('redirects.impersonate_stop по умолчанию пуст', ($defaults['redirects']['impersonate_stop'] ?? null) === '');
check('слушатели IMPERSONATE_STOPPED по умолчанию пусты', ($defaults['listeners'][\Boshnik\PbAuth\Events\Dispatcher::IMPERSONATE_STOPPED] ?? null) === []);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);

}
