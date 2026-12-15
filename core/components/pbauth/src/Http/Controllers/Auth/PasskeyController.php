<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\RateLimiter;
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
 * Ключи доступа (Support\Passkeys): добавление и удаление в профиле.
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

        if (!Passkeys::underLimit(count(Passkeys::listFor($userId)))) {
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
                Passkeys::listFor($userId)
            )])
            ->success();
    }

    public function register(Request $request)
    {
        $this->guardEnabled();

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

        if (!Passkeys::underLimit(count(Passkeys::listFor($userId)))) {
            return response()->error(lang('auth.passkeys_limit', ['limit' => Passkeys::limit()]));
        }

        $name = Passkeys::cleanName((string)($validated['name'] ?? ''));
        if ($name === '') {
            $name = Passkeys::cleanName(UserAgent::describe((string)($_SERVER['HTTP_USER_AGENT'] ?? '')) ?: lang('auth.passkeys_default_name'));
        }

        $transports = $request->input('transports');
        if (Passkeys::add($userId, $credential, $name, is_array($transports) ? $transports : [], $rpId) === null) {
            return response()->error(lang('auth.passkeys_failed'));
        }

        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::PASSKEY_ADDED);
        SecurityNotice::send($user, SecurityNotice::PASSKEY_ADDED, ['name' => $name]);

        return response()->success(lang('auth.passkeys_added'), route('pageSecurity'));
    }

    public function delete(Request $request)
    {
        $this->guardEnabled();

        $validated = $request->validate(Config::rules('passkey_delete'));

        $user = $this->modx->user;
        $removed = Passkeys::remove((int)$user->get('id'), (int)$validated['id']);
        if ($removed === null) {
            return response()->error(lang('auth.passkeys_not_found'), [], 404);
        }

        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::PASSKEY_REMOVED);
        SecurityNotice::send($user, SecurityNotice::PASSKEY_REMOVED, ['name' => (string)($removed['name'] ?? '')]);

        return response()->success(lang('auth.passkeys_deleted'), route('pageSecurity'));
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
            if ($user->passwordMatches((string)$password)) {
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

        RateLimiter::clear('pbauth_2fa:' . $userId);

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

    /**
     * Тот же счётчик, что у шага кода и подтверждений в профиле
     * (TwoFactorController::codeAttemptAllowed()): иначе код перебирали бы
     * здесь.
     */
    protected function codeAttemptAllowed($user): bool
    {
        $maxAttempts = (int)Config::get('two_factor_attempts', 5);
        if ($maxAttempts <= 0) {
            return true;
        }

        $key = 'pbauth_2fa:' . (int)$user->get('id');
        $lockout = max(1, (int)Config::get('two_factor_lockout', 900));

        return !RateLimiter::tooManyAttempts($key, $maxAttempts)
            && RateLimiter::hit($key, $lockout) <= $maxAttempts;
    }

    protected function rpId(Request $request): string
    {
        return Passkeys::rpId($request->host());
    }

    protected function origins(Request $request): array
    {
        return Passkeys::origins($request->host());
    }

    protected function guardEnabled(): void
    {
        if (!Passkeys::enabled()) {
            abort(404);
        }
    }
}
