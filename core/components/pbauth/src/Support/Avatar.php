<?php

namespace Boshnik\PbAuth\Support;

/**
 * Файлы аватаров: какую картинку можно удалить и как забрать фото провайдера
 * к себе. Без MODX — корень сайта передаёт вызывающий.
 *
 * Удаляется только то, что лежит в каталоге аватаров именно этого
 * пользователя (`avatar_path` с подставленным id). Фото из других мест —
 * перенесённые `/assets/images/users/…`, общие заглушки, чужие каталоги — не
 * удаляются никогда: путь в профиле мог прийти откуда угодно, а файл может
 * быть общим.
 */
class Avatar
{
    public const MAX_BYTES = 2097152;

    /** Больше — не аватар; и раскодировать такое GD — сотни мегабайт памяти. */
    public const MAX_PIXELS = 16777216;

    public const TIMEOUT = 5;
    public const MAX_REDIRECTS = 3;

    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    protected const EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];

    /**
     * Каталог аватаров пользователя относительно корня сайта, без слэшей по
     * краям. Пустая строка — общего для всех каталога (шаблон без `:user_id`)
     * или небезопасного шаблона: удалять в таком нельзя.
     */
    public static function userDir(string $template, int $userId): string
    {
        if ($userId < 1 || strpos($template, ':user_id') === false) {
            return '';
        }

        $dir = trim(strtr(trim($template), [':user_id' => (string)$userId]), '/');

        return static::safeRelative($dir) ? $dir : '';
    }

    /**
     * Абсолютный путь файла, который можно удалить, или null.
     *
     * Можно, только если путь из профиля — локальный, без `..`, указывает на
     * существующий файл картинки, и после realpath() файл лежит внутри
     * каталога аватаров этого пользователя, а сам каталог — внутри корня
     * сайта. Ссылка, ведущая из каталога наружу, не проходит: сравниваются
     * настоящие пути.
     */
    public static function removablePath(string $photo, string $template, int $userId, string $basePath): ?string
    {
        $photo = trim($photo);
        if ($photo === '' || preg_match('~^(//|[a-z][a-z0-9+.\-]*:)~i', $photo)) {
            return null;
        }

        $photo = ltrim($photo, '/');
        if (!static::safeRelative($photo)) {
            return null;
        }

        $extension = strtolower(pathinfo($photo, PATHINFO_EXTENSION));
        if (!in_array($extension, static::EXTENSIONS, true)) {
            return null;
        }

        $dir = static::userDir($template, $userId);
        if ($dir === '' || $basePath === '') {
            return null;
        }

        $base = rtrim($basePath, '/') . '/';
        $realBase = realpath($base);
        $realDir = realpath($base . $dir);
        $realFile = realpath($base . $photo);

        if ($realBase === false || $realDir === false || $realFile === false) {
            return null;
        }

        if (!is_dir($realDir) || !is_file($realFile) || $realDir === $realBase) {
            return null;
        }

        if (strpos($realDir, $realBase . DIRECTORY_SEPARATOR) !== 0
            || strpos($realFile, $realDir . DIRECTORY_SEPARATOR) !== 0
        ) {
            return null;
        }

        return $realFile;
    }

    /**
     * Удаляет прежний аватар, если removablePath() разрешает. Говорит, удалён
     * ли файл.
     */
    public static function remove(string $photo, string $template, int $userId, string $basePath): bool
    {
        $path = static::removablePath($photo, $template, $userId, $basePath);

        return $path !== null && @unlink($path);
    }

    /**
     * Удаляет каталог аватаров пользователя целиком (при удалении аккаунта).
     * Только если шаблон содержит `:user_id` и каталог лежит внутри корня сайта.
     */
    public static function removeUserDir(string $template, int $userId, string $basePath): bool
    {
        $dir = static::userDir($template, $userId);
        if ($dir === '' || $basePath === '') {
            return false;
        }

        $base = rtrim($basePath, '/') . '/';
        $realBase = realpath($base);
        $realDir = realpath($base . $dir);

        if ($realBase === false || $realDir === false || !is_dir($realDir) || $realDir === $realBase) {
            return false;
        }

        if (strpos($realDir, $realBase . DIRECTORY_SEPARATOR) !== 0) {
            return false;
        }

        $items = @scandir($realDir);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $entry = $realDir . DIRECTORY_SEPARATOR . $item;
                if (is_file($entry) || is_link($entry)) {
                    @unlink($entry);
                }
            }
        }

        return @rmdir($realDir);
    }

    /**
     * Скачивает картинку провайдера в каталог аватаров пользователя и отдаёт
     * путь относительно корня сайта; пустая строка, если не вышло.
     *
     * Только https, и перенаправления тоже только на https; тайм-аут, предел
     * MAX_BYTES, файл обязан раскодироваться как jpeg, png или webp. Имя
     * генерирует сервер. Не получилось — пустая строка, а не исключение:
     * регистрация из-за фотографии не падает.
     */
    public static function download(string $url, string $template, int $userId, string $basePath): string
    {
        $dir = static::userDir($template, $userId);
        if ($dir === '' || $basePath === '' || !static::isHttps($url)) {
            return '';
        }

        $binary = static::fetch($url);
        $extension = static::imageExtension($binary);
        if ($extension === null) {
            return '';
        }

        $absolute = rtrim($basePath, '/') . '/' . $dir;
        if (!is_dir($absolute) && !@mkdir($absolute, 0755, true) && !is_dir($absolute)) {
            return '';
        }

        $name = bin2hex(random_bytes(10)) . '.' . $extension;
        if (@file_put_contents($absolute . '/' . $name, $binary, LOCK_EX) === false) {
            return '';
        }

        return $dir . '/' . $name;
    }

    public static function isHttps(string $url): bool
    {
        if ($url === '' || preg_match('~[\x00-\x20\x7F\\\\]~', $url)) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'https'
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    /**
     * Расширение для байтов картинки или null, если это не jpeg, png или
     * webp, они больше предела или не раскодировались.
     */
    public static function imageExtension(string $binary): ?string
    {
        if ($binary === '' || strlen($binary) > static::MAX_BYTES) {
            return null;
        }

        $info = @getimagesizefromstring($binary);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            return null;
        }

        $extension = static::TYPES[$info['mime'] ?? ''] ?? null;
        if ($extension === null || $info[0] * $info[1] > static::MAX_PIXELS) {
            return null;
        }

        // Заголовок может быть настоящим, а дальше — что угодно. Раскодируем,
        // если GD умеет этот формат.
        if (function_exists('imagecreatefromstring') && static::gdSupports($info['mime'])) {
            $image = @imagecreatefromstring($binary);
            if ($image === false) {
                return null;
            }
            imagedestroy($image);
        }

        return $extension;
    }

    protected static function gdSupports(string $mime): bool
    {
        if (!function_exists('imagetypes')) {
            return false;
        }

        $flags = [
            'image/jpeg' => defined('IMG_JPG') ? IMG_JPG : 0,
            'image/png' => defined('IMG_PNG') ? IMG_PNG : 0,
            'image/webp' => defined('IMG_WEBP') ? IMG_WEBP : 0,
        ];

        return !empty($flags[$mime]) && (imagetypes() & $flags[$mime]);
    }

    /**
     * Является ли IP публичным (не loopback, не частная сеть, не link-local).
     */
    public static function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * Тело ответа или пустая строка. Чтение обрывается, едва тело перерастёт
     * MAX_BYTES, — не после того, как скачано всё.
     *
     * Каждый переход (до MAX_REDIRECTS) проверяется вручную: только https и
     * только публичный IP, закрепляемый через CURLOPT_RESOLVE (защита от SSRF
     * и DNS rebinding).
     */
    protected static function fetch(string $url): string
    {
        if (!function_exists('curl_init')) {
            return '';
        }

        $current = $url;
        for ($hop = 0; $hop <= static::MAX_REDIRECTS; $hop++) {
            if (!static::isHttps($current)) {
                return '';
            }

            $parts = parse_url($current);
            $host = strtolower((string)($parts['host'] ?? ''));
            $port = isset($parts['port']) ? (int)$parts['port'] : 443;
            $ip = static::resolvePublicIp($host);
            if ($ip === null) {
                return '';
            }

            $body = '';
            $ch = curl_init($current);

            $options = [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => static::TIMEOUT,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_USERAGENT => 'pbAuth avatar',
                CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > static::MAX_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;

                    return strlen($chunk);
                },
            ];

            if (defined('CURLOPT_PROTOCOLS_STR')) {
                $options[CURLOPT_PROTOCOLS_STR] = 'https';
            } else {
                $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            }

            curl_setopt_array($ch, $options);

            $ok = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $location = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            curl_close($ch);

            if ($ok === false) {
                return '';
            }

            if ($code >= 300 && $code < 400 && $location !== '') {
                $current = $location;
                continue;
            }

            return $code >= 200 && $code < 300 ? $body : '';
        }

        return '';
    }

    /**
     * Разрешает хост в публичный IP. Если хотя бы один из адресов хоста
     * частный или зарезервированный, хост отклоняется целиком.
     */
    protected static function resolvePublicIp(string $host): ?string
    {
        if ($host === '') {
            return null;
        }

        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return static::isPublicIp($bare) ? $bare : null;
        }

        $ips = [];
        $records = function_exists('dns_get_record') ? @dns_get_record($host, DNS_A | DNS_AAAA) : false;
        if (is_array($records)) {
            foreach ($records as $record) {
                $addr = (string)($record['ip'] ?? $record['ipv6'] ?? '');
                if ($addr !== '') {
                    $ips[] = $addr;
                }
            }
        }

        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }

        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (!static::isPublicIp($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    /**
     * Относительный путь без `..`, обратных слэшей и управляющих символов.
     */
    protected static function safeRelative(string $path): bool
    {
        if ($path === '' || preg_match('~[\x00-\x1F\x7F\\\\]~', $path)) {
            return false;
        }

        return !in_array('..', explode('/', $path), true);
    }
}
