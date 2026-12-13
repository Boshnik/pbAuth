<?php
/**
 * Письма о событиях безопасности: какие события включены настройкой
 * `notifications` и что попадает в данные письма.
 *
 * Настройка - словарь «событие → true/false», по умолчанию всё включено,
 * `false` целиком выключает все письма. Неизвестное событие не включается
 * ничем: опечатка в вызове не должна слать письмо без темы. В данных письма
 * - событие, время, IP и ссылка на восстановление пароля; переданные лишние
 * ключи (пароль, код, токен) в шаблон не уезжают.
 *
 *   php tests/security-notice.php
 */

define('MODX_SITE_URL', 'https://example.com/');

function lang(string $key, array $replace = []): string
{
    foreach ($replace as $name => $value) {
        $key .= "|{$name}={$value}";
    }

    return $key;
}

require __DIR__ . '/../core/components/pbauth/src/Support/SecurityNotice.php';
require __DIR__ . '/../core/components/pbauth/src/Events/Dispatcher.php';

use Boshnik\PbAuth\Support\SecurityNotice;

$fail = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;

    $pad = str_repeat(' ', max(1, 62 - mb_strlen($name)));

    echo $name, $pad, $ok ? 'ok' : 'ПРОВАЛ' . ($detail !== '' ? " — {$detail}" : ''), PHP_EOL;

    if (!$ok) {
        $fail++;
    }
}

echo '--- Настройка notifications ---', PHP_EOL;

$defaults = (require __DIR__ . '/../core/components/pbauth/config/defaults.php')['notifications'];

check('в поставке перечислены все события', array_keys($defaults) === SecurityNotice::EVENTS, implode(',', array_keys($defaults)));
check('в поставке всё включено', array_filter($defaults) === $defaults);

foreach (SecurityNotice::EVENTS as $event) {
    check("{$event}: включено по умолчанию", SecurityNotice::isEnabled($event, $defaults));
}

check('пустой словарь - всё включено', SecurityNotice::isEnabled('password_changed', []));
check('настройки нет вовсе - включено', SecurityNotice::isEnabled('password_changed', null));
check('сайт выключил одно событие', !SecurityNotice::isEnabled('social_linked', ['social_linked' => false] + $defaults));
check('соседнее при этом включено', SecurityNotice::isEnabled('social_unlinked', ['social_linked' => false] + $defaults));
check('выключено словарём без остальных ключей', !SecurityNotice::isEnabled('backup_codes', ['backup_codes' => false]));
check('false целиком выключает все', !SecurityNotice::isEnabled('password_reset', false));
check('0 в словаре - выключено', !SecurityNotice::isEnabled('email_changed', ['email_changed' => 0]));
check('неизвестное событие не включается', !SecurityNotice::isEnabled('password_changd', $defaults));
check('неизвестное не включается и словарём', !SecurityNotice::isEnabled('login', ['login' => true]));

echo PHP_EOL, '--- Данные письма ---', PHP_EOL;

$user = new class {
    public function get(string $key)
    {
        return ['id' => 5, 'username' => 'ann'][$key] ?? null;
    }
};

$data = SecurityNotice::data($user, 'social_linked', [
    'provider' => 'Google',
    'password' => 'secret-pass',
    'code' => '123456',
    'token' => 'abcdef',
], 1767225600, '203.0.113.7');

check('тема по событию', $data['subject'] === 'auth.security_subject_social_linked');
check('текст по событию с провайдером', str_starts_with($data['text'], 'auth.security_text_social_linked') && str_contains($data['text'], 'provider=Google'));
check('время форматировано', $data['time'] === SecurityNotice::formatTime(1767225600) && preg_match('~^\d\d\.\d\d\.\d{4} \d\d:\d\d~', $data['time']) === 1, $data['time']);
check('IP передан', $data['ip'] === '203.0.113.7');
check('ссылка на восстановление пароля', $data['forgotUrl'] === 'https://example.com/forgot-password');
check('имя пользователя', $data['username'] === 'ann');

$flat = json_encode($data);
foreach (['secret-pass', '123456', 'abcdef'] as $secret) {
    check("в данные не попало «{$secret}»", !str_contains($flat, $secret));
}

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
