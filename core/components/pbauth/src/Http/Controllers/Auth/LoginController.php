<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\PasswordLeak;
use Boshnik\PbAuth\Support\SingleSession;

class LoginController extends AuthController
{
    /** Заглушка bcrypt для выравнивания времени ответа при неизвестном логине. */
    protected const DUMMY_HASH = '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';

    public function show(Request $request)
    {
        return $this->page('auth', 'login', [
            'title' => lang('auth.login_title'),
            'redirect' => $this->requestedRedirect($request),
        ]);
    }

    public function login(Request $request)
    {
        // Попытки с одного адреса — все, удачные и нет: перебор паролей по
        // разным аккаунтам блокировка MODX по `failedlogincount` не видит.
        if ($this->throttled('pbauth_login_attempts_ip:' . $request->ip(), (int)Config::get('login_ip_limit', 20), (int)Config::get('login_ip_window', 300))) {
            return response()->error(lang('auth.login_rate_limited'), [], 429);
        }

        $request->validate(Config::rules('login'));

        $user = $this->findLoginUser((string)$request->username);
        if (!$user) {
            // Холостая сверка пароля выравнивает время ответа: без неё по
            // задержке (1 мс против ~80 мс) видно, есть ли такой аккаунт.
            password_verify((string)$request->password, static::DUMMY_HASH);

            return $this->invalidCredentials();
        }

        $request->username = $user->username;

        if ($this->requiresTwoFactor($user)) {
            return $this->startTwoFactorChallenge($user, $request);
        }

        $response = $this->modx->runProcessor($this->getProccesorPath('login'), [
            'username' => $request->username,
            'password' => $request->password,
            'rememberme' => $request->remember ?? false,
            'login_context' => $this->modx->context->key ?? 'web',
            'add_contexts' => implode(',', $this->getContexts()),
        ]);

        if ($response->isError()) {
            if ($this->isWrongPassword($response)) {
                $this->recordLogin($user, LoginLog::METHOD_PASSWORD, LoginLog::LOGIN_FAILED);

                return $this->invalidCredentials();
            }

            return $this->concealedDenial($user, (string)$request->password, (string)$response->getMessage())
                ?? $this->getProcessorError($response);
        }

        // Обычный вход идёт через процессор MODX, а он про наш учёт сессий не
        // знает — закрепляем сами. Режим менеджера под пользователем, если
        // сессия в нём была, к этому входу не относится.
        Impersonation::forget();
        $this->regenerateSession();
        SingleSession::claim($user);
        LogoutEverywhere::stamp((int)$user->get('id'));
        $this->recordLogin($user, LoginLog::METHOD_PASSWORD);
        // Пароль на руках только сейчас. Проверка идёт после ответа клиенту:
        // результат нужен только на страницах профиля и вход не задерживает.
        $plainPassword = (string)$request->password;
        AfterResponse::run(static fn () => PasswordLeak::checkOnLogin($user, $plainPassword));

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user]);

        return response()->success('', $this->loginRedirect($request));
    }

    /**
     * Кого пытаются впустить: логин, затем почта, затем телефон.
     *
     * Почта и телефон у перенесённых аккаунтов бывают общими на несколько
     * профилей. Первый попавшийся из них — это вход в чужой аккаунт, поэтому
     * неоднозначное значение считается ненайденным: войти можно логином или
     * восстановив пароль. Профили без пользователя (остались от удалённых) в
     * счёт не идут — войти под ними всё равно нельзя.
     */
    protected function findLoginUser(string $login)
    {
        if ($login === '') {
            return null;
        }

        $user = $this->modx->getObject($this->userClassKey, ['username' => $login]);
        if ($user) {
            return $user;
        }

        $byEmail = $this->profileUsers(['email' => $login]);
        if ($byEmail) {
            return count($byEmail) === 1 ? reset($byEmail) : null;
        }

        return $this->findByPhone($login);
    }

    /**
     * Один ответ на «нет такого пользователя» и «пароль не подошёл»: то же
     * поле, тот же текст. Иначе форма входа отвечала бы на вопрос, есть ли на
     * сайте такой логин, почта или телефон.
     */
    protected function invalidCredentials()
    {
        return response()->error('', [
            'password' => lang('auth.login_invalid'),
        ]);
    }

    /**
     * Процессор MODX отвечает на неверный пароль готовой строкой, а не кодом,
     * поэтому узнаём его по тексту. Блокировку и неактивность он сообщает
     * другими строками, и они уходят человеку как есть.
     */
    protected function isWrongPassword($response): bool
    {
        $this->modx->lexicon->load('core:login');

        $message = (string)$response->getMessage();

        return $message !== '' && in_array($message, [
            $this->modx->lexicon('login_username_password_incorrect'),
            $this->modx->lexicon('login_cannot_locate_account'),
        ], true);
    }

    /**
     * Телефоны в базе лежат одними цифрами, а вводят их как угодно: со знаком
     * плюс, пробелами, скобками. Сравниваем нормализованное с нормализованным,
     * иначе «+373 60 41 34 13» не находит собственную запись `37360413413`.
     *
     * Короткий ввод по телефону не ищем вовсе: среди легаси-записей есть обрывки
     * вроде `998` и одиночные пробелы, и по ним нашёлся бы чужой профиль. Номер
     * на двух и больше аккаунтах тоже не годится — см. findLoginUser().
     */
    protected function findByPhone(?string $value)
    {
        $digits = preg_replace('/\D+/', '', (string)$value);

        if (strlen((string)$digits) < 7) {
            return null;
        }

        $users = $this->profileUsers(['phone' => $digits]);

        return count($users) === 1 ? reset($users) : null;
    }

    /**
     * Нужен ещё код: сессию не открываем.
     *
     * Процессор входа MODX здесь не годится — он сразу логинит. Поэтому то, что
     * сделал бы он, повторяем сами и в том же порядке (`Security/Login.php`):
     * `OnBeforeWebLogin` (обработчик может запретить вход или поправить
     * атрибуты), блокировка и активность, настройки пользователя `allowed_ip` и
     * `allowed_days`, потом пароль, а неверный пароль идёт в
     * `failedlogincount`, иначе у аккаунта со вторым фактором пароль можно
     * было бы перебирать без блокировки. В сессии остаются id, срок ожидания и
     * атрибуты входа — «запомнить меня» доезжает до сессии после кода. Ни
     * пароля, ни открытого контекста до верного кода.
     */
    protected function startTwoFactorChallenge($user, Request $request)
    {
        $this->modx->lexicon->load('core:login');

        $attributes = $this->loginAttributes((bool)($request->remember ?? false));

        $denial = $this->beforeWebLogin((string)$request->username, (string)$request->password, $attributes);
        if ($denial !== null) {
            return response()->error($denial);
        }

        if ($error = $this->checkIsBlocked($user)) {
            return $this->concealedDenial($user, (string)$request->password, (string)$error)
                ?? response()->error('', [
                    'username' => $error,
                ]);
        }

        if ($error = $this->userSettingsDenial($user, $request->ip())) {
            return $this->concealedDenial($user, (string)$request->password, (string)$error)
                ?? response()->error('', [
                    'username' => $error,
                ]);
        }

        if (!$user->passwordMatches($request->password)) {
            $this->failedLogin($user);
            $this->recordLogin($user, LoginLog::METHOD_PASSWORD, LoginLog::LOGIN_FAILED);

            return $this->invalidCredentials();
        }

        // Здесь, а не после кода: дальше пароля в запросе уже не будет.
        $plainPassword = (string)$request->password;
        AfterResponse::run(static fn () => PasswordLeak::checkOnLogin($user, $plainPassword));

        return response()->success('', $this->beginTwoFactor($user, $this->loginRedirect($request), $attributes));
    }

    /**
     * Копия `checkIsBlocked()` процессора входа MODX вместе с его побочными
     * действиями: по достижении `failed_login_attempts` блокирует на
     * `blocked_minutes`, истёкшую временную блокировку снимает.
     */
    protected function checkIsBlocked($user)
    {
        if (!$user->get('active')) {
            return $this->modx->lexicon('login_user_inactive');
        }

        $profile = $user->getOne('Profile');
        if (!$profile) {
            return false;
        }

        $maxAttempts = (int)$this->modx->getOption('failed_login_attempts');
        if ($maxAttempts > 0 && (int)$profile->get('failedlogincount') >= $maxAttempts) {
            $profile->set('failedlogincount', 0);
            $profile->set('blocked', 1);
            $profile->set('blockeduntil', time() + (60 * (int)$this->modx->getOption('blocked_minutes')));
            $profile->save();

            return $this->modx->lexicon('login_blocked_too_many_attempts');
        }

        if ($profile->get('blocked')) {
            if ($profile->get('blockeduntil') > time()) {
                return $this->modx->lexicon('login_blocked_error');
            } elseif ($profile->get('blockeduntil') != 0) {
                $profile->set('failedlogincount', 0);
                $profile->set('blocked', 0);
                $profile->save();
            } else {
                return $this->modx->lexicon('login_blocked_admin');
            }
        }

        if ($profile->get('blockedafter') > 0 && $profile->get('blockedafter') < time()) {
            $profile->set('failedlogincount', 0);
            $profile->set('blocked', 1);
            $profile->save();

            return $this->modx->lexicon('login_blocked_error');
        }

        return false;
    }

    /**
     * Отказ до проверки пароля - неактивный, заблокированный, вне `allowed_ip`
     * - процессор MODX сообщает своим текстом, и по нему было видно, что
     * аккаунт с таким логином есть и в каком он состоянии, без знания пароля.
     * Поэтому пароль сверяем сами: неверный - тот же ответ, что и всегда.
     * Тому, кто знает пароль, причину называем: неактивному - что почту надо
     * подтвердить, остальным - текстом MODX как есть (null).
     *
     * failedlogincount здесь не растёт: заблокированному он ни к чему, а
     * неактивного блокировка MODX и раньше не считала.
     */
    protected function concealedDenial($user, string $password, string $error)
    {
        if (!$user->passwordMatches($password)) {
            $this->recordLogin($user, LoginLog::METHOD_PASSWORD, LoginLog::LOGIN_FAILED);

            return $this->invalidCredentials();
        }

        $this->modx->lexicon->load('core:login');

        if ($error === $this->modx->lexicon('login_user_inactive')) {
            return response()->error(
                lang('auth.login_inactive', ['resend' => route('pageResendVerification')]),
                ['username' => lang('auth.account_inactive')]
            );
        }

        return null;
    }

    protected function failedLogin($user): void
    {
        $profile = $user->getOne('Profile');
        if (!$profile) {
            return;
        }

        $profile->set('failedlogincount', (int)$profile->get('failedlogincount') + 1);
        $profile->save();

        $_SESSION['login_failed'] = (int)($_SESSION['login_failed'] ?? 0) + 1;
    }

    /**
     * Процессор снимает с сессии только контексты сайта, которые ему назвали,
     * и только принадлежащие этому пользователю: токен `mgr` в той же сессии
     * остаётся, и менеджер, вышедший с сайта из-под пользователя, в панели
     * остаётся вошедшим. Дополнительные контексты называются те же, что при
     * входе, — иначе в них пользователь так и остался бы вошедшим.
     */
    public function logout()
    {
        $user = $this->modx->user;
        $this->modx->runProcessor($this->getProccesorPath('logout'), [
            'login_context' => $this->modx->context->key ?? 'web',
            'add_contexts' => implode(',', array_diff($this->getContexts(), ['mgr'])),
        ]);

        Impersonation::forget();

        Dispatcher::fire(Dispatcher::AFTER_LOGOUT, ['user' => $user]);

        $target = $this->redirectTo('logout');

        return request()->expectsJson() ? response()->success('', $target) : redirect($target);
    }

    /**
     * Форма может попросить вернуть пользователя туда, откуда его завернули на
     * вход. Принимается только путь внутри сайта (см. SafeRedirect), иначе
     * форма стала бы открытым редиректом.
     */
    protected function loginRedirect(Request $request): string
    {
        $default = $this->redirectTo('login');
        $param = Config::get('login_redirect_param');

        if (empty($param)) {
            return $default;
        }

        return $this->safeRedirect($request->get($param, '')) ?: $default;
    }
}
