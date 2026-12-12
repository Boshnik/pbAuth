<?php
/**
 * Аватар: какой файл можно удалить и что принимается за картинку провайдера.
 *
 * Было так: замена аватара в профиле оставляла прежний файл на диске навсегда,
 * «удалить фото» очищало путь, а файл оставался открыт по прямой ссылке. А
 * регистрация через соцсеть писала в `photo` адрес картинки провайдера:
 * колонка - 255 знаков, адреса Facebook длиннее, и чужой хост в `src` видел
 * каждого посетителя.
 *
 * Стало так: прежний файл удаляется, но только из каталога аватаров этого
 * пользователя - `Support\Avatar::removablePath()`, сравнение по realpath().
 * Перенесённые `/assets/images/users/…` и общие заглушки не удаляются никогда.
 * Картинка провайдера скачивается к себе (`Avatar::download()`): только https,
 * не больше 2 МБ, только то, что раскодировалось как jpeg, png или webp.
 *
 * Стенд - временный каталог, сеть не нужна.
 *
 *   php tests/avatar.php
 */

require __DIR__ . '/../core/components/pbauth/src/Support/Avatar.php';

use Boshnik\PbAuth\Support\Avatar;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 64 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

function put(string $path, string $contents = 'x'): void
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0755, true);
    }
    file_put_contents($path, $contents);
}

function removeTree(string $dir): void
{
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir) || is_file($dir)) {
        unlink($dir);

        return;
    }
    foreach (scandir($dir) as $item) {
        if ($item !== '.' && $item !== '..') {
            removeTree($dir . '/' . $item);
        }
    }
    rmdir($dir);
}

$tmp = sys_get_temp_dir() . '/pbauth-avatar-' . bin2hex(random_bytes(4));
$base = $tmp . '/www/';
$outside = $tmp . '/outside';
$template = 'assets/images/avatars/:user_id';

put($base . 'assets/images/avatars/5/a.jpg');
put($base . 'assets/images/avatars/5/sub/c.png');
put($base . 'assets/images/avatars/5/script.php');
put($base . 'assets/images/avatars/55/b.jpg');
put($base . 'assets/images/users/5.jpg');
put($base . 'assets/images/noimage.png');
put($outside . '/secret.jpg');
$symlinks = function_exists('symlink');
if ($symlinks) {
    symlink($base . 'assets/images/users/5.jpg', $base . 'assets/images/avatars/5/link.jpg');
    symlink($base . 'assets/images/users', $base . 'assets/images/avatars/5/users');
    symlink($outside, $base . 'assets/images/avatars/7');
}

$can = fn(string $photo, int $id = 5, string $tpl = null) => Avatar::removablePath($photo, $tpl ?? $template, $id, $base);

echo '--- Можно удалить ---', PHP_EOL;

check('свой файл', $can('assets/images/avatars/5/a.jpg') === realpath($base . 'assets/images/avatars/5/a.jpg'));
check('свой файл с ведущим слэшем', $can('/assets/images/avatars/5/a.jpg') !== null);
check('свой файл в подкаталоге', $can('assets/images/avatars/5/sub/c.png') !== null);
check('корень без слэша на конце - то же', Avatar::removablePath('assets/images/avatars/5/a.jpg', $template, 5, rtrim($base, '/')) !== null);
check('шаблон со слэшами по краям', $can('assets/images/avatars/5/a.jpg', 5, '/assets/images/avatars/:user_id/') !== null);

echo PHP_EOL, '--- Нельзя: чужое и общее ---', PHP_EOL;

check('файл другого пользователя', $can('assets/images/avatars/55/b.jpg') === null);
check('каталог 55 не считается каталогом 5', $can('assets/images/avatars/55/b.jpg', 5) === null && $can('assets/images/avatars/5/a.jpg', 55) === null);
check('перенесённое фото /assets/images/users/', $can('/assets/images/users/5.jpg') === null);
check('общая заглушка', $can('assets/images/noimage.png') === null);
check('внешний адрес', $can('https://example.com/assets/images/avatars/5/a.jpg') === null);
check('адрес без схемы', $can('//example.com/assets/images/avatars/5/a.jpg') === null);
check('data:-адрес', $can('data:image/png;base64,AAAA') === null);
check('шаблон без :user_id - общий каталог', $can('assets/images/avatars/5/a.jpg', 5, 'assets/images/avatars/5') === null);
check('id 0', $can('assets/images/avatars/5/a.jpg', 0) === null);
check('несуществующий файл', $can('assets/images/avatars/5/none.jpg') === null);
check('сам каталог пользователя', $can('assets/images/avatars/5') === null);
check('не картинка в своём каталоге', $can('assets/images/avatars/5/script.php') === null);
check('пустой путь', $can('') === null && $can('   ') === null);
check('пустой корень сайта', Avatar::removablePath('assets/images/avatars/5/a.jpg', $template, 5, '') === null);

echo PHP_EOL, '--- Нельзя: выход из каталога ---', PHP_EOL;

check('../ в соседний каталог', $can('assets/images/avatars/5/../55/b.jpg') === null);
check('../ к перенесённому фото', $can('assets/images/avatars/5/../../users/5.jpg') === null);
check('../ за корень сайта', $can('assets/images/avatars/5/../../../../../outside/secret.jpg') === null);
check('обратный слэш', $can('assets\\images\\avatars\\5\\a.jpg') === null && $can('assets/images/avatars/5\\..\\55/b.jpg') === null);
check('NUL-байт', $can("assets/images/avatars/5/a.jpg\0.png") === null);
check('управляющий символ внутри пути', $can("assets/images/avatars/5/\na.jpg") === null && $can("assets/images/avatars/5/\ta.jpg") === null);
check('абсолютный путь файловой системы', $can($outside . '/secret.jpg') === null);
check('.. в шаблоне каталога', $can('assets/images/users/5.jpg', 5, 'assets/images/avatars/:user_id/../../users') === null);
if ($symlinks) {
    check('ссылка-файл наружу из своего каталога', $can('assets/images/avatars/5/link.jpg') === null);
    check('ссылка-каталог наружу из своего каталога', $can('assets/images/avatars/5/users/5.jpg') === null);
    check('каталог пользователя - ссылка за корень сайта', $can('assets/images/avatars/7/secret.jpg', 7) === null);
} else {
    echo 'symlink() недоступна - проверки ссылок пропущены', PHP_EOL;
}

echo PHP_EOL, '--- Удаление ---', PHP_EOL;

check('remove() удаляет свой файл', Avatar::remove('assets/images/avatars/5/a.jpg', $template, 5, $base) && !file_exists($base . 'assets/images/avatars/5/a.jpg'));
check('remove() не трогает перенесённое', !Avatar::remove('/assets/images/users/5.jpg', $template, 5, $base) && is_file($base . 'assets/images/users/5.jpg'));
check('remove() не трогает чужое', !Avatar::remove('assets/images/avatars/55/b.jpg', $template, 5, $base) && is_file($base . 'assets/images/avatars/55/b.jpg'));
check('файл за корнем цел', is_file($outside . '/secret.jpg'));

echo PHP_EOL, '--- Каталог аватаров ---', PHP_EOL;

check('id подставляется', Avatar::userDir($template, 12) === 'assets/images/avatars/12');
check('без :user_id - пусто', Avatar::userDir('assets/images/avatars', 12) === '');
check('с .. - пусто', Avatar::userDir('../:user_id', 12) === '');

echo PHP_EOL, '--- Адрес картинки провайдера ---', PHP_EOL;

check('https - да', Avatar::isHttps('https://lh3.googleusercontent.com/a/xyz=s96-c'));
check('http - нет', !Avatar::isHttps('http://example.com/a.jpg'));
check('без схемы - нет', !Avatar::isHttps('//example.com/a.jpg'));
check('file:// - нет', !Avatar::isHttps('file:///etc/passwd'));
check('с логином в адресе - нет', !Avatar::isHttps('https://user:pass@example.com/a.jpg'));
check('с пробелом или переводом строки - нет', !Avatar::isHttps("https://example.com/a b.jpg") && !Avatar::isHttps("https://example.com/\na.jpg"));
check('пусто - нет', !Avatar::isHttps(''));
check('download() не идёт в сеть по http', Avatar::download('http://127.0.0.1:1/a.jpg', $template, 5, $base) === '');
check('download() без :user_id в шаблоне - пусто', Avatar::download('https://127.0.0.1:1/a.jpg', 'assets/images/avatars', 5, $base) === '');

echo PHP_EOL, '--- Что считается картинкой ---', PHP_EOL;

check('пустое - нет', Avatar::imageExtension('') === null);
check('текст - нет', Avatar::imageExtension('<html>not an image</html>') === null);
check('больше 2 МБ - нет', Avatar::imageExtension(str_repeat('a', Avatar::MAX_BYTES + 1)) === null);
check('GIF - нет (только jpeg, png, webp)', Avatar::imageExtension(base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==')) === null);

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
check('PNG - png', Avatar::imageExtension($png) === 'png');
check('PNG с обрезанным телом - нет', !function_exists('imagecreatefromstring') || Avatar::imageExtension(substr($png, 0, 40)) === null);

if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
    $image = imagecreatetruecolor(4, 4);
    ob_start();
    imagejpeg($image);
    $jpeg = (string) ob_get_clean();
    imagedestroy($image);
    check('JPEG - jpg', Avatar::imageExtension($jpeg) === 'jpg');
    check('заголовок JPEG, а дальше мусор - нет', Avatar::imageExtension(substr($jpeg, 0, 200) . str_repeat("\0", 50)) === null);
} else {
    echo 'GD недоступна - проверки JPEG пропущены', PHP_EOL;
}

// Заголовок PNG на 100000×100000: раскодировать такое - гигабайты памяти.
$bomb = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 100000, 100000) . "\x08\x06\x00\x00\x00";
$bomb .= pack('N', crc32(substr($bomb, 12, 17)));
check('огромные размеры - нет', Avatar::imageExtension($bomb) === null);

echo PHP_EOL, '--- Контроллеры ---', PHP_EOL;

$src = __DIR__ . '/../core/components/pbauth/src/Http/Controllers/Auth/';
$social = (string) file_get_contents($src . 'SocialController.php');
$profile = (string) file_get_contents($src . 'ProfileController.php');

check('соцсеть не пишет адрес провайдера в photo', !str_contains($social, "'photo' => \$socialUser->avatar"));
check('соцсеть скачивает картинку к себе', str_contains($social, 'Avatar::download($url'));
check('профиль удаляет прежний файл через Avatar::remove()', str_contains($profile, 'Avatar::remove($oldPhoto'));
check('профиль удаляет только после сохранения', (bool) preg_match('~\$saved = \$profile->save\(\);.*?if \(\$saved &&~s', $profile));

removeTree($tmp);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;

exit($fail === 0 ? 0 : 1);
