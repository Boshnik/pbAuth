<?php

namespace Boshnik\PbAuth\Support;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PageBlocks\Support\Mail;

/**
 * Письмо владельцу аккаунта о событии безопасности: сменён пароль, включён
 * или выключен второй фактор, привязана соцсеть и так далее.
 *
 * Зачем: без него человек узнаёт о захвате аккаунта, только когда уже не
 * может войти. Письмо приходит на почту, которую злоумышленник ещё не
 * сменил, и даёт ссылку на восстановление пароля.
 *
 * В письме — что произошло, когда и с какого адреса. Ни паролей, ни кодов,
 * ни токенов: письмо уходит открытым текстом и лежит в ящике годами.
 *
 * Отправка не должна ломать действие, о котором письмо: пароль уже сменён,
 * и ответить на это ошибкой нельзя. Поэтому любой сбой — строка в лог MODX
 * и false, а не исключение.
 */
class SecurityNotice
{
    public const PASSWORD_CHANGED = 'password_changed';
    public const PASSWORD_RESET = 'password_reset';
    public const TWO_FACTOR_ENABLED = 'two_factor_enabled';
    public const TWO_FACTOR_DISABLED = 'two_factor_disabled';
    public const BACKUP_CODES = 'backup_codes';
    public const SOCIAL_LINKED = 'social_linked';
    public const SOCIAL_UNLINKED = 'social_unlinked';
    public const EMAIL_CHANGED = 'email_changed';
    public const LOGOUT_EVERYWHERE = 'logout_everywhere';
    public const TRUSTED_DEVICE_ADDED = 'trusted_device_added';
    public const TRUSTED_DEVICES_FORGOTTEN = 'trusted_devices_forgotten';
    public const PASSKEY_ADDED = 'passkey_added';
    public const PASSKEY_REMOVED = 'passkey_removed';

    public const EVENTS = [
        self::PASSWORD_CHANGED,
        self::PASSWORD_RESET,
        self::TWO_FACTOR_ENABLED,
        self::TWO_FACTOR_DISABLED,
        self::BACKUP_CODES,
        self::SOCIAL_LINKED,
        self::SOCIAL_UNLINKED,
        self::EMAIL_CHANGED,
        self::LOGOUT_EVERYWHERE,
        self::TRUSTED_DEVICE_ADDED,
        self::TRUSTED_DEVICES_FORGOTTEN,
        self::PASSKEY_ADDED,
        self::PASSKEY_REMOVED,
    ];

    /**
     * Включено ли письмо о событии настройкой `notifications`.
     *
     * Настройка — словарь «событие → true/false»; события, которого в нём
     * нет, это не выключает. `false` вместо словаря выключает все письма
     * разом. Неизвестное событие — всегда нет: опечатка в вызове не должна
     * слать письмо без темы.
     */
    public static function isEnabled(string $event, $notifications): bool
    {
        if (!in_array($event, static::EVENTS, true)) {
            return false;
        }

        if ($notifications === false) {
            return false;
        }

        if (!is_array($notifications) || !array_key_exists($event, $notifications)) {
            return true;
        }

        return (bool)$notifications[$event];
    }

    public static function enabled(string $event): bool
    {
        return static::isEnabled($event, Config::get('notifications', []));
    }

    /**
     * Шлёт письмо. `$context` — подстановки текста события (`provider`,
     * `email`, `name` — имя ключа доступа). `$email` — куда слать, если не на почту профиля: смена почты
     * сообщается на прежний адрес. true — письмо ушло.
     */
    public static function send($user, string $event, array $context = [], ?string $email = null): bool
    {
        if (!$user || !static::enabled($event)) {
            return false;
        }

        try {
            if ($email === null) {
                $profile = $user->getOne('Profile');
                $email = $profile ? (string)$profile->get('email') : '';
            }

            $email = filter_var(trim($email), FILTER_VALIDATE_EMAIL);
            if (!$email) {
                return false;
            }

            $data = static::data($user, $event, $context);
            $subject = lang("auth.security_subject_{$event}");
            $userId = (int)$user->get('id');

            $deliver = static function () use ($email, $data, $subject, $event, $userId): bool {
                try {
                    $mail = Mail::to($email, (string)($data['username'] ?? ''))
                        ->subject($subject)
                        ->view('file:auth/chunks/email.securityNotice', $data);
                    if (method_exists($mail, 'context')) {
                        $mail->context('pbauth.security_' . $event);
                    }
                    $sent = $mail->send();

                    if (!$sent) {
                        static::log("[pbAuth] Письмо о событии {$event} пользователю {$userId} не ушло");
                    }

                    return (bool)$sent;
                } catch (\Throwable $e) {
                    static::log("[pbAuth] Письмо о событии {$event} пользователю {$userId}: " . $e->getMessage());

                    return false;
                }
            };

            if (function_exists('fastcgi_finish_request')) {
                AfterResponse::run($deliver);

                return true;
            }

            return $deliver();
        } catch (\Throwable $e) {
            static::log("[pbAuth] Письмо о событии {$event} пользователю " . (int)($user->id ?? 0) . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Данные шаблона. Тексты собираются здесь, чтобы шаблон сайта на своём
     * макете не повторял выбор строки по событию.
     */
    public static function data($user, string $event, array $context = [], ?int $time = null, ?string $ip = null): array
    {
        $replace = [];
        foreach (['provider', 'email', 'name'] as $key) {
            $replace[$key] = (string)($context[$key] ?? '');
        }

        return [
            'event' => $event,
            'username' => (string)$user->get('username'),
            'subject' => lang("auth.security_subject_{$event}"),
            'text' => lang("auth.security_text_{$event}", $replace),
            'time' => static::formatTime($time ?? time()),
            'ip' => $ip ?? static::clientIp(),
            'forgotUrl' => rtrim(MODX_SITE_URL, '/') . '/forgot-password',
        ];
    }

    public static function formatTime(int $time): string
    {
        return date('d.m.Y H:i T', $time);
    }

    public static function clientIp(): string
    {
        if (class_exists(Request::class)) {
            return (string)Request::getInstance()->ip();
        }

        $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
    }

    protected static function log(string $message): void
    {
        if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX) {
            $GLOBALS['modx']->log(\modX::LOG_LEVEL_ERROR, $message);
        }
    }
}
