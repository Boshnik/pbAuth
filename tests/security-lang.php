<?php
/**
 * Тексты пакета «Защита аккаунта» во всех четырёх локалях компонента.
 *
 * Темы и тексты писем выбираются по событию (`security_subject_<событие>`),
 * подписи журнала - по коду события и способа входа: голый ключ на странице
 * или в теме письма грепом по шаблонам не найти. Поэтому список ключей
 * собирается из самих констант SecurityNotice и LoginLog, плюс каждый
 * `auth.security_*`, упомянутый в коде и шаблонах буквально. У каждого ключа
 * в каждой локали - те же подстановки `:имя`, что в en.
 *
 *   php tests/security-lang.php
 */

require __DIR__ . '/support/security-keys.php';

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

$root = __DIR__ . '/../core/components/pbauth/';
$keys = security_keys($root);

check('ключей набралось', count($keys) > 40, (string)count($keys));

$strings = [];
foreach (['en', 'ru', 'uk', 'de'] as $locale) {
    $strings[$locale] = include $root . "lang/{$locale}/auth.php";
}

foreach ($strings as $locale => $set) {
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = [];
    foreach ($keys as $key) {
        if (isset($set[$key], $strings['en'][$key]) && placeholders($set[$key]) !== placeholders($strings['en'][$key])) {
            $mismatch[] = $key;
        }
    }
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key]));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

check('у события письма о соцсети есть :provider', placeholders($strings['en']['security_text_social_linked']) === ['provider']);
check('у письма о смене почты есть :email', placeholders($strings['en']['security_text_email_changed']) === ['email']);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
