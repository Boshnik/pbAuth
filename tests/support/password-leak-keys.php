<?php
/**
 * Общее для tests/password-leak-lang.php и tests/password-leak-site.php:
 * ключи пакета «Проверка пароля по базе утечек».
 *
 * Список собирается из шаблонов и кода компонента (`auth.password_leak_*`) —
 * новый ключ без перевода не проскочит.
 */

function password_leak_keys(string $root): array
{
    $keys = [];

    $files = array_merge(
        glob($root . 'elements/auth/chunks/*.tpl') ?: [],
        glob($root . 'src/{Support,Http/Controllers/Auth}/*.php', GLOB_BRACE) ?: []
    );
    foreach ($files as $file) {
        preg_match_all('~auth\.(password_leak_[a-z_]+)\b~', (string)file_get_contents($file), $m);
        $keys = array_merge($keys, $m[1]);
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}
