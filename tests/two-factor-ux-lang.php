<?php
/**
 * Тексты пакета «Удобство 2FA» во всех четырёх локалях компонента: QR-код,
 * обязательный второй фактор, доверие устройству. Ключи `security_*` пакета
 * (доверенные устройства на странице «Безопасность», письма, журнал)
 * проверяет tests/security-lang.php — список там собирается из констант и
 * шаблонов сам. У каждого ключа те же подстановки, что в en, и без разметки.
 *
 *   php tests/two-factor-ux-lang.php
 */

require __DIR__ . '/support/two-factor-ux-keys.php';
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
$keys = two_factor_ux_keys();

$strings = [];
foreach (['en', 'ru', 'uk', 'de'] as $locale) {
    $strings[$locale] = include $root . "lang/{$locale}/auth.php";
}

foreach ($strings as $locale => $set) {
    $missing = array_values(array_filter($keys, static fn($key) => !isset($set[$key]) || trim((string)$set[$key]) === ''));
    check("{$locale}: все ключи есть", $missing === [], implode(', ', $missing));

    $mismatch = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && placeholders($set[$key]) !== placeholders($strings['en'][$key] ?? '')));
    check("{$locale}: подстановки как в en", $mismatch === [], implode(', ', $mismatch));

    $tags = array_values(array_filter($keys, static fn($key) => isset($set[$key]) && $set[$key] !== strip_tags($set[$key])));
    check("{$locale}: без разметки", $tags === [], implode(', ', $tags));
}

check('у флажка доверия есть :days', placeholders($strings['en']['two_factor_trust_device'] ?? '') === ['days']);

// Каждый auth.two_factor_* из шаблонов и кода есть в en: новый ключ без
// перевода не проскочит.
$used = [];
foreach (array_merge(glob($root . 'elements/auth/chunks/*.tpl') ?: [], glob($root . 'src/{Support,Http/Controllers/Auth}/*.php', GLOB_BRACE) ?: []) as $file) {
    preg_match_all("~auth\.(two_factor_[a-z_]+)~", (string)file_get_contents($file), $m);
    $used = array_merge($used, $m[1]);
}
$unknown = array_values(array_unique(array_filter($used, static fn($key) => !isset($strings['en'][$key]))));
check('ключи two_factor_* из шаблонов и кода есть в en', $unknown === [], implode(', ', $unknown));

echo PHP_EOL, $fail === 0 ? 'Все проверки прошли' : "Провалов: {$fail}", PHP_EOL;
exit($fail === 0 ? 0 : 1);
