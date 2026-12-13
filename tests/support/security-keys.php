<?php
/**
 * Общее для tests/security-lang.php и tests/security-lang-site.php: список
 * ключей пакета «Защита аккаунта» и разбор подстановок `:имя`.
 */

require_once __DIR__ . '/../../core/components/pbauth/src/Support/SecurityNotice.php';
require_once __DIR__ . '/../../core/components/pbauth/src/Support/LoginLog.php';

use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\SecurityNotice;

/**
 * Ключи, без которых пакет печатает голый ключ.
 */
function security_keys(string $root): array
{
    $keys = ['sessions_revoked', 'security_when', 'security_ip', 'security_not_you', 'security_device_unknown', 'security_method_manager'];

    foreach (SecurityNotice::EVENTS as $event) {
        $keys[] = "security_subject_{$event}";
        $keys[] = "security_text_{$event}";
    }

    $class = new ReflectionClass(LoginLog::class);
    foreach ($class->getConstants() as $name => $value) {
        if (str_starts_with($name, 'METHOD_') && is_string($value) && $value !== LoginLog::METHOD_SOCIAL) {
            $keys[] = "security_method_{$value}";
        }
    }
    foreach ([LoginLog::LOGIN, LoginLog::LOGIN_FAILED, LoginLog::TWO_FACTOR_FAILED, LoginLog::IMPERSONATE, LoginLog::PASSWORD_CHANGED, LoginLog::LOGOUT_EVERYWHERE, LoginLog::TRUSTED_DEVICE_ADDED, LoginLog::TRUSTED_DEVICES_FORGOTTEN] as $event) {
        $keys[] = "security_event_{$event}";
    }
    $keys[] = 'security_method_social';

    $files = array_merge(
        glob($root . 'src/{Support,Http/Controllers/Auth}/*.php', GLOB_BRACE) ?: [],
        glob($root . 'elements/auth/chunks/*.tpl') ?: [],
        glob($root . 'elements/auth/templates/*.tpl') ?: []
    );
    foreach ($files as $file) {
        preg_match_all('~auth\.(security_[a-z_]+|sessions_revoked)\b~', (string)file_get_contents($file), $m);
        foreach ($m[1] as $key) {
            // Ключ, собранный на лету (`security_event_{$event}`), здесь
            // виден обрубком - его покрывают константы выше.
            if (!str_ends_with($key, '_')) {
                $keys[] = $key;
            }
        }
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

function placeholders(string $text): array
{
    preg_match_all('~:([a-z_]+)~', $text, $m);
    $names = array_unique($m[1]);
    sort($names);

    return $names;
}

