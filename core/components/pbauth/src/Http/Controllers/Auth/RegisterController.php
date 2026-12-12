<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\RateLimiter;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\Config;

class RegisterController extends AuthController
{
    public function show()
    {
        return $this->page('auth', 'register', [
            'title' => lang('auth.register_title'),
        ]);
    }

    public function register(Request $request)
    {
        $secret_key = config('pbauth_recaptcha_secret_key');
        if (!empty($secret_key)) {
            $captcha = $request->input('g-recaptcha-response');
            if (empty($captcha) || !$this->verifyRecaptcha($captcha, $secret_key)) {
                return response()->error(lang('auth.recaptcha_failed'));
            }
        }

        // Предварительно — до валидации и запросов в базу: упёршийся в предел
        // не должен стоить ни одной выборки.
        if ($this->registerLimitReached($request)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        $validated = $request->validate(Config::rules('register'));

        // Засчитывается регистрация, прошедшая проверку полей: форма с
        // ошибкой в адресе не должна съедать человеку попытку. Счёт атомарный,
        // поэтому параллельные запросы предел не проскочат.
        $limit = (int)Config::get('register_ip_limit', 0);
        if ($this->throttled($this->registerLimitKey($request), $limit, 3600)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        $token = bin2hex(random_bytes(32));

        $user = $this->modx->newObject($this->userClassKey);
        $user->fromArray(array_merge($validated, [
            'class_key' => $user->class_key,
            'active' => 0,
            'remote_key' => $token,
        ]));

        $profile = $this->modx->newObject($this->profileClassKey);
        $profile->fromArray($validated);
        $user->addOne($profile, 'Profile');

        Dispatcher::fire(Dispatcher::USER_SAVING, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
            'action' => 'register',
        ]);

        if (!$user->save()) {
            return response()->error(lang('auth.register_error'));
        }

        $this->setUserGroups($user);

        Dispatcher::fire(Dispatcher::AFTER_REGISTER, [
            'user' => $user,
            'profile' => $profile,
            'validated' => $validated,
        ]);

        $this->sendNotificationEmail([
            'username' => $validated['username'],
            'email' => $validated['email'],
            'token' => $token,
        ]);

        return response()->success(lang('auth.register_success'));
    }

    protected function registerLimitKey(Request $request): string
    {
        return 'pbauth_register_ip:' . $request->ip();
    }

    /**
     * Выбран ли уже предел регистраций с этого адреса. Ничего не засчитывает —
     * годится и для того, чтобы сайт записал причину отказа в свой журнал.
     */
    protected function registerLimitReached(Request $request): bool
    {
        $limit = (int)Config::get('register_ip_limit', 0);

        return $limit > 0 && RateLimiter::tooManyAttempts($this->registerLimitKey($request), $limit);
    }

    protected function setUserGroups($user): void
    {
        foreach (Config::get('user_groups', []) as $group) {
            $user->joinGroup($group);
        }
    }

    protected function verifyRecaptcha(string $token, string $secret): bool
    {
        if (empty($secret) || empty($token)) {
            return false;
        }

        $url = 'https://www.google.com/recaptcha/api/siteverify';
        $data = [
            'secret' => $secret,
            'response' => $token,
            'remoteip' => $_SERVER['REMOTE_ADDR'] ?? null,
        ];

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));

        $response = curl_exec($ch);
        curl_close($ch);

        if (!$response) {
            return false;
        }

        $result = json_decode($response, true);
        return isset($result['success']) && $result['success'] === true && $result['score'] >= 0.5;
    }
}
