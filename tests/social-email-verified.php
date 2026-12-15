<?php
/**
 * Когда почта от провайдера считается подтверждённой.
 *
 * От этого зависит связывание с существующим профилем по совпадению адреса:
 * неподтверждённая почта у провайдера - это просто строка, которую набрал
 * кто угодно.
 *
 * Facebook не сообщает, проверял ли он адрес, и раньше почта считалась
 * подтверждённой по факту наличия. Теперь - только если сайт сам включил
 * `social.providers.facebook.trust_email`. Google сообщает `email_verified`, но
 * строкой `"false"` его `!empty()` читал как истину.
 *
 *   php tests/social-email-verified.php
 */

$src = __DIR__ . '/../core/components/pbauth/src/Social/';
require $src . 'SocialDriver.php';
require $src . 'SocialUser.php';
require $src . 'AbstractDriver.php';
require $src . 'Drivers/FacebookDriver.php';
require $src . 'Drivers/GoogleDriver.php';
require $src . 'Drivers/YandexDriver.php';

use Boshnik\PbAuth\Social\Drivers\FacebookDriver;
use Boshnik\PbAuth\Social\Drivers\GoogleDriver;
use Boshnik\PbAuth\Social\Drivers\YandexDriver;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 56 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Google: email_verified ---', PHP_EOL;

$google = [
    'true (bool)' => [true, true],
    '"true"' => ['true', true],
    '"1"' => ['1', true],
    '1 (int)' => [1, true],
    'false (bool)' => [false, false],
    '"false"' => ['false', false],
    '"0"' => ['0', false],
    '0 (int)' => [0, false],
    'пустая строка' => ['', false],
    'нет поля (null)' => [null, false],
    'мусор "maybe"' => ['maybe', false],
    'массив' => [['true'], false],
];

foreach ($google as $name => [$value, $expected]) {
    check($name, GoogleDriver::emailVerified($value) === $expected);
}

echo PHP_EOL, '--- Facebook: только по trust_email ---', PHP_EOL;

$withEmail = ['id' => '1', 'email' => 'a@example.com'];
$noEmail = ['id' => '1'];

check('почта есть, настройки нет', FacebookDriver::emailVerified($withEmail, []) === false);
check('почта есть, trust_email = false', FacebookDriver::emailVerified($withEmail, ['trust_email' => false]) === false);
check('почта есть, trust_email = "false"', FacebookDriver::emailVerified($withEmail, ['trust_email' => 'false']) === false);
check('почта есть, trust_email = true', FacebookDriver::emailVerified($withEmail, ['trust_email' => true]) === true);
check('почта есть, trust_email = "1"', FacebookDriver::emailVerified($withEmail, ['trust_email' => '1']) === true);
check('почты нет, trust_email = true', FacebookDriver::emailVerified($noEmail, ['trust_email' => true]) === false);

echo PHP_EOL, '--- Поставочная настройка ---', PHP_EOL;

$defaults = (string) file_get_contents(__DIR__ . '/../core/components/pbauth/config/defaults.php');
check(
    'defaults.php: facebook.trust_email = false',
    (bool) preg_match("/'facebook'\s*=>\s*\[[^\]]*'trust_email'\s*=>\s*false/", $defaults),
    'нет trust_email => false у facebook'
);

echo PHP_EOL, '--- Яндекс: только ящики на доменах Яндекса ---', PHP_EOL;

check('ящик на yandex.ru', YandexDriver::emailVerified('ivan@yandex.ru'));
check('ящик на ya.ru, регистр не важен', YandexDriver::emailVerified('Ivan@YA.RU'));
check('внешний адрес по умолчанию - не подтверждён', !YandexDriver::emailVerified('ivan@gmail.com'));
check('похожий чужой домен - не подтверждён', !YandexDriver::emailVerified('ivan@yandex.ru.evil.com'));
check('пусто - не подтверждён', !YandexDriver::emailVerified(''));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
