<?php

namespace Boshnik\PbAuth\Support;

/**
 * Короткое описание устройства по строке User-Agent: «Chrome, Windows».
 *
 * Для журнала входов, а не для статистики: человеку достаточно узнать свой
 * браузер и систему и заметить чужие. Поэтому без сторонних библиотек и без
 * версий — только самые частые браузеры и системы. Что не распознано —
 * пустая строка, и страница пишет «неизвестное устройство».
 *
 * Порядок проверок важен: Edge, Opera и Яндекс.Браузер пишут о себе ещё и
 * «Chrome» и «Safari», Chrome пишет «Safari», Android — «Linux», а iOS —
 * «Mac OS X».
 */
class UserAgent
{
    protected const BROWSERS = [
        '~\bEdg(e|A|iOS)?/~' => 'Edge',
        '~\bOPR/|\bOpera\b~' => 'Opera',
        '~\bYaBrowser/~' => 'Yandex Browser',
        '~\bSamsungBrowser/~' => 'Samsung Internet',
        '~\bFirefox/|\bFxiOS/~' => 'Firefox',
        '~\bChrome/|\bCriOS/|\bChromium/~' => 'Chrome',
        '~\bVersion/[\d.]+.*\bSafari/~' => 'Safari',
    ];

    protected const SYSTEMS = [
        '~\bAndroid\b~' => 'Android',
        '~\b(iPhone|iPad|iPod)\b~' => 'iOS',
        '~\bWindows\b~' => 'Windows',
        '~\bCrOS\b~' => 'ChromeOS',
        '~\b(Macintosh|Mac OS X)\b~' => 'macOS',
        '~\bLinux\b~' => 'Linux',
    ];

    public static function describe(?string $userAgent): string
    {
        $userAgent = (string)$userAgent;
        if (trim($userAgent) === '') {
            return '';
        }

        $parts = array_filter([
            static::match($userAgent, static::BROWSERS),
            static::match($userAgent, static::SYSTEMS),
        ]);

        return implode(', ', $parts);
    }

    protected static function match(string $userAgent, array $patterns): string
    {
        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $userAgent)) {
                return $name;
            }
        }

        return '';
    }
}
