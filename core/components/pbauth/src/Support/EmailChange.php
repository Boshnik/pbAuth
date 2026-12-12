<?php

namespace Boshnik\PbAuth\Support;

/**
 * Отложенная смена почты.
 *
 * Новый адрес из формы профиля в профиль не пишется: он ждёт в
 * `pba_user_state`, пока владелец не перейдёт по ссылке из письма, ушедшего на
 * этот адрес. Иначе тот, кто на минуту получил доступ к открытой сессии,
 * менял почту на свою и забирал аккаунт восстановлением пароля.
 *
 * Здесь — правила без MODX и базы: годна ли ссылка, что показать в профиле.
 */
class EmailChange
{
    public const VALID = 'valid';
    public const EXPIRED = 'expired';
    public const INVALID = 'invalid';

    /** Сообщение об исходе перехода по ссылке — до первой страницы профиля. */
    public const FLASH = 'pbauth.email_change_message';

    public const DEFAULT_TTL = 86400;

    public static function ttl($configured): int
    {
        $ttl = (int)$configured;

        return $ttl >= 60 ? $ttl : static::DEFAULT_TTL;
    }

    /**
     * Меняет ли введённый адрес почту. Регистр — не смена: ящик тот же, и
     * письмо ради него не нужно.
     */
    public static function differs(string $current, string $requested): bool
    {
        $requested = trim($requested);

        return $requested !== '' && strcasecmp(trim($current), $requested) !== 0;
    }

    /**
     * Годна ли ссылка. `$row` — строка состояния, найденная по хешу токена;
     * ссылка годится только тому, кто сейчас вошёл: чужая ссылка в своей
     * сессии ничего не меняет.
     */
    public static function check(?array $row, int $currentUserId, int $now): string
    {
        if (!$row || $currentUserId <= 0 || (int)($row['user_id'] ?? 0) !== $currentUserId) {
            return static::INVALID;
        }

        if (trim((string)($row['pending_email'] ?? '')) === '') {
            return static::INVALID;
        }

        $expires = (int)($row['pending_email_expires'] ?? 0);

        return $expires >= $now ? static::VALID : static::EXPIRED;
    }

    /**
     * Ожидающий адрес для показа в профиле или null: истёкший не показываем,
     * подтвердить его уже нельзя.
     */
    public static function pending(?array $row, int $now): ?array
    {
        $email = trim((string)($row['pending_email'] ?? ''));
        $expires = (int)($row['pending_email_expires'] ?? 0);

        if ($email === '' || $expires < $now) {
            return null;
        }

        return ['email' => $email, 'expires' => $expires];
    }

    /**
     * Что показать в профиле: ожидающий адрес и сообщение об исходе перехода
     * по ссылке. Сообщение забирается из сессии — второй раз не покажется.
     */
    public static function status(int $userId): array
    {
        // Страница профиля спрашивает дважды: контроллер для своей формы и
        // форма сайта функцией шаблона. Сообщение должно дойти до обеих.
        if (isset(static::$status[$userId])) {
            return static::$status[$userId];
        }

        $message = null;
        if (isset($_SESSION[static::FLASH]) && is_array($_SESSION[static::FLASH])) {
            $message = $_SESSION[static::FLASH];
            unset($_SESSION[static::FLASH]);
        }

        return static::$status[$userId] = [
            'pending' => $userId > 0 ? static::pending(UserState::row($userId), time()) : null,
            'message' => $message,
        ];
    }

    /** @var array<int, array> */
    protected static $status = [];

    public static function flash(string $type, string $text): void
    {
        $_SESSION[static::FLASH] = ['type' => $type, 'text' => $text];
    }
}
