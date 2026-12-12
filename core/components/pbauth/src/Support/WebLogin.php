<?php

namespace Boshnik\PbAuth\Support;

/**
 * Правила процессора входа MODX (`Security/Login.php`), нужные там, где вход
 * идёт мимо него: второй фактор, подтверждение почты, соцсеть.
 *
 * Здесь только решения, без MODX: что значит ответ `OnBeforeWebLogin`, какие
 * настройки пользователя запрещают вход и сколько живёт cookie. События и
 * чтение настроек — в AuthController.
 */
class WebLogin
{
    /**
     * Ответ `OnBeforeWebLogin`: null — вход разрешён, строка — отказ (пустая,
     * если обработчик вернул не текст; вызывающий подставит общий).
     *
     * Как процессор: берётся первый ответ, не равный true, и он запрещает вход,
     * только если не пуст. Обработчик, вернувший false, null или пустую строку,
     * вход не останавливает, а ответы после первого не-true не читаются.
     */
    public static function denial($response): ?string
    {
        if (!is_array($response)) {
            return null;
        }

        foreach ($response as $value) {
            if ($value === true) {
                continue;
            }

            if (empty($value)) {
                return null;
            }

            return is_scalar($value) ? (string)$value : '';
        }

        return null;
    }

    /**
     * Ключ лексикона `core:login`, если настройки пользователя запрещают вход
     * сейчас, иначе null. Копия `checkUserSettings()`.
     *
     * @param array $settings пары [ключ, значение] в порядке, в каком их
     *                        отдаёт база: процессор останавливается на первой
     *                        запрещающей
     * @param int $weekday    `getdate()['wday']`: 0 — воскресенье
     */
    public static function settingsDenial(array $settings, string $ip, int $weekday): ?string
    {
        foreach ($settings as $setting) {
            [$key, $value] = array_values((array)$setting) + [null, ''];
            $value = (string)$value;

            if ($key === 'allowed_ip'
                && !in_array($ip, explode(',', str_replace(' ', '', $value)), true)
            ) {
                return 'login_blocked_ip';
            }

            if ($key === 'allowed_days' && strpos($value, (string)($weekday + 1)) === false) {
                return 'login_blocked_time';
            }
        }

        return null;
    }

    /**
     * Время жизни cookie сессии для `$_SESSION['modx.<ctx>.session.cookie.lifetime']`:
     * с «запомнить меня» — `lifetime`, без него 0, то есть до закрытия браузера.
     */
    public static function cookieLifetime(bool $remember, int $lifetime): int
    {
        return $remember ? $lifetime : 0;
    }
}
