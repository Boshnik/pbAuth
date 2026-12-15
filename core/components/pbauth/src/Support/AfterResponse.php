<?php

namespace Boshnik\PbAuth\Support;

use Boshnik\PageBlocks\Support\Log;

/**
 * Работа, которую клиент ждать не должен: письма сброса пароля, повторного
 * подтверждения и входа по письму.
 *
 * Пока письмо уходило внутри запроса, ответ на известную почту приходил на
 * время SMTP-сессии позже, чем на неизвестную, и по задержке было видно, есть
 * ли такой аккаунт, - хотя текст ответа одинаковый. Под PHP-FPM задания
 * выполняются после fastcgi_finish_request(): клиент уже получил ответ, и оба
 * случая отвечают за одно время. Без FPM (mod_php, CLI, тесты) задание
 * выполняется сразу, как раньше.
 *
 * Сессию закрываем до того, как отпустить клиента: следующий его запрос
 * (страница ввода кода после «войти по письму») иначе пришёл бы раньше, чем
 * сессия этого запишется, и не нашёл бы в ней ожидающий вход.
 */
class AfterResponse
{
    /** @var callable[] */
    private static array $jobs = [];

    private static bool $registered = false;

    public static function run(callable $job): void
    {
        if (!function_exists('fastcgi_finish_request')) {
            $job();

            return;
        }

        self::$jobs[] = $job;

        if (!self::$registered) {
            self::$registered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** @internal Вызывается из register_shutdown_function. */
    public static function flush(): void
    {
        if (!self::$jobs) {
            return;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        fastcgi_finish_request();

        while ($job = array_shift(self::$jobs)) {
            try {
                $job();
            } catch (\Throwable $e) {
                Log::error('[pbAuth] AfterResponse: ' . $e->getMessage());
            }
        }
    }
}
