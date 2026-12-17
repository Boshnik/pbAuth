<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Models\PbaSocialAccount;
use Boshnik\PbAuth\Social\AbstractDriver;
use Boshnik\PbAuth\Social\DriverRegistry;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Social\SocialUser;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\Avatar;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\SocialState;
use Boshnik\PbAuth\Support\TwoFactor;

/**
 * Вход и регистрация через сторонние службы.
 *
 * Главное правило здесь — **связывание только по подтверждённой почте**. Если
 * провайдер не ручается, что адрес принадлежит вошедшему, совпадение почты
 * ничего не доказывает: достаточно завести у такого провайдера аккаунт с чужим
 * адресом, чтобы забрать чужой профиль на сайте. В этом случае человека просят
 * войти паролем и привязать сеть уже изнутри профиля.
 */
class SocialController extends AuthController
{
    public const STATE = 'pbauth.social';
    public const PENDING = 'pbauth.social_pending';

    /**
     * Провайдер текущего входа — для журнала. Свойством, а не параметром
     * signIn(): сайты переопределяют signIn() с прежней сигнатурой.
     */
    protected string $socialProvider = '';

    /**
     * Уводим к провайдеру.
     */
    public function redirect(string $provider, Request $request)
    {
        $driver = $this->driver($provider);
        $current = $this->currentUser();

        if ($current && $this->impersonationDenial() !== null) {
            return $this->fail('auth.impersonation_forbidden');
        }

        $state = bin2hex(random_bytes(16));
        $verifier = '';
        if ($driver instanceof AbstractDriver && $driver->supportsPkce()) {
            $verifier = AbstractDriver::generateCodeVerifier();
            $driver->setPkceVerifier($verifier);
        }

        $_SESSION[static::STATE] = [
            'state' => $state,
            'provider' => $provider,
            // Привязка к уже открытому аккаунту или вход — от этого зависит,
            // что делать с найденным профилем.
            'intent' => $current ? 'link' : 'login',
            'redirect' => $this->safeRedirect($request->get('redirect', '')),
            'code_verifier' => $verifier,
            'expires' => time() + 600,
        ];

        $url = $driver->redirectUrl($this->callbackUrl($provider), $state);

        // Провайдер без перенаправления (Telegram) начинается с виджета на
        // странице входа — уводить некуда.
        if ($url === '') {
            return redirect(route('pageLogin'));
        }

        return redirect($url);
    }

    /**
     * Вернулись от провайдера.
     */
    public function callback(string $provider, Request $request)
    {
        $driver = $this->driver($provider);
        $params = $request->all();

        // Провайдеры с `response_mode=form_post` (Sign in with Apple) присылают
        // ответ кросс-доменным POST. При стандартном для MODX cookie сессии
        // `SameSite=Lax` браузер не отправляет PHPSESSID в кросс-доменном POST,
        // и `$_SESSION[STATE]` оказывается пуст. Перекладываем payload на 60 сек.
        // в кэш MODX и возвращаем 303 на top-level GET того же callback —
        // браузер шлёт сессионную cookie, и проверка state идёт штатно.
        if ($driver instanceof AbstractDriver && $driver->usesFormPost()) {
            $handoff = (string)($params['handoff'] ?? '');
            if ($handoff !== '' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET') {
                $restored = $this->takeFormPostHandoff($provider, $handoff);
                if ($restored === null) {
                    return $this->fail('auth.social_state_error');
                }
                $params = $restored;
            } elseif (
                strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST'
                && empty($_SESSION[static::STATE])
                && !empty($params['code'])
                && !empty($params['state'])
            ) {
                $token = $this->storeFormPostHandoff($provider, $params);
                if ($token !== null) {
                    return redirect($this->callbackUrl($provider) . '?handoff=' . rawurlencode($token), 303);
                }
            }
        }

        // Без метки, привязанной к сессии, чужой сайт мог бы подсунуть свой код
        // авторизации или свои подписанные данные Telegram и привязать свой
        // аккаунт к сессии нашего пользователя. У провайдеров с
        // перенаправлением метка одноразовая и выдаётся при уходе к ним; у
        // Telegram подпись доказывает только, что данные выдал Telegram, а
        // метку выдаёт страница с виджетом (см. SocialState).
        if ($driver->isRedirectBased()) {
            $pending = $_SESSION[static::STATE] ?? null;
            unset($_SESSION[static::STATE]);

            if (!is_array($pending)
                || ($pending['expires'] ?? 0) < time()
                || ($pending['provider'] ?? '') !== $provider
                || !hash_equals((string)($pending['state'] ?? ''), (string)($params['state'] ?? ''))
            ) {
                return $this->fail('auth.social_state_error');
            }
        } else {
            if (!SocialState::verify($params['state'] ?? null)) {
                return $this->fail('auth.social_state_error');
            }

            // Слот перенаправления здесь нужен только ради адреса возврата,
            // если человек пришёл через `/auth/telegram?redirect=…`.
            $pending = $_SESSION[static::STATE] ?? null;
            if (is_array($pending) && ($pending['provider'] ?? '') === $provider && ($pending['expires'] ?? 0) >= time()) {
                unset($_SESSION[static::STATE]);
            } else {
                $pending = null;
            }
        }

        if ($driver instanceof AbstractDriver && $driver->supportsPkce() && !empty($pending['code_verifier'])) {
            $driver->setPkceVerifier((string)$pending['code_verifier']);
        }

        $socialUser = $driver->user($params, $this->callbackUrl($provider));
        if (!$socialUser || $socialUser->id === '') {
            return $this->fail('auth.social_failed');
        }

        $intent = $driver->isRedirectBased()
            ? (string)($pending['intent'] ?? 'login')
            : ($this->currentUser() ? 'link' : 'login');
        $redirect = $pending['redirect'] ?? '';

        return $this->resolve($provider, $socialUser, $intent, $redirect);
    }

    /**
     * Кого пускать и куда.
     */
    protected function resolve(string $provider, SocialUser $socialUser, string $intent, string $redirect)
    {
        $this->socialProvider = $provider;
        $current = $this->currentUser();

        // Намерение на старте OAuth должно совпадать с текущим состоянием
        // сессии: иначе вход в другой вкладке молча превратился бы в привязку.
        if (($intent === 'link' && !$current) || ($intent === 'login' && $current)) {
            return $this->fail('auth.social_state_error');
        }

        if ($current && $this->impersonationDenial() !== null) {
            return $this->fail('auth.impersonation_forbidden');
        }

        $account = $this->findLiveAccount($provider, $socialUser->id);

        // Аккаунт уже за кем-то закреплён.
        if ($account) {
            if ($current && (int)$account->user_id !== (int)$current->id) {
                return $this->fail('auth.social_taken');
            }

            $user = $current ?: $this->modx->getObject($this->userClassKey, (int)$account->user_id);
            if (!$user) {
                return $this->fail('auth.social_failed');
            }

            // Заблокированный аккаунт не трогаем и не активируем.
            if (!$current && $this->loginDenial($user, false) !== null) {
                return $this->fail('auth.account_blocked');
            }

            SocialAccounts::link((int)$user->id, $provider, $socialUser, $account);
            $this->confirmEmail($user, $socialUser, $provider);

            return $current ? $this->done('auth.social_linked', $redirect) : $this->signIn($user, $redirect);
        }

        // Привязка изнутри профиля — самый простой случай, кто вошёл, к тому и цепляем.
        if ($current) {
            SocialAccounts::link((int)$current->id, $provider, $socialUser);
            Dispatcher::fire(Dispatcher::SOCIAL_LINKED, ['user' => $current, 'provider' => $provider]);
            $this->notifySocial($current, SecurityNotice::SOCIAL_LINKED, $provider);

            return $this->done('auth.social_linked', $redirect);
        }

        // Почта есть и провайдер за неё ручается — можно узнать существующий аккаунт.
        if ($socialUser->hasEmail()) {
            $byEmail = $this->profileUsers(['email' => $socialUser->email]);

            if (count($byEmail) === 1) {
                $user = reset($byEmail);
                if (!$socialUser->emailVerified) {
                    // Совпадение есть, но доказательства нет.
                    return $this->fail('auth.social_email_unverified');
                }

                // Не привязываем соцсеть и не активируем заблокированный аккаунт.
                if ($this->loginDenial($user, false) !== null) {
                    return $this->fail('auth.account_blocked');
                }

                SocialAccounts::link((int)$user->id, $provider, $socialUser);
                $this->confirmEmail($user, $socialUser, $provider);
                Dispatcher::fire(Dispatcher::SOCIAL_LINKED, ['user' => $user, 'provider' => $provider]);
                // Самый важный из случаев: сеть привязалась к аккаунту, в который
                // никто не входил, — по совпадению почты.
                $this->notifySocial($user, SecurityNotice::SOCIAL_LINKED, $provider);

                return $this->signIn($user, $redirect);
            }

            if (count($byEmail) > 1) {
                return $this->fail('auth.social_email_unverified');
            }

            if ($socialUser->emailVerified) {
                return $this->register($provider, $socialUser, $redirect, true);
            }
        }

        // Почты нет вовсе (Telegram) либо она не подтверждена.
        if (Config::get('social.require_email', true)) {
            $_SESSION[static::PENDING] = [
                'provider' => $provider,
                'user' => (array)$socialUser,
                'redirect' => $redirect,
                'expires' => time() + 900,
            ];

            return redirect(route('pageSocialEmail'));
        }

        return $this->register($provider, $socialUser, $redirect, false);
    }

    /**
     * Привязка сети к живому пользователю или null.
     *
     * Привязка, чей пользователь удалён, — осиротевшая: её оставляли удаления
     * до появления обработчика OnUserRemove и оставляют, если событие у
     * плагина не прикреплено. Раньше она давала `auth.social_failed` навсегда:
     * ни войти этой сетью, ни завести аккаунт заново. Теперь она удаляется, и
     * вход идёт так, будто её не было.
     */
    protected function findLiveAccount(string $provider, string $providerId)
    {
        $account = PbaSocialAccount::findAccount($provider, $providerId);
        if (!$account || $this->modx->getCount($this->userClassKey, ['id' => (int)$account->user_id]) > 0) {
            return $account;
        }

        $this->modx->log(\modX::LOG_LEVEL_INFO, '[pbAuth] Удалена привязка ' . $provider . ' к несуществующему пользователю ' . (int)$account->user_id);
        $account->delete();

        return null;
    }

    /* ------------------------------------------------------------------ */
    /* Дозапрос почты, когда провайдер её не дал                           */
    /* ------------------------------------------------------------------ */

    public function emailForm()
    {
        if (!$this->pendingRegistration()) {
            return redirect(route('pageLogin'));
        }

        return $this->page('auth', 'social_email', [
            'title' => lang('auth.social_email_title'),
        ]);
    }

    public function saveEmail(Request $request)
    {
        $limit = (int)Config::get('register_ip_limit', 3);
        if ($limit > 0 && $this->throttled('pbauth_social_email_ip:' . $request->ip(), max(10, $limit * 4), 3600)) {
            return response()->error(lang('auth.register_ip_error'), [], 429);
        }

        $pending = $this->pendingRegistration();
        if (!$pending) {
            return response()->error(lang('auth.social_expired'), [], 419);
        }

        $validated = $request->validate(Config::rules('social_email'));

        unset($_SESSION[static::PENDING]);

        $saved = $pending['user'];
        $socialUser = new SocialUser(
            id: (string)($saved['id'] ?? ''),
            // Адрес набран руками, провайдер за него не ручается.
            email: $validated['email'],
            emailVerified: false,
            nickname: (string)($saved['nickname'] ?? ''),
            avatar: (string)($saved['avatar'] ?? ''),
            raw: (array)($saved['raw'] ?? [])
        );

        return $this->register($pending['provider'], $socialUser, $pending['redirect'] ?? '', false);
    }

    /* ------------------------------------------------------------------ */
    /* Отвязка                                                             */
    /* ------------------------------------------------------------------ */

    public function unlink(string $provider)
    {
        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $user = $this->modx->user;
        $accounts = PbaSocialAccount::forUser((int)$user->id);

        $account = $accounts->firstWhere('provider', $provider);
        if (!$account) {
            return response()->error(lang('auth.social_not_linked'));
        }

        // У пользователя, заведённого соцсетью, своего пароля нет. Отвязав
        // последнюю сеть, он останется вообще без способа войти.
        if ($accounts->count() === 1 && SocialAccounts::isPasswordless($user)) {
            return response()->error(lang('auth.social_last_account'));
        }

        $account->delete();

        Dispatcher::fire(Dispatcher::SOCIAL_UNLINKED, ['user' => $user, 'provider' => $provider]);
        $this->notifySocial($user, SecurityNotice::SOCIAL_UNLINKED, $provider);

        return response()->success(lang('auth.social_unlinked'), route('pageProfile'));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Заводит нового пользователя по данным провайдера.
     *
     * Аккаунт сразу активен только если почту подтвердил провайдер. Набранный
     * руками адрес проверяется обычным письмом — иначе через соцсеть можно было
     * бы занять чужой адрес.
     */
    protected function register(string $provider, SocialUser $socialUser, string $redirect, bool $emailVerified)
    {
        $this->socialProvider = $provider;
        $username = SocialAccounts::username($this->modx, $socialUser, $provider);

        $user = $this->modx->newObject($this->userClassKey);
        $user->fromArray([
            'username' => $username,
            'class_key' => $user->class_key,
            'active' => $emailVerified ? 1 : 0,
            // Пароль случайный: пользователь его не знает и знать не должен,
            // входит он через соцсеть. Задать свой сможет восстановлением.
            'password' => bin2hex(random_bytes(16)),
        ]);
        $token = $emailVerified ? '' : $this->issueVerifyToken($user);

        $profile = $this->modx->newObject($this->profileClassKey);
        // Фото провайдера в профиль не пишется адресом: колонка - 255 знаков,
        // а адреса Facebook длиннее, и чужой хост в `src` получал бы IP
        // каждого, кто видит картинку. Файл скачивается к себе после
        // сохранения - каталог аватаров называется по id.
        $profile->fromArray([
            'email' => $socialUser->email,
            'fullname' => $socialUser->nickname,
            'photo' => '',
        ]);
        $user->addOne($profile, 'Profile');

        Dispatcher::fire(Dispatcher::USER_SAVING, [
            'user' => $user,
            'profile' => $profile,
            'validated' => ['email' => $socialUser->email, 'fullname' => $socialUser->nickname],
            'action' => 'social',
        ]);

        if (!$user->save()) {
            return $this->fail('auth.register_error');
        }

        SocialAccounts::link((int)$user->id, $provider, $socialUser);
        SocialAccounts::markPasswordless($user);
        $this->setUserGroups($user);
        $this->storeAvatar($user, $profile, $socialUser->avatar);

        Dispatcher::fire(Dispatcher::AFTER_REGISTER, [
            'user' => $user,
            'profile' => $profile,
            'validated' => [],
            'provider' => $provider,
        ]);
        Dispatcher::fire(Dispatcher::SOCIAL_LINKED, ['user' => $user, 'provider' => $provider]);

        if (!$emailVerified && $socialUser->hasEmail()) {
            $this->sendNotificationEmail([
                'username' => $username,
                'email' => $socialUser->email,
                'token' => $token,
            ]);

            return $this->done('auth.social_confirm_email', route('pageLogin'));
        }

        return $this->signIn($user, $redirect);
    }

    /**
     * Провайдер поручился за адрес — значит почта подтверждена.
     *
     * Новому аккаунту это выставляет `register()`, а вот тому, кто завёлся
     * формой и только потом пришёл через соцсеть, `active` не поднимал никто:
     * он входит на сайт и при этом навсегда остаётся в списке неподтверждённых.
     * Ссылку из письма такой человек уже не откроет — она ему не нужна.
     *
     * Адрес сверяем: `emailVerified` относится к почте у провайдера, а на сайте
     * у аккаунта может быть записана другая — подтверждать тогда нечего. Токен
     * гасим заодно: письмо со ссылкой после этого недействительно.
     *
     * Неактивный аккаунт мог завести не владелец почты: зарегистрировался на
     * чужой адрес и не подтвердил. Пароль, второй фактор и привязки других
     * сетей у такого аккаунта — его, и активировать аккаунт вместе с ними
     * значит отдать владельцу почты аккаунт, в который атакующий войдёт своим
     * паролем. Поэтому до активации всё это сбрасывается: пароль случайный
     * (свой владелец задаст восстановлением), второй фактор выключен, остаётся
     * привязка только той сети, через которую пришли.
     */
    protected function confirmEmail($user, SocialUser $socialUser, string $provider = ''): void
    {
        if ($user->get('active') || !$socialUser->emailVerified || !$socialUser->hasEmail()) {
            return;
        }

        $profile = $user->getOne('Profile');
        if (!$profile || strcasecmp((string)$profile->get('email'), $socialUser->email) !== 0) {
            return;
        }

        $user->set('password', bin2hex(random_bytes(16)));
        $user->set('active', true);
        $user->set('remote_key', null);
        $user->set('remote_data', null);
        $user->save();

        SocialAccounts::markPasswordless($user);
        TwoFactor::disable($user);

        $others = PbaSocialAccount::query()->where('user_id', (int)$user->get('id'));
        if ($provider !== '') {
            $others->where(function ($query) use ($provider, $socialUser) {
                $query->where('provider', '!=', $provider)->orWhere('provider_id', '!=', $socialUser->id);
            });
        }
        $others->delete();
    }

    /**
     * Картинку провайдера - к себе в каталог аватаров (Support\Avatar::download).
     * Скачивается после ответа клиенту, чтобы медленный CDN провайдера не
     * держал регистрацию. Не скачалась - фото остаётся пустым.
     */
    protected function storeAvatar($user, $profile, string $url): void
    {
        if ($url === '') {
            return;
        }

        $avatarPath = (string)Config::get('avatar_path');
        $userId = (int)$user->get('id');

        AfterResponse::run(static function () use ($profile, $url, $avatarPath, $userId): void {
            $photo = Avatar::download($url, $avatarPath, $userId, MODX_BASE_PATH);
            if ($photo === '') {
                return;
            }

            $profile->set('photo', $photo);
            $profile->save();
        });
    }

    /**
     * Второй фактор соцсеть не отменяет: она доказывает владение аккаунтом у
     * провайдера, а не то, что телефон на месте.
     *
     * Блокировку, активность, `OnBeforeWebLogin`, `allowed_ip` и `allowed_days`
     * — тоже. Неактивен обычно тот, кто завёлся соцсетью с набранной руками
     * почтой и ещё не открыл письмо: ему напоминаем про письмо, а не впускаем.
     */
    protected function signIn($user, string $redirect)
    {
        $attributes = $this->loginAttributes(false);

        $denial = $this->beforeWebLogin((string)$user->get('username'), '', $attributes);
        if ($denial !== null) {
            return $this->failMessage($denial);
        }

        if ($denial = $this->loginDenial($user)) {
            if ($denial === AccountAccess::BLOCKED) {
                return $this->fail('auth.account_blocked');
            }

            return $this->fail($user->get('remote_key') ? 'auth.social_confirm_email' : 'auth.account_inactive');
        }

        if ($error = $this->userSettingsDenial($user, SecurityNotice::clientIp())) {
            return $this->failMessage($error);
        }

        $method = LoginLog::METHOD_SOCIAL . $this->socialProvider;

        if ($this->requiresTwoFactor($user)) {
            $url = $this->beginTwoFactor($user, $redirect, $attributes, $method);

            return request()->expectsJson() ? response()->success('', $url) : redirect($url);
        }

        $this->authenticate($user, $attributes);
        $this->fireWebLogin($user, $attributes);
        $this->recordLogin($user, $method);

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user, 'social' => true]);

        $target = $redirect ?: $this->redirectTo('login');

        return request()->expectsJson() ? response()->success('', $target) : redirect($target);
    }

    /**
     * Письмо о привязке или отвязке. Привязка при регистрации через сеть
     * письма не даёт: аккаунт заводит сам владелец, сообщать ему не о чем.
     */
    protected function notifySocial($user, string $event, string $provider): void
    {
        SecurityNotice::send($user, $event, ['provider' => lang("auth.social_$provider")]);
    }

    /**
     * Вошедший на сайт — и только он.
     *
     * `$modx->user` для этого не годится: getUser() во фронтовом контексте, не
     * найдя сессии сайта, подставляет пользователя из `mgr` (modX.php: «если не
     * mgr и никого нет — взять mgr»). Из-за этого администратор, открывший
     * менеджер, считался на фронте вошедшим, и вход соцсетью молча превращался в
     * привязку сети к его аккаунту: страница перезагружалась, войти было нельзя.
     */
    protected function currentUser()
    {
        return $this->currentSiteUser();
    }

    protected function driver(string $provider)
    {
        if (!Config::get('social.enabled', true)) {
            abort(404);
        }

        $driver = DriverRegistry::make($provider);
        if (!$driver) {
            abort(404);
        }

        return $driver;
    }

    protected function callbackUrl(string $provider): string
    {
        return rtrim(MODX_SITE_URL, '/') . '/auth/' . $provider . '/callback';
    }

    /**
     * Одноразовый перенос POST-полей form_post-провайдера (Apple) на top-level
     * GET через кэш MODX, чтобы обойти потерю SameSite=Lax cookie сессии.
     */
    protected function storeFormPostHandoff(string $provider, array $params): ?string
    {
        $cache = $this->modx->getCacheManager();
        if (!$cache) {
            return null;
        }

        // Ограничиваем частоту создания временных handoff-записей с одного IP.
        if ($this->throttled('pbauth_oauth_handoff:' . request()->ip(), 30, 300)) {
            return null;
        }

        $payload = [];
        foreach (['code' => 2048, 'state' => 256, 'id_token' => 8192, 'user' => 4096] as $field => $maxLen) {
            $val = $params[$field] ?? null;
            if (is_string($val) && $val !== '' && strlen($val) <= $maxLen) {
                $payload[$field] = $val;
            }
        }

        if (empty($payload['code']) || empty($payload['state'])) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $key = 'pbauth/oauth_handoff/' . $provider . '/' . $token;
        $cache->set($key, $payload, 60);

        return $token;
    }

    protected function takeFormPostHandoff(string $provider, string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{64}\z/', $token) !== 1) {
            return null;
        }

        $cache = $this->modx->getCacheManager();
        if (!$cache) {
            return null;
        }

        $key = 'pbauth/oauth_handoff/' . $provider . '/' . $token;
        $payload = $cache->get($key);
        $cache->delete($key);

        return is_array($payload) ? $payload : null;
    }

    protected function pendingRegistration(): ?array
    {
        $pending = $_SESSION[static::PENDING] ?? null;

        if (!is_array($pending) || ($pending['expires'] ?? 0) < time()) {
            unset($_SESSION[static::PENDING]);

            return null;
        }

        return $pending;
    }

    /**
     * Провайдер возвращает пользователя переходом по ссылке, а форма дозапроса
     * почты (`pb-form`) ждёт JSON — отвечаем в том формате, который запрошен.
     */
    protected function fail(string $key)
    {
        return $this->failMessage(lang($key));
    }

    protected function failMessage(string $message)
    {
        if (request()->expectsJson()) {
            return response()->error($message);
        }

        $_SESSION['pbauth.social_message'] = $message;

        return redirect(route('pageLogin'));
    }

    protected function done(string $key, string $redirect)
    {
        $message = lang($key);
        $target = $redirect ?: route('pageProfile');

        if (request()->expectsJson()) {
            $_SESSION['pbauth.social_message'] = $message;

            return response()->success($message, $target);
        }

        $_SESSION['pbauth.social_message'] = $message;

        return redirect($target);
    }
}
