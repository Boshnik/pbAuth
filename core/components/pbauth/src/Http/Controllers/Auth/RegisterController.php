<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\RateLimiter;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\AccountCleanup;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Recaptcha;
use Boshnik\PbAuth\Support\StaleRegistration;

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
        // Своя проверка - только если не проверяет PageBlocks: его middleware
        // уже потратил одноразовый токен, и второй запрос с ним всегда падает.
        $secret_key = (string)config('pbauth_recaptcha_secret_key');
        if (Recaptcha::ownCheckNeeded($secret_key, (string)config('pageblocks_recaptcha_secret_key'))) {
            $captcha = $request->input('g-recaptcha-response');
            $this->recaptchaIp = $request->ip();
            if (empty($captcha) || !is_string($captcha) || !$this->verifyRecaptcha($captcha, $secret_key)) {
                return response()->error(lang('auth.recaptcha_failed'));
            }
        }

        // Предварительно — до валидации и запросов в базу: упёршийся в предел
        // не должен стоить ни одной выборки.
        if ($this->registerLimitReached($request)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        // Отдельный мягкий предел на число попыток до валидации: без него
        // перебор логинов и почт через заведомо невалидный пароль не расходует
        // `register_ip_limit`.
        $limit = (int)Config::get('register_ip_limit', 0);
        if ($limit > 0 && $this->throttled('pbauth_register_probe_ip:' . $request->ip(), max(15, $limit * 5), 3600)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        // До валидации: правила уникальности (у сайта они могут быть свои)
        // иначе отвергли бы логин или почту, которые держит мёртвая заявка.
        $this->releaseStaleRegistrations((string)$request->input('username'), (string)$request->input('email'));

        $validated = $request->validate(Config::rules('register'));

        // После правил, до счёта попыток: отвергнутый пароль не должен
        // съедать человеку регистрацию из `register_ip_limit`.
        if ($leaked = $this->passwordLeakError((string)($validated['password'] ?? ''))) {
            return $leaked;
        }

        // Засчитывается регистрация, прошедшая проверку полей: форма с
        // ошибкой в адресе не должна съедать человеку попытку. Счёт атомарный,
        // поэтому параллельные запросы предел не проскочат.
        $limit = (int)Config::get('register_ip_limit', 0);
        if ($this->throttled($this->registerLimitKey($request), $limit, 3600)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        $user = $this->modx->newObject($this->userClassKey);
        $user->fromArray(array_merge($validated, [
            'class_key' => $user->class_key,
            'active' => 0,
        ]));
        $token = $this->issueVerifyToken($user);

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

    /**
     * Освобождает логин и почту от неподтверждённых аккаунтов с истёкшей
     * ссылкой подтверждения (StaleRegistration::removable()) и возвращает,
     * сколько удалено.
     *
     * Без этого регистрация на чужую почту без подтверждения навсегда
     * занимала адрес: настоящий владелец не мог зарегистрироваться, а
     * повторная ссылка или вход соцсетью отдали бы ему аккаунт с чужим
     * паролем. Перенесённых и заведённых не через pbAuth это не касается —
     * срока у их ссылки нет.
     */
    protected function releaseStaleRegistrations(string $username, string $email): int
    {
        $candidates = [];

        $username = trim($username);
        if ($username !== '' && $user = $this->modx->getObject($this->userClassKey, ['username' => $username])) {
            $candidates[(int)$user->get('id')] = $user;
        }

        $email = trim($email);
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            foreach ($this->modx->getIterator($this->profileClassKey, ['email' => $email]) as $profile) {
                if ($user = $profile->getOne('User')) {
                    $candidates[(int)$user->get('id')] = $user;
                }
            }
        }

        $removed = 0;
        foreach ($candidates as $id => $user) {
            if (!StaleRegistration::removable((bool)$user->get('active'), $user->get('remote_data'), time(), (bool)$user->get('sudo'))) {
                continue;
            }

            AccountCleanup::forget($id);
            if ($user->remove()) {
                $removed++;
                $this->modx->log(\modX::LOG_LEVEL_INFO, "[pbAuth] Удалён неподтверждённый аккаунт {$id} с истёкшей ссылкой: логин или почту заняла новая регистрация");
            }
        }

        return $removed;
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

    /**
     * Адрес посетителя для `remoteip` - из Request::ip(), то есть с учётом
     * доверенных прокси PageBlocks, а не голый REMOTE_ADDR. Свойством, а не
     * параметром: сигнатуру verifyRecaptcha() могли переопределить наследники.
     */
    protected string $recaptchaIp = '';

    protected function verifyRecaptcha(string $token, string $secret): bool
    {
        return Recaptcha::verify($token, $secret, $this->recaptchaIp);
    }
}
