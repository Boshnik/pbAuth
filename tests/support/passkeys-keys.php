<?php
/**
 * Общее для tests/passkeys-lang.php и tests/passkeys-site.php: ключи пакета
 * «Ключи доступа».
 *
 * Список собирается из шаблонов и кода компонента (`auth.passkey_*`,
 * `auth.passkeys_*`), плюс подписи журнала (`security_event_*` событий и
 * `security_method_*` способов из констант LoginLog) и письма
 * (`security_subject_*`, `security_text_*` событий из SecurityNotice) —
 * новый ключ без перевода не проскочит.
 */

require_once __DIR__ . '/../../core/components/pbauth/src/Support/LoginLog.php';
require_once __DIR__ . '/../../core/components/pbauth/src/Support/SecurityNotice.php';

use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\SecurityNotice;

function passkeys_keys(string $root): array
{
    $keys = [];

    $files = array_merge(
        glob($root . 'elements/auth/chunks/{,modals/}*.tpl', GLOB_BRACE) ?: [],
        glob($root . 'src/{Support,Http/Controllers/Auth}/*.php', GLOB_BRACE) ?: []
    );
    foreach ($files as $file) {
        preg_match_all('~(?<![\w.])auth\.(passkeys?_[a-z_]+)\b~', (string)file_get_contents($file), $m);
        $keys = array_merge($keys, $m[1]);
    }

    foreach ((new ReflectionClass(LoginLog::class))->getConstants() as $name => $value) {
        if (str_starts_with($name, 'METHOD_PASSKEY') && is_string($value)) {
            $keys[] = "security_method_{$value}";
        }
        if (str_starts_with($name, 'PASSKEY_') && is_string($value)) {
            $keys[] = "security_event_{$value}";
        }
    }

    foreach ((new ReflectionClass(SecurityNotice::class))->getConstants() as $name => $value) {
        if (str_starts_with($name, 'PASSKEY_') && is_string($value)) {
            $keys[] = "security_subject_{$value}";
            $keys[] = "security_text_{$value}";
        }
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

function passkeys_placeholders(string $text): array
{
    preg_match_all('~:([a-z_]+)~', $text, $m);
    $names = array_values(array_unique($m[1]));
    sort($names);

    return $names;
}
