<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\Mail;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailLogin;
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

    /* ------------------------------------------------------------------ */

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
        Mail::to($email)
            ->subject(lang('auth.email_login_subject'))
            ->view('file:auth/chunks/email.emailLogin', [
                'username' => (string)$user->get('username'),
                'email' => $email,
                'link' => $this->modx->getOption('site_url') . 'login/email/' . $token,
                'code' => $code,
                'minutes' => (int)ceil(EmailLogin::ttl() / 60),
            ])
            ->send();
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
