<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\RateLimiter;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\Passkeys;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\TwoFactor;
use Boshnik\PbAuth\Support\TwoFactorConfirm;
use Boshnik\PbAuth\Support\UserAgent;
use Boshnik\PbAuth\Support\WebAuthn;
use Boshnik\PbAuth\Support\WebAuthnException;

/**
 * Ключи доступа (Support\Passkeys): добавление и удаление в профиле и вход.
 *
 * Наследует LoginController ради того же пути, что после пароля: блокировка,
 * проверки Support\WebLogin, сессия и события — см. passkeySignIn().
 *
 * Добавление — два запроса. Первый (`registerOptions`) подтверждает, что за
 * клавиатурой владелец, и выдаёт параметры для `navigator.credentials.create()`
 * с одноразовым challenge; второй (`register`) принимает ответ браузера и имя
 * ключа. Подтверждение — тем же, чем выключают второй фактор
 * (Support\TwoFactorConfirm): текущим паролем или кодом. Ключ — постоянный
 * вход в аккаунт, и чужая открытая вкладка не должна давать его завести.
 *
 * Человеку без пароля (заведён соцсетью) и без второго фактора подтвердить
 * себя нечем. Ему хватает свежего входа — соцсетью не раньше
 * `passkey_fresh_login` секунд назад: это ровно то, чем он доказывает себя
 * сайту всегда. Иначе — просьба войти заново.
 *
 * Удаление подтверждения не спрашивает: оно сужает доступ, а не расширяет, и
 * владелец узнаёт о нём письмом. Удалить можно только свой ключ.
 *
 * Менеджер, вошедший под пользователем, ключ не добавляет: это был бы его
 * собственный вход в чужой аккаунт.
 *
 * Выключено (`passkeys_enabled`) — каждый адрес отвечает 404.
 */
class PasskeyController extends LoginController
{
    /* ------------------------------------------------------------------ */
    /* Профиль                                                             */
    /* ------------------------------------------------------------------ */

    public function registerOptions(Request $request)
    {
        $this->guardEnabled();

        $request->validate(Config::rules('passkey_confirm'));

        $user = $this->modx->user;
        $userId = (int)$user->get('id');

        if (Impersonation::active($this->modx)) {
            return response()->error(lang('auth.passkeys_impersonation'), [], 403);
        }

        $existing = Passkeys::listFor($userId);
        if (!Passkeys::underLimit(count($existing))) {
            return response()->error(lang('auth.passkeys_limit', ['limit' => Passkeys::limit()]));
        }

        if ($refusal = $this->confirmOwner($user, $request)) {
            return $refusal;
        }

        $handle = Passkeys::userHandle($userId, true);
        if ($handle === '') {
            return response()->error(lang('auth.passkeys_failed'));
        }

        $rpId = $this->rpId($request);
        $challenge = Passkeys::issueChallenge(Passkeys::REGISTER, $userId, $rpId);
        $profile = $user->getOne('Profile');

        return response()
            ->append(['publicKey' => Passkeys::creationOptions(
                $challenge,
                $rpId,
                Passkeys::rpName((string)$this->modx->getOption('site_name')),
                $handle,
                (string)$user->get('username'),
                $profile ? trim((string)$profile->get('fullname')) : '',
                $existing
            )])
            ->success();
    }

    public function register(Request $request)
    {
        $this->guardEnabled();

        if (Impersonation::active($this->modx)) {
            return response()->error(lang('auth.passkeys_impersonation'), [], 403);
        }

        $user = $this->modx->user;
        $userId = (int)$user->get('id');
        $rpId = $this->rpId($request);

        // До валидации: challenge гасится любой проверкой, и кривой ответ
        // тоже тратит его.
        $challenge = Passkeys::takeChallenge(Passkeys::REGISTER, $userId, $rpId);

        $validated = $request->validate(Config::rules('passkey_register'));

        if ($challenge === null) {
            return response()->error(lang('auth.passkeys_expired'), [], 419);
        }

        $clientData = WebAuthn::base64urlDecode($validated['clientDataJSON'] ?? null);
        $attestation = WebAuthn::base64urlDecode($validated['attestationObject'] ?? null);
        $rawId = WebAuthn::base64urlDecode($validated['id'] ?? null);

        try {
            if ($clientData === null || $attestation === null || $rawId === null) {
                throw new WebAuthnException(WebAuthnException::MALFORMED, 'ответ браузера не base64url');
            }

            $credential = WebAuthn::verifyRegistration($clientData, $attestation, $challenge, $rpId, $this->origins($request));

            if (!hash_equals($credential['credential_id'], $rawId)) {
                throw new WebAuthnException(WebAuthnException::CREDENTIAL_ID, 'идентификатор ключа в ответе и в authData разный');
            }
        } catch (WebAuthnException $e) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, "[pbAuth] Ключ доступа пользователя {$userId} не принят ({$e->reason()}): {$e->getMessage()}");

            return response()->error(lang('auth.passkeys_failed'));
        }

        if (Passkeys::find($credential['credential_id']) !== null) {
            return response()->error(lang('auth.passkeys_exists'));
        }

        if (!Passkeys::underLimit(Passkeys::countFor($userId))) {
            return response()->error(lang('auth.passkeys_limit', ['limit' => Passkeys::limit()]));
        }

        $name = Passkeys::cleanName((string)($validated['name'] ?? ''));
        if ($name === '') {
            $name = Passkeys::cleanName(UserAgent::describe((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: lang('auth.passkeys_default_name'));
        }

        $transports = $request->input('transports');
        $passkeyId = Passkeys::add($userId, $credential, $name, is_array($transports) ? $transports : [], $rpId);
        if ($passkeyId === null) {
            return response()->error(lang('auth.passkeys_failed'));
        }

        Dispatcher::fire(Dispatcher::PASSKEY_ADDED, ['user' => $user, 'passkey_id' => $passkeyId, 'name' => $name]);
        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::PASSKEY_ADDED);
        SecurityNotice::send($user, SecurityNotice::PASSKEY_ADDED, ['name' => $name]);

        return response()->success(lang('auth.passkeys_added'), route('pageSecurity'));
    }

    public function rename(Request $request)
    {
        $this->guardEnabled();

        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $validated = $request->validate(Config::rules('passkey_rename'));
        $name = Passkeys::cleanName((string)($validated['name'] ?? ''));
        if ($name === '') {
            return response()->error('', ['name' => lang('auth.passkeys_name_required')]);
        }

        $user = $this->modx->user;
        if (!Passkeys::rename((int)$user->get('id'), (int)$validated['id'], $name)) {
            return response()->error(lang('auth.passkeys_not_found'), [], 404);
        }

        return response()->success(lang('auth.passkeys_renamed'), route('pageSecurity'));
    }

    public function delete(Request $request)
    {
        $this->guardEnabled();

        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $validated = $request->validate(Config::rules('passkey_delete'));

        $user = $this->modx->user;
        $removed = Passkeys::remove((int)$user->get('id'), (int)$validated['id']);
        if ($removed === null) {
            return response()->error(lang('auth.passkeys_not_found'), [], 404);
        }

        Dispatcher::fire(Dispatcher::PASSKEY_REMOVED, [
            'user' => $user,
            'passkey_id' => (int)$validated['id'],
            'name' => (string)($removed['name'] ?? ''),
        ]);
        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::PASSKEY_REMOVED);
        SecurityNotice::send($user, SecurityNotice::PASSKEY_REMOVED, ['name' => (string)($removed['name'] ?? '')]);

        return response()->success(lang('auth.passkeys_deleted'), route('pageSecurity'));
    }

    /* ------------------------------------------------------------------ */
    /* Вход                                                                */
    /* ------------------------------------------------------------------ */

    /**
     * Параметры для `navigator.credentials.get()`: challenge без
     * `allowCredentials` — браузер сам предложит ключи этого сайта.
     */
    public function loginOptions(Request $request)
    {
        $this->guardEnabled();

        if ($this->loginThrottled($request)) {
            return response()->error(lang('auth.login_rate_limited'), [], 429);
        }

        $rpId = $this->rpId($request);

        return response()
            ->append(['publicKey' => Passkeys::requestOptions(Passkeys::issueChallenge(Passkeys::LOGIN, 0, $rpId), $rpId)])
            ->success();
    }

    /**
     * Ответ браузера: ключ ищется по идентификатору, сверяются rpId ключа,
     * `userHandle`, подпись, флаги и счётчик. Любой отказ — один общий
     * текст: по ответу не должно быть видно, есть ли такой ключ.
     */
    public function login(Request $request)
    {
        $this->guardEnabled();

        if ($this->loginThrottled($request)) {
            return response()->error(lang('auth.login_rate_limited'), [], 429);
        }

        $rpId = $this->rpId($request);
        $challenge = Passkeys::takeChallenge(Passkeys::LOGIN, 0, $rpId);

        $validated = $request->validate(Config::rules('passkey_login'));

        if ($challenge === null) {
            return response()->error(lang('auth.passkey_login_expired'), [], 419);
        }

        $row = $this->verifiedPasskey($validated, $challenge, $rpId, $request);
        if ($row === null) {
            return response()->error(lang('auth.passkey_login_failed'));
        }

        $result = $this->passkeySignIn((int)$row['user_id'], $this->requestedBack($request));
        if (isset($result['error'])) {
            return response()->error($result['error']);
        }

        return response()->success('', $result['redirect']);
    }

    /**
     * Строка ключа, если ответ браузера подписан им, иначе null. Удачная
     * проверка обновляет счётчик и время использования. Отказ по ключу,
     * который нашёлся, — строка в лог: откат счётчика значит, что ключ,
     * возможно, скопирован, а чужой `userHandle` — подделку ответа.
     */
    protected function verifiedPasskey(array $input, string $challenge, string $rpId, Request $request): ?array
    {
        $credentialId = WebAuthn::base64urlDecode($input['id'] ?? null);
        $clientData = WebAuthn::base64urlDecode($input['clientDataJSON'] ?? null);
        $authenticatorData = WebAuthn::base64urlDecode($input['authenticatorData'] ?? null);
        $signature = WebAuthn::base64urlDecode($input['signature'] ?? null);
        $userHandle = WebAuthn::base64urlDecode($input['userHandle'] ?? null);

        if ($credentialId === null || $clientData === null || $authenticatorData === null || $signature === null || $userHandle === null
            || $credentialId === '' || strlen($credentialId) > WebAuthn::MAX_CREDENTIAL_ID
        ) {
            return null;
        }

        $row = Passkeys::find($credentialId);
        if ($row === null) {
            return null;
        }

        try {
            $verified = Passkeys::checkAssertion(
                $row,
                Passkeys::userHandle((int)$row['user_id']),
                [
                    'clientDataJSON' => $clientData,
                    'authenticatorData' => $authenticatorData,
                    'signature' => $signature,
                    'userHandle' => $userHandle,
                ],
                $challenge,
                $rpId,
                $this->origins($request)
            );
        } catch (WebAuthnException $e) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, "[pbAuth] Вход ключом доступа {$row['id']} пользователя {$row['user_id']} отклонён ({$e->reason()}): {$e->getMessage()}");

            return null;
        }

        Passkeys::touch((int)$row['id'], $verified['sign_count'], $verified['backed_up']);

        return $row;
    }

    /**
     * Вход после проверенного ключа — тем же путём, что вход из письма
     * (EmailLoginController::emailSignIn()): `OnBeforeWebLogin`, блокировка
     * и активность, `allowed_ip` и `allowed_days`, затем сессия, события и
     * журнал.
     *
     * Кода второго фактора вход по ключу не спрашивает: ключ требует
     * проверки человека на устройстве (биометрия или PIN), то есть уже
     * сочетает «что есть» и «кто ты». `passkey_two_factor` возвращает шаг
     * кода тем, у кого фактор включён. Проверки пароля по утечкам здесь нет
     * — пароля нет.
     *
     * Ключ доказал владельца, поэтому неподтверждённой почте отвечаем прямо,
     * а не общим отказом. «Запомнить меня» этот вход не даёт.
     */
    protected function passkeySignIn(int $userId, string $back): array
    {
        $this->modx->lexicon->load('core:login');

        $user = $userId > 0 ? $this->modx->getObject($this->userClassKey, $userId) : null;
        if (!$user) {
            return ['error' => lang('auth.passkey_login_failed')];
        }

        $attributes = $this->loginAttributes(false);

        $denial = $this->beforeWebLogin((string)$user->get('username'), '', $attributes);
        if ($denial !== null) {
            return ['error' => $denial];
        }

        if ($error = $this->checkIsBlocked($user)) {
            if ((string)$error === (string)$this->modx->lexicon('login_user_inactive')) {
                return ['error' => lang('auth.login_inactive', ['resend' => route('pageResendVerification')])];
            }

            return ['error' => (string)$error];
        }

        if ($error = $this->userSettingsDenial($user, SecurityNotice::clientIp())) {
            return ['error' => $error];
        }

        $redirect = $this->passkeyRedirect($user, $back);

        if (Passkeys::twoFactor() && $this->requiresTwoFactor($user)) {
            return ['redirect' => $this->beginTwoFactor($user, $redirect, $attributes, LoginLog::METHOD_PASSKEY)];
        }

        $this->authenticate($user, $attributes);
        $this->fireWebLogin($user, $attributes);
        $this->recordLogin($user, LoginLog::METHOD_PASSKEY);

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user, 'passkey' => true]);

        return ['redirect' => $redirect ?: $this->redirectTo('login')];
    }

    /**
     * Куда после входа: адрес возврата (уже проверенный SafeRedirect), иначе
     * пусто — тогда `redirects.login`, как после пароля. Сайт со своим
     * правилом посадки переопределяет этот метод.
     */
    protected function passkeyRedirect($user, string $back): string
    {
        return $this->safeRedirect($back);
    }

    protected function requestedBack(Request $request): string
    {
        $param = Config::get('login_redirect_param');

        return empty($param) ? '' : $this->safeRedirect($request->input($param, ''));
    }

    /**
     * Тот же предел попыток с адреса, что у входа паролем, но свой счётчик:
     * два запроса на один вход съедали бы предел вдвое быстрее.
     */
    protected function loginThrottled(Request $request): bool
    {
        return $this->throttled(
            'pbauth_passkey_ip:' . $request->ip(),
            (int)Config::get('login_ip_limit', 20) * 2,
            (int)Config::get('login_ip_window', 300)
        );
    }

    /* ------------------------------------------------------------------ */

    /**
     * Подтверждение владельца перед добавлением ключа. null — подтверждено,
     * иначе ответ с отказом.
     *
     * Как TwoFactorController::confirmOwner(): пароль, если он у человека
     * есть и прислан, иначе код второго фактора (тратится, как при входе, и
     * идёт в тот же счётчик попыток). Нет ни пароля, ни фактора — свежий
     * вход (freshLogin()).
     */
    protected function confirmOwner($user, Request $request)
    {
        $userId = (int)$user->get('id');
        $passwordless = SocialAccounts::isPasswordless($user);
        $twoFactorOn = (bool)Config::get('two_factor_enabled', true) && TwoFactor::isEnabled($user);

        if ($passwordless && !$twoFactorOn) {
            if (static::freshLogin(LogoutEverywhere::startedAt($userId), time(), Passkeys::freshLogin())) {
                return null;
            }

            return response()->error(lang('auth.passkeys_relogin', [
                'minutes' => (int)ceil(Passkeys::freshLogin() / 60),
            ]), [], 403);
        }

        $password = $request->input('password');
        $code = $request->input('code');
        $method = TwoFactorConfirm::method(
            is_string($password) ? $password : null,
            is_string($code) ? $code : null,
            $passwordless
        );

        if ($method === TwoFactorConfirm::NONE) {
            return response()->error('', $passwordless
                ? ['code' => lang('auth.two_factor_code_required')]
                : ['password' => lang('auth.passkeys_confirm_required')]);
        }

        if ($method === TwoFactorConfirm::PASSWORD) {
            if (!$this->passwordAttemptAllowed($user)) {
                return response()->error(lang('auth.password_confirm_too_many'), [], 429);
            }

            if ($user->passwordMatches((string)$password)) {
                $this->clearPasswordAttempts($user);

                return null;
            }

            return response()->error('', [
                'password' => lang('auth.old_password_error'),
            ]);
        }

        if (!$twoFactorOn) {
            return response()->error('', [
                'code' => lang('auth.two_factor_invalid'),
            ]);
        }

        if (!$this->codeAttemptAllowed($user)) {
            return response()->error(lang('auth.two_factor_confirm_too_many'), [], 429);
        }

        if (!TwoFactor::verify($user, (string)$code, (int)Config::get('two_factor_window', 1))) {
            return response()->error('', [
                'code' => lang('auth.two_factor_invalid'),
            ]);
        }

        $this->clearCodeAttempts($user);

        return null;
    }

    /**
     * Вошёл ли человек не раньше `$window` секунд назад. Время входа — метка
     * сессии LogoutEverywhere; нет метки (вошёл мимо pbAuth) — не свежий.
     */
    public static function freshLogin(?int $startedAt, int $now, int $window): bool
    {
        return $startedAt !== null && $startedAt > 0 && $startedAt <= $now && $now - $startedAt <= $window;
    }

    protected function rpId(Request $request): string
    {
        return Passkeys::rpId($this->requestHost($request));
    }

    protected function origins(Request $request): array
    {
        return Passkeys::origins($this->requestHost($request));
    }

    /**
     * Домен запроса. `Request::host()` есть не во всех PageBlocks 3: в
     * ранних его нет, и тогда домен - `http_host` MODX, тот же, из которого
     * собран `site_url`.
     */
    protected function requestHost(Request $request): string
    {
        if (method_exists($request, 'host')) {
            return (string)$request->host();
        }

        return (string)$this->modx->getOption('http_host', null, '');
    }

    protected function guardEnabled(): void
    {
        if (!Passkeys::enabled()) {
            abort(404);
        }
    }
}
