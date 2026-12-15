<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\Mail;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailLogin;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\SecurityNotice;

/**
 * Вход из письма: почта → письмо со ссылкой и кодом → вход без пароля.
 *
 * Наследует LoginController ради того же пути, что после пароля:
 * checkIsBlocked(), проверки Support\WebLogin, затем второй фактор, если он
 * нужен. Вход из письма доказывает доступ к почте, а не к телефону, и второй
 * фактор не отменяет.
 *
 * Ответ на запрос одинаков для знакомой и незнакомой почты и для тех, кому
 * письмо не положено: всегда открывается страница кода. Иначе форма
 * отвечала бы на вопрос, кто зарегистрирован на сайте.
 *
 * Выключено (`email_login_enabled`) — каждый адрес отвечает 404, таблица не
 * читается.
 */
class EmailLoginController extends LoginController
{
    public const PENDING = 'pbauth.email_login';

    public function showRequest(Request $request)
    {
        $this->guardEnabled();

        return $this->page('auth', 'email_login', [
            'title' => lang('auth.email_login_title'),
            'redirect' => $this->requestedRedirect($request),
        ]);
    }

    public function request(Request $request)
    {
        $this->guardEnabled();

        $validated = $request->validate(Config::rules('email_login'));
        $email = trim((string)$validated['email']);

        // Как у сброса пароля: адрес защищает сайт от перебора почт, почта —
        // ящик от потока писем. Оба отказа одинаковы для любой почты.
        if ($this->throttled('pbauth_email_login_ip:' . $request->ip(), (int)Config::get('email_login_ip_limit', EmailLogin::DEFAULT_IP_LIMIT), 3600)
            || $this->throttled($this->emailLimitKey('pbauth_email_login', $email), (int)Config::get('email_login_limit', EmailLogin::DEFAULT_LIMIT), 3600)
        ) {
            return response()->error(lang('auth.email_login_limit_error'), [], 429);
        }

        $now = time();
        $expires = $now + EmailLogin::ttl();
        $id = 0;

        $user = $this->findEmailLoginUser($email);
        if ($user) {
            $issued = EmailLogin::issue(
                (int)$user->get('id'),
                (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
                SecurityNotice::clientIp(),
                $now,
                $expires
            );

            if ($issued !== null) {
                $id = $issued['id'];
                $this->sendEmailLoginMail($user, $email, $issued['token'], $issued['code']);
            }
        }

        $_SESSION[static::PENDING] = EmailLogin::pending($id, $email, $this->requestedRedirect($request), $expires);

        return response()->success('', route('pageEmailLoginCode'));
    }

    /**
     * «Проверьте почту». Без запроса в сессии — на страницу запроса.
     */
    public function showCode()
    {
        $this->guardEnabled();

        $pending = $this->pending();
        if (!$pending) {
            return redirect(route('pageEmailLogin'));
        }

        return $this->page('auth', 'email_login_code', [
            'title' => lang('auth.email_login_code_title'),
            'email' => (string)($pending['email'] ?? ''),
            'minutes' => (int)ceil(EmailLogin::ttl() / 60),
            'redirect' => (string)($pending['redirect'] ?? ''),
        ]);
    }

    /**
     * Код из письма. Принимается только в браузере, который запросил вход:
     * id запроса берётся из сессии, так что, зная одну почту, код не
     * подобрать. У пустышки (незнакомая почта) те же ответы и тот же предел,
     * промахи считаются в сессии.
     */
    public function code(Request $request)
    {
        $this->guardEnabled();

        $pending = $this->pending();
        if (!$pending) {
            return response()->error(lang('auth.email_login_code_expired'), [], 419);
        }

        $validated = $request->validate(Config::rules('email_login_code'));
        $code = (string)$validated['code'];
        $now = time();
        $max = EmailLogin::attempts();

        $row = null;
        if ((int)$pending['id'] > 0) {
            [$verdict, $row] = EmailLogin::useCode((int)$pending['id'], $code, $max, $now);
        } else {
            $verdict = EmailLogin::codeVerdict(EmailLogin::dummyRow($pending), $code, $now, $max);
            $_SESSION[static::PENDING]['attempts'] = (int)($pending['attempts'] ?? 0) + 1;
        }

        if ($verdict === EmailLogin::INVALID) {
            return response()->error('', [
                'code' => lang('auth.email_login_code_invalid'),
            ]);
        }

        unset($_SESSION[static::PENDING]);

        if ($verdict === EmailLogin::TOO_MANY) {
            return response()->error(lang('auth.email_login_code_too_many'), [], 429);
        }

        if ($verdict !== EmailLogin::LOGIN || $row === null) {
            return response()->error(lang('auth.email_login_code_expired'), [], 419);
        }

        $result = $this->emailSignIn((int)$row['user_id'], LoginLog::METHOD_EMAIL_CODE, (string)($pending['redirect'] ?? ''));
        if (isset($result['error'])) {
            return response()->error($result['error']);
        }

        return response()->success('', $result['redirect']);
    }

    /**
     * Ссылка из письма. В браузере, который запрашивал вход, — вход сразу; в
     * любом другом — страница с кнопкой «Войти» (POST confirm()): один GET
     * в чужом браузере ничего не тратит, и почтовый сканер ссылок не сожжёт
     * вход раньше человека. Уже вошедший уходит туда же, куда после входа,
     * и запрос не тратится.
     */
    public function link(string $token)
    {
        $this->guardEnabled();

        if ($this->signedIn()) {
            return redirect($this->redirectTo('login'));
        }

        $now = time();
        $row = EmailLogin::find($token);
        $pending = $this->pending();
        $verdict = EmailLogin::linkVerdict($row, (int)($pending['id'] ?? 0), $now);

        if ($verdict === EmailLogin::CONFIRM) {
            return $this->linkPage(['token' => $token]);
        }

        if ($verdict !== EmailLogin::LOGIN || !EmailLogin::consume((int)$row['id'], $now)) {
            return $this->linkPage(['link_invalid' => true]);
        }

        unset($_SESSION[static::PENDING]);

        $result = $this->emailSignIn((int)$row['user_id'], LoginLog::METHOD_EMAIL_LINK, (string)($pending['redirect'] ?? ''));
        if (isset($result['error'])) {
            return $this->linkPage(['link_error' => $result['error']]);
        }

        return redirect($result['redirect']);
    }

    /**
     * Кнопка «Войти» на странице ссылки, открытой в другом браузере.
     */
    public function confirm(Request $request)
    {
        $this->guardEnabled();

        if ($this->signedIn()) {
            return response()->success('', $this->redirectTo('login'));
        }

        $validated = $request->validate(Config::rules('email_login_confirm'));
        $token = (string)$validated['token'];

        $now = time();
        $row = EmailLogin::find($token);
        if (EmailLogin::linkVerdict($row, 0, $now) === EmailLogin::INVALID || !EmailLogin::consume((int)$row['id'], $now)) {
            return response()->error(lang('auth.email_login_link_invalid'));
        }

        // Запрос мог быть сделан и в этом браузере: его запись больше не нужна.
        $pending = $this->pending();
        $back = '';
        if ($pending && (int)($pending['id'] ?? 0) === (int)$row['id']) {
            $back = (string)($pending['redirect'] ?? '');
            unset($_SESSION[static::PENDING]);
        }

        $result = $this->emailSignIn((int)$row['user_id'], LoginLog::METHOD_EMAIL_LINK, $back);
        if (isset($result['error'])) {
            return response()->error($result['error']);
        }

        return response()->success('', $result['redirect']);
    }

    /* ------------------------------------------------------------------ */

    /**
     * Вход после потраченной ссылки или кода — тем же путём, что после
     * пароля (LoginController::startTwoFactorChallenge()): `OnBeforeWebLogin`,
     * блокировка и активность, `allowed_ip` и `allowed_days`, затем второй
     * фактор, если он нужен (с доверенными устройствами). «Запомнить меня»
     * этот вход не даёт. Возвращает ['redirect' => адрес] или
     * ['error' => текст отказа].
     */
    protected function emailSignIn(int $userId, string $method, string $back): array
    {
        $this->modx->lexicon->load('core:login');

        $user = $userId > 0 ? $this->modx->getObject($this->userClassKey, $userId) : null;
        if (!$user) {
            return ['error' => lang('auth.email_login_link_invalid')];
        }

        $attributes = $this->loginAttributes(false);

        $denial = $this->beforeWebLogin((string)$user->get('username'), '', $attributes);
        if ($denial !== null) {
            return ['error' => $denial];
        }

        if ($error = $this->checkIsBlocked($user)) {
            return ['error' => (string)$error];
        }

        if ($error = $this->userSettingsDenial($user, SecurityNotice::clientIp())) {
            return ['error' => $error];
        }

        $redirect = $this->emailLoginRedirect($user, $back);

        if ($this->requiresTwoFactor($user)) {
            return ['redirect' => $this->beginTwoFactor($user, $redirect, $attributes, $method)];
        }

        $this->authenticate($user, $attributes);
        $this->fireWebLogin($user, $attributes);
        $this->recordLogin($user, $method);

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user, 'email_login' => true]);

        return ['redirect' => $redirect ?: $this->redirectTo('login')];
    }

    /**
     * Куда после входа: адрес возврата из формы запроса (уже проверенный
     * SafeRedirect), иначе пусто — тогда `redirects.login`, как после пароля.
     * Сайт со своим правилом посадки переопределяет этот метод.
     */
    protected function emailLoginRedirect($user, string $back): string
    {
        return $this->safeRedirect($back);
    }

    protected function linkPage(array $data)
    {
        return $this->page('auth', 'email_login_link', $data + [
            'title' => lang('auth.email_login_link_title'),
            'token' => '',
            'link_invalid' => false,
            'link_error' => '',
        ]);
    }

    /**
     * Вошедший на сайт — и только он (см. SocialController::currentUser():
     * `$modx->user` на фронте подставляет менеджера).
     */
    protected function signedIn(): bool
    {
        $user = $this->modx->user;
        if (!$user || empty($user->id)) {
            return false;
        }

        return (bool)$user->isAuthenticated($this->modx->context->key ?: 'web');
    }

    /**
     * Запрос этого браузера, если он ещё жив.
     */
    protected function pending(): ?array
    {
        $pending = EmailLogin::livePending($_SESSION[static::PENDING] ?? null, time());
        if ($pending === null) {
            unset($_SESSION[static::PENDING]);
        }

        return $pending;
    }

    /**
     * Кому письмо положено: тот, кто может войти паролем. Профиль с этой
     * почтой ровно один (общая почта нескольких аккаунтов — не вход ни в
     * один, как у LoginController::findLoginUser()), пользователь активен,
     * то есть почту подтвердил, и не заблокирован.
     */
    protected function findEmailLoginUser(string $email)
    {
        if ($email === '') {
            return null;
        }

        $users = $this->profileUsers(['email' => $email]);
        if (count($users) !== 1) {
            return null;
        }

        $user = reset($users);

        return AccountAccess::check($user) === null ? $user : null;
    }

    protected function sendEmailLoginMail($user, string $email, string $token, string $code): void
    {
        $data = [
            'username' => (string)$user->get('username'),
            'email' => $email,
            'link' => $this->modx->getOption('site_url') . 'login/email/' . $token,
            'code' => $code,
            'minutes' => (int)ceil(EmailLogin::ttl() / 60),
        ];

        // После ответа: по задержке не должно быть видно, есть ли аккаунт.
        AfterResponse::run(static fn () => Mail::to($email)
            ->subject(lang('auth.email_login_subject'))
            ->view('file:auth/chunks/email.emailLogin', $data)
            ->send());
    }

    /**
     * Адрес возврата из формы запроса (`login_redirect_param`): только путь
     * внутри сайта, иначе пусто.
     */
    protected function requestedRedirect(Request $request): string
    {
        $param = Config::get('login_redirect_param');

        return empty($param) ? '' : $this->safeRedirect($request->get($param, ''));
    }

    protected function guardEnabled(): void
    {
        if (!EmailLogin::enabled()) {
            abort(404);
        }
    }
}
