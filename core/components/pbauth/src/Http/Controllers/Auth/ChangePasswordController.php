<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\PasswordLeak;
use Boshnik\PbAuth\Support\SecurityNotice;

class ChangePasswordController extends AuthController
{
    public function show()
    {
        return $this->page('profile', 'change_password', [
            'title' => lang('auth.change_password_title'),
            // Пароль этого входа нашёлся в утечках (Support\PasswordLeak).
            'password_leaked' => PasswordLeak::flagged($this->modx->user),
        ]);
    }

    public function changePassword(Request $request)
    {
        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $request->validate(Config::rules('change_password'));

        if (!$this->passwordAttemptAllowed($this->modx->user)) {
            return response()->error(lang('auth.password_confirm_too_many'), [], 429);
        }

        // Текущий пароль сверяется до проверки нового по базе утечек: наружу
        // ходим, только когда всё остальное в форме верно.
        if (!$this->modx->user->passwordMatches((string)$request->old_password)) {
            return $this->oldPasswordError();
        }

        $this->clearPasswordAttempts($this->modx->user);

        if ($leaked = $this->passwordLeakError((string)$request->password)) {
            return $leaked;
        }

        $changed = $this->modx->user->changePassword($request->password, $request->old_password);
        if (!$changed) {
            return $this->oldPasswordError();
        }

        // Пароль задан осознанно — значит пользователь больше не заперт в
        // соцсети и может отвязать последнюю.
        SocialAccounts::markPasswordless($this->modx->user, false);

        Dispatcher::fire(Dispatcher::AFTER_CHANGE_PASSWORD, ['user' => $this->modx->user]);
        $this->closeOtherSessions((int)$this->modx->user->get('id'));
        SecurityNotice::send($this->modx->user, SecurityNotice::PASSWORD_CHANGED);
        $this->recordLogin($this->modx->user, LoginLog::METHOD_PROFILE, LoginLog::PASSWORD_CHANGED);

        return response()->success(lang('auth.change_password_success'));
    }

    protected function oldPasswordError()
    {
        return response()->error('', [
            'old_password' => lang('auth.old_password_error'),
        ]);
    }
}
