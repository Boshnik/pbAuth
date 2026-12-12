<?php

namespace Boshnik\PbAuth\Support;

/**
 * Куда можно вернуть пользователя по адресу, присланному из формы или ссылки.
 *
 * Годится только путь внутри сайта: один ведущий `/`, без обратной косой и без
 * управляющих символов. Браузер считает `\` за `/` и выкидывает табуляции и
 * переводы строк из адреса, поэтому `/\evil.com` и `/<TAB>/evil.com` для него —
 * то же, что `//evil.com`, то есть чужой хост.
 *
 * Класс без зависимостей от MODX: его проверяет tests/safe-redirect.php.
 */
class SafeRedirect
{
    /**
     * Путь как есть или пустая строка, если он негоден. Значение по умолчанию
     * подставляет вызывающий.
     */
    public static function path($target): string
    {
        if (!is_string($target)) {
            return '';
        }

        $target = trim($target);

        if ($target === '' || $target[0] !== '/') {
            return '';
        }

        if (isset($target[1]) && $target[1] === '/') {
            return '';
        }

        if (strpos($target, '\\') !== false || preg_match('/[\x00-\x1F\x7F]/', $target)) {
            return '';
        }

        return $target;
    }
}
