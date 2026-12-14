<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\RateLimiter;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\QrCode;
use Boshnik\PbAuth\Support\RequiredTwoFactor;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\Totp;
use Boshnik\PbAuth\Support\TwoFactor;
use Boshnik\PbAuth\Support\TrustedDevices;
use Boshnik\PbAuth\Support\TwoFactorConfirm;

/**
 * Двухфакторная проверка: и шаг ввода кода при входе, и подключение в профиле.
 *
 * Ключевое здесь — что до ввода кода пользователь **не залогинен**. В сессии
 * лежит только его id и срок годности этого ожидания; сессия контекста
 * открывается лишь после верного кода.
 */
class TwoFactorController extends AuthController
{
    public const PENDING = 'pbauth.2fa';
    public const SETUP = 'pbauth.2fa_setup';
    public const CODES = 'pbauth.2fa_codes';

    /* ------------------------------------------------------------------ */
    /* Шаг входа                                                           */
    /* ------------------------------------------------------------------ */

    public function show()
    {
        $pending = $this->pending();
        if (!$pending) {
            return redirect(route('pageLogin'));
        }

        return $this->page('auth', 'two_factor_challenge', [
            'title' => lang('auth.two_factor_title'),
            // Флажок «не спрашивать код на этом устройстве N дней»; 0 — нет.
            'trust_device_days' => $this->trustDays((int)$pending['id']),
        ]);
    }

    public function verify(Request $request)
    {
        $pending = $this->pending();
        if (!$pending) {
            return response()->error(lang('auth.two_factor_expired'), [], 419);
        }

        $request->validate(Config::rules('two_factor_challenge'));

        $user = $this->modx->getObject($this->userClassKey, (int)$pending['id']);
        if (!$user) {
            $this->forget(static::PENDING);

            return response()->error(lang('auth.two_factor_expired'), [], 419);
        }

        if ($denial = $this->loginDenial($user)) {
            $this->forget(static::PENDING);

            return response()->error(lang($denial === AccountAccess::BLOCKED ? 'auth.account_blocked' : 'auth.account_inactive'), [], 403);
        }

        if (!$this->codeAttemptAllowed($user)) {
            $this->forget(static::PENDING);

            return response()->error(lang('auth.two_factor_too_many'), [], 429);
        }

        $method = TwoFactor::verifyMethod($user, (string)$request->code, (int)Config::get('two_factor_window', 1));
        if ($method === null) {
            $this->recordLogin($user, LoginLog::METHOD_TWO_FACTOR, LoginLog::TWO_FACTOR_FAILED);

            return response()->error('', [
                'code' => lang('auth.two_factor_invalid'),
            ]);
        }

        RateLimiter::clear(static::attemptsKey($user));

        // Атрибуты входа пришли с шага пароля: с ними сессия получает срок
        // cookie по «запомнить меня», как у процессора. Ожидание без них
        // заводит вход соцсетью — там срок не трогаем.
        $attributes = is_array($pending['attributes'] ?? null) ? $pending['attributes'] : null;

        $this->forget(static::PENDING);
        $this->authenticate($user, $attributes);
        $this->fireWebLogin($user, $attributes);
        // Способ первого шага доезжает сюда в ожидании: вход из письма пишется
        // своим способом и после кода.
        $this->recordLogin($user, LoginLog::afterTwoFactor((string)($pending['method'] ?? '')));
        $this->trustDevice($user, $request, $method);

        Dispatcher::fire(Dispatcher::AFTER_LOGIN, ['user' => $user, 'two_factor' => true]);

        return response()->success('', $pending['redirect'] ?: $this->redirectTo('login'));
    }

    /**
     * Флажок отмечен и код из приложения — устройство запоминается: строка в
     * базе, cookie в браузере, запись в журнал и письмо владельцу. Резервный
     * код доверия не даёт (Support\TrustedDevices::mayTrust()).
     */
    protected function trustDevice($user, Request $request, string $method): void
    {
        $requested = filter_var($request->input('trust_device'), FILTER_VALIDATE_BOOLEAN);
        if (!$requested) {
            return;
        }

        $enabled = TrustedDevices::enabled();
        $allowed = $enabled && TrustedDevices::allowedFor(RequiredTwoFactor::requiredFor($user));
        if (!TrustedDevices::mayTrust($enabled, $allowed, true, $method === TwoFactor::BY_BACKUP)) {
            return;
        }

        if (!TrustedDevices::trust((int)$user->get('id'))) {
            return;
        }

        $this->recordLogin($user, LoginLog::METHOD_TWO_FACTOR, LoginLog::TRUSTED_DEVICE_ADDED);
        SecurityNotice::send($user, SecurityNotice::TRUSTED_DEVICE_ADDED);
    }

    /**
     * Сколько дней доверять устройству — для флажка на шаге кода; 0 — флажка
     * нет: возможность выключена или не разрешена этому пользователю.
     */
    protected function trustDays(int $userId): int
    {
        if (!TrustedDevices::enabled()) {
            return 0;
        }

        $user = $this->modx->getObject($this->userClassKey, $userId);
        if (!$user || !TrustedDevices::allowedFor(RequiredTwoFactor::requiredFor($user))) {
            return 0;
        }

        return TrustedDevices::days();
    }

    protected static function attemptsKey($user): string
    {
        return 'pbauth_2fa:' . (int)$user->get('id');
    }

    /**
     * Засчитывает попытку кода и говорит, можно ли его сверять.
     *
     * Счётчик по пользователю, а не по сессии: новая сессия иначе давала бы
     * новые попытки. Один на вход и на подтверждение в профиле — иначе код
     * перебирали бы там, где предел отдельный. Попытка засчитывается до
     * сверки — так параллельные запросы не проскочат предел, и резервные коды
     * считаются наравне с кодами приложения. Верный код счётчик сбрасывает
     * (вызывающий).
     */
    protected function codeAttemptAllowed($user): bool
    {
        $maxAttempts = (int)Config::get('two_factor_attempts', 5);
        if ($maxAttempts <= 0) {
            return true;
        }

        $key = static::attemptsKey($user);
        $lockout = max(1, (int)Config::get('two_factor_lockout', 900));

        return !RateLimiter::tooManyAttempts($key, $maxAttempts)
            && RateLimiter::hit($key, $lockout) <= $maxAttempts;
    }

    /* ------------------------------------------------------------------ */
    /* Подключение в профиле                                               */
    /* ------------------------------------------------------------------ */

    public function settings()
    {
        $this->guardEnabled();

        $user = $this->modx->user;
        $enabled = TwoFactor::isEnabled($user);

        $data = [
            'title' => lang('auth.two_factor_settings_title'),
            'two_factor_on' => $enabled,
            'backup_codes_left' => $enabled ? TwoFactor::backupCodesLeft($user) : 0,
            // Группа обязана держать второй фактор включённым
            // (`two_factor_required_groups`): выключить нельзя, а пока не
            // подключён — другие страницы сайта закрыты.
            'two_factor_required' => RequiredTwoFactor::requiredFor($user),
            // Пароля не знает (завёлся соцсетью): подтверждать только кодом.
            'passwordless' => SocialAccounts::isPasswordless($user),
            // Показываются один раз, сразу после включения или перевыпуска.
            'backup_codes' => $this->pull(static::CODES) ?: [],
        ];

        if (!$enabled) {
            $secret = $this->startSetup();
            $data['secret'] = $secret;
            $data['secret_readable'] = Totp::readable($secret);
            $data['otpauth_uri'] = Totp::uri(
                $secret,
                $user->getOne('Profile')->get('email') ?: $user->get('username'),
                $this->issuer()
            );
            $data['otpauth_qr'] = $this->qrCode($data['otpauth_uri']);
        }

        return $this->page('profile', 'two_factor', $data);
    }

    public function enable(Request $request)
    {
        $this->guardEnabled();

        $request->validate(Config::rules('two_factor_enable'));

        $user = $this->modx->user;
        if (TwoFactor::isEnabled($user)) {
            return response()->error(lang('auth.two_factor_already_enabled'));
        }

        $setup = $_SESSION[static::SETUP] ?? null;
        if (!is_array($setup) || ($setup['expires'] ?? 0) < time()) {
            $this->forget(static::SETUP);

            return response()->error(lang('auth.two_factor_setup_expired'));
        }

        // Проверяем код до включения: иначе можно запереть себя, сохранив
        // секрет, который в приложение так и не попал.
        $counter = Totp::verify($setup['secret'], $request->code, (int)Config::get('two_factor_window', 1));
        if ($counter === null) {
            return response()->error('', [
                'code' => lang('auth.two_factor_invalid'),
            ]);
        }

        // Интервал кода записывается как использованный: тот же код сразу
        // после включения не откроет вход.
        $codes = TwoFactor::enable($user, $setup['secret'], (int)Config::get('two_factor_backup_codes', 8), $counter);
        $this->forget(static::SETUP);
        // Новый секрет — новое начало: устройства, которым доверяли при
        // прежнем, больше не в счёт.
        $this->dropTrustedDevices((int)$user->get('id'));
        $_SESSION[static::CODES] = $codes;

        Dispatcher::fire(Dispatcher::TWO_FACTOR_ENABLED, ['user' => $user]);
        SecurityNotice::send($user, SecurityNotice::TWO_FACTOR_ENABLED);

        return response()
            ->append(['backup_codes' => $codes])
            ->success(lang('auth.two_factor_enabled_success'), route('pageTwoFactorSettings'));
    }

    public function disable(Request $request)
    {
        $request->validate(Config::rules('two_factor_disable'));

        $user = $this->modx->user;

        // До подтверждения: код на отказ тратить незачем.
        if (RequiredTwoFactor::requiredFor($user)) {
            return response()->error(lang('auth.two_factor_required_cannot_disable'), [], 403);
        }

        if ($refusal = $this->confirmOwner($user, $request)) {
            return $refusal;
        }

        TwoFactor::disable($user);
        $this->dropTrustedDevices((int)$user->get('id'));

        Dispatcher::fire(Dispatcher::TWO_FACTOR_DISABLED, ['user' => $user]);
        SecurityNotice::send($user, SecurityNotice::TWO_FACTOR_DISABLED);

        return response()->success(
            lang('auth.two_factor_disabled_success'),
            route('pageTwoFactorSettings')
        );
    }

    public function backupCodes(Request $request)
    {
        $request->validate(Config::rules('two_factor_disable'));

        $user = $this->modx->user;
        if (!TwoFactor::isEnabled($user)) {
            return response()->error(lang('auth.two_factor_not_enabled'));
        }

        if ($refusal = $this->confirmOwner($user, $request)) {
            return $refusal;
        }

        $codes = TwoFactor::regenerateBackupCodes($user, (int)Config::get('two_factor_backup_codes', 8));
        $_SESSION[static::CODES] = $codes;

        SecurityNotice::send($user, SecurityNotice::BACKUP_CODES);

        return response()
            ->append(['backup_codes' => $codes])
            ->success(lang('auth.two_factor_codes_regenerated'), route('pageTwoFactorSettings'));
    }

    /* ------------------------------------------------------------------ */

    /**
     * Общий выключатель. Выключенный второй фактор перестаёт требоваться при
     * входе и исчезает из профиля, но сохранённые секреты остаются — так сайт,
     * запертый снаружи, снова открывается одной строкой в конфиге.
     */
    protected function guardEnabled(): void
    {
        if (!Config::get('two_factor_enabled', true)) {
            abort(404);
        }
    }

    /**
     * Ожидание ввода кода, если оно ещё живо.
     */
    protected function pending(): ?array
    {
        $pending = $_SESSION[static::PENDING] ?? null;

        if (!is_array($pending) || ($pending['expires'] ?? 0) < time()) {
            $this->forget(static::PENDING);

            return null;
        }

        return $pending;
    }

    /**
     * Секрет живёт в сессии, а не в профиле, пока пользователь не доказал, что
     * завёл его в приложении.
     */
    protected function startSetup(): string
    {
        $setup = $_SESSION[static::SETUP] ?? null;

        if (is_array($setup) && ($setup['expires'] ?? 0) >= time() && !empty($setup['secret'])) {
            return $setup['secret'];
        }

        $secret = Totp::generateSecret();
        $_SESSION[static::SETUP] = [
            'secret' => $secret,
            'expires' => time() + 900,
        ];

        return $secret;
    }

    /**
     * QR-код ссылки частями для шаблона (Support\QrCode::svgParts()) или null.
     * Рисуется в самой странице: отдельный адрес-картинка нёс бы секрет в URL
     * и в журналы сервера. Не вышло — остаются ссылка и ключ текстом.
     */
    protected function qrCode(string $uri): ?array
    {
        if (!Config::get('two_factor_qr', true)) {
            return null;
        }

        try {
            return QrCode::svgParts($uri, (int)Config::get('two_factor_qr_module', QrCode::DEFAULT_MODULE));
        } catch (\Throwable $e) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, '[pbAuth] QR-код второго фактора не построен: ' . $e->getMessage());

            return null;
        }
    }

    protected function issuer(): string
    {
        return (string)(Config::get('two_factor_issuer')
            ?: $this->modx->getOption('site_name', null, 'MODX'));
    }

    /**
     * Подтверждение действия со вторым фактором: текущим паролем или
     * действующим кодом (TwoFactorConfirm). null — подтверждено, иначе ответ
     * с отказом.
     *
     * Код сверяется TwoFactor::verify(), то есть тратится, как при входе:
     * интервал запоминается, резервный код вычёркивается. Попытки кода идут в
     * тот же счётчик, что при входе.
     */
    protected function confirmOwner($user, Request $request)
    {
        $passwordless = SocialAccounts::isPasswordless($user);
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
                : ['password' => lang('auth.two_factor_confirm_required')]);
        }

        if ($method === TwoFactorConfirm::PASSWORD) {
            if ($this->passwordMatches($user, $password)) {
                return null;
            }

            return response()->error('', [
                'password' => lang('auth.old_password_error'),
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

        RateLimiter::clear(static::attemptsKey($user));

        return null;
    }

    protected function passwordMatches($user, ?string $password): bool
    {
        return !empty($password) && $user->passwordMatches($password);
    }

    protected function pull(string $key)
    {
        $value = $_SESSION[$key] ?? null;
        $this->forget($key);

        return $value;
    }

    protected function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }
}
