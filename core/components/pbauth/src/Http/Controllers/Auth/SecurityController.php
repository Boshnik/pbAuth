<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\SecurityNotice;
use Boshnik\PbAuth\Support\UserAgent;

/**
 * Страница «Безопасность» в профиле: последние входы в аккаунт и кнопка
 * «Выйти на всех устройствах».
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

        return $this->page('profile', 'security', [
            'title' => lang('auth.security_title'),
            'log_enabled' => $logEnabled,
            'entries' => $logEnabled ? $this->entries(LoginLog::recent($userId, static::ENTRIES)) : [],
            'logout_everywhere' => LogoutEverywhere::enabled(),
        ]);
    }

    /**
     * Закрывает все сессии пользователя, кроме этой (Support\LogoutEverywhere).
     */
    public function logoutEverywhere()
    {
        if (!LogoutEverywhere::enabled()) {
            abort(404);
        }

        $user = $this->modx->user;
        LogoutEverywhere::revoke((int)$user->get('id'));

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
