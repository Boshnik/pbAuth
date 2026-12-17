<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\ResetToken;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\SingleSession;
use Boshnik\PbAuth\Support\Token;

class ResetPasswordController extends AuthController
{
    public function show(string $token)
    {
        if (!$this->findUserByToken($token)) {
            return redirect(route('pageForgotPassword'));
        }

        return $this->page('auth', 'reset_password', [
            'title' => lang('auth.reset_password_title'),
            'token' => $token,
        ]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate(Config::rules('reset_password'));

        $user = $this->findUserByToken((string)$request->token);
        if (!$user) {
            return response()->error(lang('auth.invalid_token'));
        }

        // Заблокированному пароль не меняем и уведомления не шлём.
        if ($this->loginDenial($user) !== null) {
            return response()->error(lang('auth.account_blocked'), [], 403);
        }

        // Токен найден, но ещё не погашен: со слитым паролем ссылка остаётся
        // годной, и человек пробует другой.
        if ($leaked = $this->passwordLeakError((string)$request->password)) {
            return $leaked;
        }

        // Токен гасится вместе со сменой пароля, до входа: ссылка из письма
        // срабатывает один раз, даже если дальше вход не состоится.
        $user->set('password', $request->password);
        $user->set('remote_key', null);
        $user->set('remote_data', null);
        $user->save();

        // Пароль задан осознанно — значит пользователь больше не заперт в
        // соцсети и может отвязать последнюю.
        SocialAccounts::markPasswordless($user, false);

        Dispatcher::fire(Dispatcher::AFTER_RESET_PASSWORD, ['user' => $user]);
        SecurityNotice::send($user, SecurityNotice::PASSWORD_RESET);
        // Прежний пароль мог быть у чужого: его сессии закрываются. Вход ниже
        // получит метку позже этого момента и останется жить.
        $this->closeOtherSessions((int)$user->get('id'));
        $this->recordLogin($user, LoginLog::METHOD_RESET_PASSWORD, LoginLog::PASSWORD_CHANGED);

        // Ссылка из письма доказывает доступ к почте, а не к телефону: второй
        // фактор сброс пароля не отменяет.
        if ($this->requiresTwoFactor($user)) {
            $attributes = $this->loginAttributes(true);
            $denial = $this->beforeWebLogin((string)$user->get('username'), '', $attributes);
            if ($denial !== null) {
                return response()->error($denial);
            }
            if ($error = $this->userSettingsDenial($user, $request->ip())) {
                return response()->error($error);
            }

            return response()->success('', $this->beginTwoFactor($user, $this->redirectTo('reset_password'), $attributes));
        }

        $response = $this->modx->runProcessor($this->getProccesorPath('login'), [
            'username' => $user->username,
            'password' => $request->password,
            'rememberme' => true,
            'login_context' => $this->modx->context->key ?? 'web',
            'add_contexts' => implode(',', $this->getContexts()),
        ]);

        if ($response->isError()) {
            return $this->getProcessorError($response);
        }

        // Процессор MODX про наш учёт сессий не знает — закрепляем сами.
        Impersonation::forget();
        $this->regenerateSession();
        SingleSession::claim($user);
        LogoutEverywhere::stamp((int)$user->get('id'));
        $this->recordLogin($user, LoginLog::METHOD_RESET_PASSWORD);

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user, 'reset_password' => true]);

        return response()->success('', $this->redirectTo('reset_password'));
    }

    /**
     * Пользователь, чей `remote_key` годится как токен сброса: найден, активен
     * и срок ссылки не вышел (см. ResetToken). Токен подтверждения почты лежит
     * в том же поле, но без срока, и сюда не проходит. В базе — хеш токена;
     * токены, выданные открытым текстом до этого, не принимаются: ссылка
     * сброса и так живёт час.
     */
    protected function findUserByToken(string $token)
    {
        if ($token === '') {
            return null;
        }

        $user = $this->modx->getObject($this->userClassKey, ['remote_key' => Token::hash($token)]);
        if (!$user || !ResetToken::usable((bool)$user->get('active'), $user->get('remote_data'), time())) {
            return null;
        }

        return $user;
    }
}
