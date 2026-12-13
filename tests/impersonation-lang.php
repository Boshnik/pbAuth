<?php
/**
 * Тексты режима «менеджер под пользователем» во всех четырёх локалях
 * компонента: плашка на сайте, кнопка возврата, отказы. Список ключей - каждый
 * `auth.impersonate_*` из кода и шаблонов; у каждого в каждой локали те же
 * подстановки `:имя`, что в en, и никакой разметки - плашка печатает текст
 * экранированным.
 *
 *   php tests/impersonation-lang.php
 */

require __DIR__ . '/support/impersonation-keys.php';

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
$keys = impersonation_keys($root);

check('ключи плашки и возврата найдены', in_array('impersonate_banner', $keys, true) && in_array('impersonate_stop', $keys, true), implode(', ', $keys));

$strings = [];
foreach (['en', 'ru', 'uk', 'de'] as $locale) {
    $strings[$locale] = include $root . "lang/{$locale}/auth.php";
}

foreach ($strings as $locale => $set) {
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key], $strings['en'][$key])
        && impersonation_placeholders($set[$key]) !== impersonation_placeholders($strings['en'][$key])));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

check('в плашке есть :username и :id', impersonation_placeholders($strings['en']['impersonate_banner'] ?? '') === ['id', 'username']);

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
