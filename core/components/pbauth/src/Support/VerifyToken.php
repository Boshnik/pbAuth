<?php

namespace Boshnik\PbAuth\Support;

/**
 * Годится ли `remote_key` пользователя как токен подтверждения почты.
 *
 * Срок ссылки лежит в `remote_data` под ключом `verify_expires` — другим, чем
 * `expires` у сброса пароля, чтобы ResetToken по-прежнему не принимал токен
 * подтверждения, а этот класс — токен сброса.
 *
 * Токены, выданные до появления срока, лежат в базе открытым текстом при
 * пустом `remote_data` (legacy()). Переходный период кончился: такой токен
 * недействителен, и бессрочная ссылка из давнего письма аккаунт больше не
 * активирует - человек просит новое письмо. Именно INVALID, а не EXPIRED:
 * истёкший срок для StaleRegistration значит «запись можно удалить», а с
 * пустым `remote_data` лежат и аккаунты, перенесённые со старого сайта.
 *
 * Класс без зависимостей от MODX: его проверяет tests/tokens.php.
 */
class VerifyToken
{
    public const EXPIRES = 'verify_expires';

    public const VALID = 'valid';
    public const EXPIRED = 'expired';
    public const INVALID = 'invalid';

    public static function remoteData(int $expires): string
    {
        return json_encode([static::EXPIRES => $expires]);
    }

    public static function decode($remoteData): array
    {
        if (is_string($remoteData)) {
            $remoteData = $remoteData === '' ? [] : json_decode($remoteData, true);
        }

        return is_array($remoteData) ? $remoteData : [];
    }

    public static function expires($remoteData): int
    {
        return (int)(static::decode($remoteData)[static::EXPIRES] ?? 0);
    }

    /**
     * Токен, выданный до появления срока: `remote_data` пуст.
     */
    public static function legacy($remoteData): bool
    {
        return static::decode($remoteData) === [];
    }

    /**
     * VALID, EXPIRED или INVALID.
     *
     * Активному подтверждать нечего. Срок `verify_expires` — до какого
     * момента ссылка годна включительно. Пустой `remote_data` — старый токен
     * без срока, он недействителен. Всё остальное, включая срок сброса пароля `expires`, —
     * не токен подтверждения.
     */
    public static function state(bool $active, $remoteData, int $now): string
    {
        if ($active) {
            return static::INVALID;
        }

        $data = static::decode($remoteData);

        if ($data === []) {
            return static::INVALID;
        }

        if (isset($data['expires']) || !isset($data[static::EXPIRES])) {
            return static::INVALID;
        }

        $expires = (int)$data[static::EXPIRES];
        if ($expires <= 0) {
            return static::INVALID;
        }

        return $expires >= $now ? static::VALID : static::EXPIRED;
    }
}
