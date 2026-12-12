<?php

namespace Boshnik\PbAuth\Support;

/**
 * Метка состояния для провайдеров без перенаправления (Telegram).
 *
 * Подпись Telegram доказывает, что данные выдал Telegram, но не то, что их
 * принёс тот же человек, чей браузер их открыл. Без метки чужие подписанные
 * данные, подсунутые ссылкой вошедшему пользователю, привязали бы чужой
 * Telegram к его аккаунту.
 *
 * Метка выдаётся при отрисовке страницы с виджетом и живёт в сессии отдельным
 * ключом, а не в одноразовом слоте перенаправления: страниц с виджетом может
 * быть открыто несколько, и вход из одной вкладки не должен ломать другую.
 * Каждая отрисовка продлевает срок, сама метка при этом не меняется.
 */
class SocialState
{
    public const KEY = 'pbauth.social_widget';
    public const TTL = 3600;

    public static function issue(): string
    {
        $now = time();
        $state = static::valid($_SESSION[static::KEY] ?? null, $now) ?? bin2hex(random_bytes(16));

        $_SESSION[static::KEY] = [
            'state' => $state,
            'expires' => $now + static::TTL,
        ];

        return $state;
    }

    public static function verify($given): bool
    {
        return static::matches($_SESSION[static::KEY] ?? null, $given, time());
    }

    public static function valid($stored, int $now): ?string
    {
        if (!is_array($stored) || (int)($stored['expires'] ?? 0) < $now) {
            return null;
        }

        $state = $stored['state'] ?? '';

        return is_string($state) && $state !== '' ? $state : null;
    }

    public static function matches($stored, $given, int $now): bool
    {
        $state = static::valid($stored, $now);

        return $state !== null && is_string($given) && $given !== '' && hash_equals($state, $given);
    }
}
