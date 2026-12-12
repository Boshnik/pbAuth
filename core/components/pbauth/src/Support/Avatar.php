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

    public const TIMEOUT = 10;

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
     * Тело ответа или пустая строка. Чтение обрывается, едва тело перерастёт
     * MAX_BYTES, — не после того, как скачано всё.
     */
    protected static function fetch(string $url): string
    {
        if (!function_exists('curl_init')) {
            return '';
        }

        $body = '';
        $ch = curl_init($url);

        $options = [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => static::TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'pbAuth avatar',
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
            $options[CURLOPT_REDIR_PROTOCOLS_STR] = 'https';
        } else {
            $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
            $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }

        curl_setopt_array($ch, $options);

        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return $ok !== false && $code >= 200 && $code < 300 ? $body : '';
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
