<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\Config;

/**
 * Повторная отправка ссылки для подтверждения почты.
 *
 * Ответ одинаковый при любом исходе: и когда письмо ушло, и когда такого адреса
 * нет, и когда он давно подтверждён. Иначе форма превратилась бы в способ
 * проверять, зарегистрирован ли адрес на сайте, — перебором.
 */
class ResendVerificationController extends AuthController
{
    public function show()
    {
        $data = [
            'title' => lang('auth.resend_verification_title'),
        ];

        // Сюда приводит устаревшая ссылка подтверждения (verifyEmail()).
        if (!empty($_SESSION[static::VERIFY_EXPIRED])) {
            unset($_SESSION[static::VERIFY_EXPIRED]);
            $data['notice_message'] = lang('auth.verify_email_expired');
        }

        return $this->page('auth', 'resend_verification', $data);
    }

    public function resend(Request $request)
    {
        $validated = $request->validate(Config::rules('resend_verification'));

        // Как у восстановления пароля: предел по адресу запроса и по почте,
        // отказ одинаков для известной и неизвестной почты.
        if ($this->throttled('pbauth_resend_ip:' . $request->ip(), (int)Config::get('resend_verification_ip_limit', 10), 3600)
            || $this->throttled($this->emailLimitKey('pbauth_resend', $validated['email']), (int)Config::get('resend_verification_limit', 0), 3600)
        ) {
            return response()->error(lang('auth.resend_verification_limit_error'), [], 429);
        }

        $user = $this->findPendingUser($validated['email']);

        if ($user) {
            // Новый токен со свежим сроком: прежняя ссылка из письма
            // перестаёт работать, а срок подтверждения продлевается.
            $token = $this->issueVerifyToken($user);
            $user->save();

            $this->sendNotificationEmail([
                'username' => $user->username,
                'email' => $validated['email'],
                'token' => $token,
            ]);

            Dispatcher::fire(Dispatcher::AFTER_RESEND_VERIFICATION, [
                'user' => $user,
                'email' => $validated['email'],
            ]);
        }

        return response()->success(lang('auth.resend_verification_success'));
    }

    /**
     * Пользователь, которому подтверждение ещё нужно. Активный аккаунт не
     * возвращаем: у него подтверждать нечего, а новый remote_key сломал бы уже
     * запрошенный сброс пароля.
     */
    protected function findPendingUser(string $email)
    {
        $profile = $this->modx->getObject($this->profileClassKey, ['email' => $email]);
        if (!$profile) {
            return null;
        }

        $user = $profile->getOne('User');
        if (!$user || $user->get('active')) {
            return null;
        }

        return $user;
    }
}
