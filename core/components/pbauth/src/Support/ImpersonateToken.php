<?php

namespace Boshnik\PbAuth\Support;

/**
 * Метка для входа менеджера под пользователем.
 *
 * `/impersonate/{id}` открывается обычной ссылкой, то есть GET-запросом. Без
 * метки его мог бы сделать за менеджера кто угодно: картинка
 * `<img src="/impersonate/5">` в комментарии на самом сайте переключила бы
 * менеджера, открывшего страницу, на чужой аккаунт — и он дальше действовал бы
 * на сайте от чужого имени, не заметив этого.
 *
 * Метка выдаётся одна на сессию: менеджер и фронт делят одну PHP-сессию,
 * поэтому её кладёт в `$_SESSION` страница менеджера, а сверяет контроллер на
 * фронте. Чужой странице прочитать её неоткуда.
 *
 * Класс без зависимостей от MODX: его проверяет tests/impersonate-token.php.
 */
class ImpersonateToken
{
    public const KEY = 'pbauth.impersonate_token';

    public static function issue(): string
    {
        $stored = $_SESSION[static::KEY] ?? null;
        if (static::valid($stored)) {
            return $stored;
        }

        return $_SESSION[static::KEY] = bin2hex(random_bytes(32));
    }

    public static function verify($given): bool
    {
        return static::matches($_SESSION[static::KEY] ?? null, $given);
    }

    public static function valid($stored): bool
    {
        return is_string($stored) && preg_match('/^[a-f0-9]{64}\z/', $stored) === 1;
    }

    public static function matches($stored, $given): bool
    {
        return static::valid($stored) && is_string($given) && $given !== '' && hash_equals($stored, $given);
    }
}
