<?php

namespace Boshnik\PbAuth\Support;

/**
 * Одноразовые токены ссылок из писем: подтверждение почты, сброс пароля.
 *
 * В базе (`modx_users.remote_key`) лежит не сам токен, а его sha256, в письмо
 * уходит исходный. Иначе утёкший дамп или резервная копия базы — это готовые
 * ссылки сброса пароля и подтверждения на каждый ожидающий аккаунт. Медленный
 * хеш не нужен: токен — 256 случайных бит, перебирать его бессмысленно.
 *
 * Класс без зависимостей от MODX: его проверяет tests/tokens.php.
 */
class Token
{
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Похоже ли на токен, который выдаёт generate(). Нужно переходному пути:
     * открытый текст в базе ищется только для токена такого вида.
     */
    public static function wellFormed($token): bool
    {
        return is_string($token) && preg_match('/^[a-f0-9]{64}\z/', $token) === 1;
    }
}
