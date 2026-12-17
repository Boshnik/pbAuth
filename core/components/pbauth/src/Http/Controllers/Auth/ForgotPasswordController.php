<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\Mail;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Token;

/**
 * Восстановление пароля по ссылке из письма.
 *
 * Ответ одинаковый при любом исходе — как и у повторной отправки подтверждения.
 * Форма, которая отвечает по-разному на знакомый и незнакомый адрес, позволяет
 * перебором выяснить, кто зарегистрирован на сайте.
 */
class ForgotPasswordController extends AuthController
{
    public function show()
    {
        return $this->page('auth', 'forgot_password', [
            'title' => lang('auth.forgot_password_title'),
        ]);
    }

    public function forgotPassword(Request $request)
    {
        $validated = $request->validate(Config::rules('forgot_password'));

        // Сначала адрес, с которого спрашивают, потом почта: предел по почте
        // защищает ящик от потока писем, по адресу — сайт от перебора почт.
        // Оба отказа одинаковы для известной и неизвестной почты.
        if ($this->throttled('pbauth_forgot_ip:' . $request->ip(), (int)Config::get('forgot_password_ip_limit', 10), 3600)
            || $this->throttled($this->emailLimitKey('pbauth_forgot', $validated['email']), (int)Config::get('forgot_password_limit', 0), 3600)
        ) {
            return response()->error(lang('auth.forgot_password_limit_error'), [], 429);
        }

        if ($user = $this->findResettableUser($validated['email'])) {
            // В базу — хеш, в письмо — сам токен (см. Support\Token).
            $token = Token::generate();
            $expires = strtotime('+1 hour');

            $user->set('remote_key', Token::hash($token));
            $user->set('remote_data', json_encode(compact('expires')));
            $user->save();

            $homePage = $this->modx->getOption('site_url');
            $validated['username'] = $user->username;
            $validated['link'] = "{$homePage}reset-password/$token";

            $this->sendResetPasswordMail($validated);
        }

        return response()->success(lang('auth.forgot_password_success'));
    }

    /**
     * Кому вообще можно менять пароль по ссылке.
     *
     * Неподтверждённый аккаунт пропускаем: войти под ним всё равно нельзя, пока
     * не пройдено подтверждение почты, а `remote_key` у MODX один на оба случая
     * — выданная сейчас ссылка сброса убила бы ссылку подтверждения. Такому
     * пользователю нужна страница повторной отправки, а не эта.
     */
    /**
     * Письмо со ссылкой сброса - после ответа клиенту (Support\AfterResponse):
     * иначе известная почта отвечала бы на время SMTP-сессии дольше
     * неизвестной.
     */
    protected function sendResetPasswordMail(array $data): void
    {
        AfterResponse::run(static function () use ($data): void {
            $mail = Mail::to($data['email'], (string)($data['username'] ?? ''))
                ->subject(lang('auth.reset_password_subject'))
                ->view('file:auth/chunks/email.resetPassword', $data);
            if (method_exists($mail, 'context')) {
                $mail->context('pbauth.reset_password');
            }
            $mail->send();
        });
    }

    protected function findResettableUser(string $email)
    {
        $users = $this->profileUsers(['email' => $email]);
        if (count($users) !== 1) {
            return null;
        }

        $user = reset($users);

        return $user->get('active') ? $user : null;
    }
}
