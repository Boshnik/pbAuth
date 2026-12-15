<?php
/**
 * Кому можно открыть сессию и какой токен годится для сброса пароля.
 *
 * `AuthController::authenticate()` открывал сессию кому угодно, а через него
 * идут подтверждение почты, второй фактор, вход соцсетью и вход менеджера под
 * пользователем. Заблокированный с привязанной соцсетью входил. Правило теперь
 * одно — `Support\AccountAccess`, повторяющее `checkIsBlocked()` процессора
 * входа MODX.
 *
 * Сброс пароля принимал любой `remote_key`: и без срока, и истёкший (срок
 * смотрела только страница, а не POST), и токен подтверждения почты, который
 * лежит в том же поле. Правило — `Support\ResetToken`.
 *
 *   php tests/account-guards.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/AccountAccess.php';
require __DIR__ . '/../core/components/pbauth/src/Support/ResetToken.php';

use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\ResetToken;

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

$now = 1_800_000_000;

echo '--- AccountAccess ---', PHP_EOL;

$cases = [
    // имя => [active, blocked, blockedUntil, blockedAfter, requireActive, ожидание]
    'активный без блокировок' => [true, false, 0, 0, true, null],
    'неактивный' => [false, false, 0, 0, true, AccountAccess::INACTIVE],
    'неактивный, активность не требуется' => [false, false, 0, 0, false, null],
    'заблокирован вручную' => [true, true, 0, 0, true, AccountAccess::BLOCKED],
    'временная блокировка идёт' => [true, true, $now + 60, 0, true, AccountAccess::BLOCKED],
    'временная блокировка прошла' => [true, true, $now - 60, 0, true, null],
    'blockeduntil в будущем без флага' => [true, false, $now + 60, 0, true, AccountAccess::BLOCKED],
    'blockedafter наступил' => [true, false, 0, $now - 60, true, AccountAccess::BLOCKED],
    'blockedafter ещё впереди' => [true, false, 0, $now + 60, true, null],
    'заблокирован и неактивен — блокировка важнее' => [false, true, 0, 0, true, AccountAccess::BLOCKED],
    'заблокирован, активность не требуется' => [false, true, 0, 0, false, AccountAccess::BLOCKED],
];

foreach ($cases as $name => [$active, $blocked, $until, $after, $requireActive, $expected]) {
    $got = AccountAccess::denial($active, $blocked, $until, $after, $now, $requireActive);
    check($name, $got === $expected, 'вернулось ' . var_export($got, true));
}

echo PHP_EOL, '--- ResetToken ---', PHP_EOL;

check('свежий токен годится', ResetToken::usable(true, ['expires' => $now + 3600], $now));
check('токен строкой JSON тоже читается', ResetToken::usable(true, '{"expires":' . ($now + 3600) . '}', $now));
check('истёкший не годится', !ResetToken::usable(true, ['expires' => $now - 1], $now));
check('токен подтверждения почты (без срока) не годится', !ResetToken::usable(true, null, $now));
check('пустой remote_data не годится', !ResetToken::usable(true, [], $now));
check('мусор вместо remote_data не годится', !ResetToken::usable(true, 'not json', $now));
check('неактивному не годится', !ResetToken::usable(false, ['expires' => $now + 3600], $now));

echo PHP_EOL, '--- Контроллеры пользуются правилами ---', PHP_EOL;

$dir = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$read = static fn (string $name): string => (string) file_get_contents($dir . $name . 'Controller.php');

$auth = $read('Auth');
$reset = $read('ResetPassword');
$social = $read('Social');
$twoFactor = $read('TwoFactor');
$impersonate = $read('Impersonate');
$login = $read('Login');

check('authenticate() не открывает сессию без проверки', (bool) preg_match('/function authenticate\(\$user(?:, \?array \$attributes = null)?\): void\s*\{\s*if \(\$this->loginDenial\(\$user\) !== null\)/', $auth));
check('verifyEmail() проверяет блокировку', str_contains($auth, '$this->loginDenial($user, false) !== null'));
check('signIn() соцсети проверяет доступ до 2FA', (bool) preg_match('/function signIn\([^)]*\)\s*\{\s*if \(\$denial = \$this->loginDenial\(\$user\)\)/', $social));
check('второй фактор проверяет доступ', str_contains($twoFactor, '$denial = $this->loginDenial($user)'));
check('вход менеджера под пользователем — общая проверка', str_contains($impersonate, '$this->loginDenial($target) !== null'));

check('сброс: show() и POST через одну проверку', substr_count($reset, '$this->findUserByToken(') === 2);
check('сброс: проверка через ResetToken::usable()', str_contains($reset, 'ResetToken::usable('));
check('сброс: токен гасится', str_contains($reset, "\$user->set('remote_key', null);"));
check('сброс: токен гасится до входа', strpos($reset, "set('remote_key', null)") < strpos($reset, 'runProcessor('));
check('сброс: второй фактор не обходится', str_contains($reset, '$this->beginTwoFactor($user'));
check('сброс: сессия закрепляется', str_contains($reset, 'SingleSession::claim($user);'));

// Счёт вынесен в codeAttemptAllowed(): им же пользуется подтверждение кодом
// в профиле (выключение и перевыпуск кодов), см. tests/two-factor-confirm.php.
preg_match('~function codeAttemptAllowed\(.*?\n    }\n~s', $twoFactor, $attemptM);
preg_match('~public function verify\(.*?\n    }\n~s', $twoFactor, $verifyM);
$attempt = $attemptM[0] ?? '';
$verifyBody = $verifyM[0] ?? '';
check('2FA: счётчик по пользователю через RateLimiter', str_contains($attempt, 'RateLimiter::tooManyAttempts($key, $maxAttempts)') && str_contains($attempt, 'static::attemptsKey($user)'));
check('2FA: попытка засчитывается до сверки кода', str_contains($attempt, 'RateLimiter::hit(') && strpos($verifyBody, 'codeAttemptAllowed($user)') !== false && strpos($verifyBody, 'codeAttemptAllowed($user)') < strpos($verifyBody, 'TwoFactor::verify'));
check('2FA: верный код сбрасывает счётчик', str_contains($verifyBody, 'RateLimiter::clear(static::attemptsKey($user));'));
check('2FA: счётчика в сессии больше нет', !str_contains($twoFactor, "['attempts']"));
check('вход с 2FA: блокировка до пароля', strpos($login, '$this->checkIsBlocked($user)') < strpos($login, '->passwordMatches('));
preg_match('~function concealedDenial\(.*?\n    }\n~s', $login, $concealM);
$conceal = $concealM[0] ?? '';
check('отказ MODX при неверном пароле прячется за общим ответом', str_contains($conceal, '->passwordMatches($password)') && str_contains($conceal, '$this->invalidCredentials()'));
check('вход паролем: отказ процессора идёт через concealedDenial', str_contains($login, "\$this->concealedDenial(\$user, (string)\$request->password, (string)\$response->getMessage())"));
check('вход с 2FA: блокировка и allowed_ip через concealedDenial', substr_count($login, '$this->concealedDenial($user, (string)$request->password, (string)$error)') === 2);
check('вход с 2FA: неверный пароль считается', str_contains($login, '$this->failedLogin($user);'));

$defaults = (string) file_get_contents(__DIR__ . '/../core/components/pbauth/config/defaults.php');
check('настройка two_factor_lockout есть', (bool) preg_match("/'two_factor_lockout' => [1-9]\\d*,/", $defaults));

foreach (['ru', 'en', 'de', 'uk'] as $language) {
    $strings = include __DIR__ . "/../core/components/pbauth/lang/{$language}/auth.php";

    check(
        "сообщения переведены: {$language}",
        !empty($strings['account_blocked']) && !empty($strings['account_inactive']),
        'ключа нет - наружу уедет само имя ключа'
    );
}

echo PHP_EOL, $fail === 0
    ? 'Все проверки прошли'
    : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
