<?php
/**
 * Общее для tests/email-login-lang.php и tests/email-login-site.php: ключи
 * пакета «Вход из письма».
 *
 * Список собирается из шаблонов и кода компонента (`auth.email_login_*`,
 * `auth.form_email_login_*`, `auth.field_email_code`) плюс способы журнала
 * `security_method_email_*` из констант LoginLog — новый ключ без перевода
 * не проскочит.
 */

require_once __DIR__ . '/../../core/components/pbauth/src/Support/LoginLog.php';

use Boshnik\PbAuth\Support\LoginLog;

function email_login_keys(string $root): array
{
    // Кнопка письма есть только в сайтовом шаблоне, но поставляется и здесь.
    $keys = ['email_login_button'];

    $files = array_merge(
        glob($root . 'elements/auth/chunks/*.tpl') ?: [],
        glob($root . 'src/{Support,Http/Controllers/Auth}/*.php', GLOB_BRACE) ?: []
    );
    foreach ($files as $file) {
        preg_match_all('~auth\.((?:form_)?email_login_[a-z_]+|field_email_code)\b~', (string)file_get_contents($file), $m);
        $keys = array_merge($keys, $m[1]);
    }

    $class = new ReflectionClass(LoginLog::class);
    foreach ($class->getConstants() as $name => $value) {
        if (str_starts_with($name, 'METHOD_EMAIL_') && is_string($value)) {
            $keys[] = "security_method_{$value}";
        }
    }

    $keys = array_values(array_unique($keys));
    sort($keys);

    return $keys;
}

function email_login_placeholders(string $text): array
{
    preg_match_all('~:([a-z_]+)~', $text, $m);
    $names = array_values(array_unique($m[1]));
    sort($names);

    return $names;
}
