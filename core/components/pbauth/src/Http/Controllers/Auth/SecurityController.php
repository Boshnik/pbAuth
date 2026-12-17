<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Social\SocialAccounts;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailLogin;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\Passkeys;
use Boshnik\PbAuth\Support\PasswordLeak;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\TrustedDevices;
use Boshnik\PbAuth\Support\TwoFactor;
use Boshnik\PbAuth\Support\UserAgent;

/**
 * Страница «Безопасность» в профиле: последние входы в аккаунт, кнопка
 * «Выйти на всех устройствах», доверенные устройства и ключи доступа
 * (добавляет и удаляет их PasskeyController).
 *
 * Человек видит, когда, откуда и каким способом входили в его аккаунт, и
 * замечает чужое. Всё, что печатается, кроме меток, пришло от клиента
 * (User-Agent) или из базы — шаблон экранирует каждую печать.
 */
class SecurityController extends AuthController
{
    public const ENTRIES = 20;

    public function show()
    {
        $this->guardAvailable();

        $userId = (int)$this->modx->user->get('id');
        $logEnabled = LoginLog::enabled();
        $trustEnabled = TrustedDevices::enabled();
        $devices = $trustEnabled ? $this->devices(TrustedDevices::listFor($userId)) : [];

        return $this->page('profile', 'security', [
            'title' => lang('auth.security_title'),
            'log_enabled' => $logEnabled,
            'entries' => $logEnabled ? $this->entries(LoginLog::recent($userId, static::ENTRIES)) : [],
            'logout_everywhere' => LogoutEverywhere::enabled(),
            'trust_enabled' => $trustEnabled,
            'trusted_devices' => $devices,
            'trusted_count' => count($devices),
            // Пароль этого входа нашёлся в утечках (Support\PasswordLeak).
            'password_leaked' => PasswordLeak::flagged($this->modx->user),
        ] + $this->passkeysData($this->modx->user));
    }

    /**
     * Раздел ключей доступа. `passkeys_password` и `passkeys_code` — чем
     * форма добавления просит подтвердить себя; ни того ни другого — у
     * человека нет ни пароля, ни второго фактора, ему хватает свежего входа
     * (`passkeys_fresh_minutes`, PasskeyController::confirmOwner()).
     */
    protected function passkeysData($user): array
    {
        if (!Passkeys::enabled()) {
            return ['passkeys_enabled' => false];
        }

        $rows = Passkeys::listFor((int)$user->get('id'));

        return [
            'passkeys_enabled' => true,
            'passkeys' => array_map(static function (array $row): array {
                $used = (int)($row['last_used_at'] ?? 0);

                return [
                    'id' => (int)($row['id'] ?? 0),
                    'name' => (string)($row['name'] ?? '') !== '' ? (string)$row['name'] : lang('auth.passkeys_default_name'),
                    'added' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
                    'used' => $used > 0 ? date('d.m.Y H:i', $used) : '',
                    'synced' => !empty($row['backed_up']),
                ];
            }, $rows),
            'passkeys_can_add' => Passkeys::underLimit(count($rows)),
            'passkeys_limit' => Passkeys::limit(),
            'passkeys_password' => !SocialAccounts::isPasswordless($user),
            'passkeys_code' => (bool)Config::get('two_factor_enabled', true) && TwoFactor::isEnabled($user),
            'passkeys_fresh_minutes' => (int)ceil(Passkeys::freshLogin() / 60),
        ];
    }

    /**
     * Забывает все доверенные устройства: при следующем входе на каждом
     * спросят код.
     */
    public function forgetDevices()
    {
        if (!TrustedDevices::enabled()) {
            abort(404);
        }

        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $user = $this->modx->user;
        $this->dropTrustedDevices((int)$user->get('id'));

        Dispatcher::fire(Dispatcher::TRUSTED_DEVICES_FORGOTTEN, ['user' => $user]);
        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::TRUSTED_DEVICES_FORGOTTEN);
        SecurityNotice::send($user, SecurityNotice::TRUSTED_DEVICES_FORGOTTEN);

        return response()->success(lang('auth.security_trusted_forgotten'), route('pageSecurity'));
    }

    /**
     * Забывает одно выбранное доверенное устройство пользователя.
     */
    public function removeDevice(Request $request)
    {
        if (!TrustedDevices::enabled()) {
            abort(404);
        }

        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $validated = $request->validate(Config::rules('trusted_device_delete'));
        $user = $this->modx->user;
        $removed = TrustedDevices::remove((int)$user->get('id'), (int)$validated['id']);
        if ($removed === null) {
            return response()->error(lang('auth.security_trusted_not_found'), [], 404);
        }

        $current = TrustedDevices::currentHash();
        if ($current !== '' && hash_equals((string)($removed['token_hash'] ?? ''), $current)) {
            TrustedDevices::clearCookie();
        }

        Dispatcher::fire(Dispatcher::TRUSTED_DEVICES_FORGOTTEN, [
            'user' => $user,
            'device_id' => (int)$validated['id'],
        ]);
        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::TRUSTED_DEVICES_FORGOTTEN);
        SecurityNotice::send($user, SecurityNotice::TRUSTED_DEVICES_FORGOTTEN);

        return response()->success(lang('auth.security_trusted_removed'), route('pageSecurity'));
    }

    /**
     * Закрывает все сессии пользователя, кроме этой (Support\LogoutEverywhere),
     * забывает доверенные устройства и гасит запросы входа из письма: ссылка,
     * ушедшая на почту до нажатия, тоже открыла бы новую сессию.
     */
    public function logoutEverywhere()
    {
        if (!LogoutEverywhere::enabled()) {
            abort(404);
        }

        if ($refusal = $this->impersonationDenial()) {
            return $refusal;
        }

        $user = $this->modx->user;
        LogoutEverywhere::revoke((int)$user->get('id'));
        $this->dropTrustedDevices((int)$user->get('id'));
        EmailLogin::forgetAll((int)$user->get('id'));

        Dispatcher::fire(Dispatcher::LOGOUT_EVERYWHERE, ['user' => $user]);
        $this->recordLogin($user, LoginLog::METHOD_PROFILE, LoginLog::LOGOUT_EVERYWHERE);
        SecurityNotice::send($user, SecurityNotice::LOGOUT_EVERYWHERE);

        return response()->success(lang('auth.security_logout_done'), route('pageSecurity'));
    }

    protected function guardAvailable(): void
    {
        if (!$this->securityPageAvailable()) {
            abort(404);
        }
    }

    /**
     * Доверенное устройство в том виде, в каком его печатает шаблон. `current`
     * — это устройство: хеш его cookie совпал со строкой.
     */
    protected function devices(array $rows): array
    {
        $current = TrustedDevices::currentHash();

        return array_map(static function (array $row) use ($current): array {
            return [
                'id' => (int)($row['id'] ?? 0),
                'device' => UserAgent::describe((string)($row['user_agent'] ?? '')) ?: lang('auth.security_device_unknown'),
                'ip' => (string)($row['ip'] ?? ''),
                'added' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
                'used' => date('d.m.Y H:i', (int)($row['last_used_at'] ?? 0)),
                'current' => $current !== '' && hash_equals((string)($row['token_hash'] ?? ''), $current),
            ];
        }, $rows);
    }

    protected function entries(array $rows): array
    {
        return array_map([$this, 'entry'], $rows);
    }

    /**
     * Строка журнала в том виде, в каком её печатает шаблон: готовые подписи
     * вместо кодов событий и способов.
     */
    protected function entry(array $row): array
    {
        $event = (string)($row['event'] ?? '');

        return [
            'date' => date('d.m.Y H:i', (int)($row['created_at'] ?? 0)),
            'event' => $this->eventLabel($event),
            'method' => $this->methodLabel((string)($row['method'] ?? ''), $event),
            'ip' => (string)($row['ip'] ?? ''),
            'device' => UserAgent::describe((string)($row['user_agent'] ?? '')) ?: lang('auth.security_device_unknown'),
            'failed' => in_array($event, [LoginLog::LOGIN_FAILED, LoginLog::TWO_FACTOR_FAILED], true),
        ];
    }

    protected function eventLabel(string $event): string
    {
        return $this->label("auth.security_event_{$event}", $event);
    }

    protected function methodLabel(string $method, string $event): string
    {
        // В способе входа менеджера лежит его id: он нужен для разбора, а
        // человеку достаточно знать, что входил администратор.
        if ($event === LoginLog::IMPERSONATE) {
            return lang('auth.security_method_manager');
        }

        if (str_starts_with($method, LoginLog::METHOD_SOCIAL)) {
            $provider = substr($method, strlen(LoginLog::METHOD_SOCIAL));

            return lang('auth.security_method_social', [
                'provider' => $this->label("auth.social_{$provider}", $provider),
            ]);
        }

        return $method === '' ? '' : $this->label("auth.security_method_{$method}", $method);
    }

    /**
     * Текст лексикона, а если ключа нет — запасное значение. Lang отдаёт на
     * неизвестный ключ сам ключ, и на странице иначе появился бы
     * `auth.security_event_...` от события, которое завёл сайт.
     */
    protected function label(string $key, string $fallback): string
    {
        $text = lang($key);

        return $text === $key ? $fallback : $text;
    }
}
