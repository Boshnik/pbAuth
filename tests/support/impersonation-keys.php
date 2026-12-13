<?php
/**
 * Общее для tests/impersonation-lang.php и tests/impersonation-lang-site.php:
 * ключи режима «менеджер под пользователем» - каждый `auth.impersonate_*`,
 * упомянутый в коде и шаблонах компонента.
 */

function impersonation_keys(string $root): array
{
    $files = array_merge(
        glob($root . 'src/{Support,Http/Controllers/Auth,Events}/*.php', GLOB_BRACE) ?: [],
        glob($root . 'elements/auth/chunks/*.tpl') ?: [],
        glob($root . 'elements/auth/templates/*.tpl') ?: []
    );

    $keys = [];
    foreach ($files as $file) {
        preg_match_all('~(?<![a-z])auth\.(impersonate_[a-z_]+)\b~', (string)file_get_contents($file), $m);
        array_push($keys, ...$m[1]);
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

function impersonation_placeholders(string $text): array
{
    preg_match_all('~:([a-z_]+)~', $text, $m);
    $names = array_unique($m[1]);
    sort($names);

    return $names;
}
