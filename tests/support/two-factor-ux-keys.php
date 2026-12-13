<?php
/**
 * Общее для tests/two-factor-ux-lang.php и tests/two-factor-ux-site.php:
 * ключи пакета «Удобство 2FA», которых нет в списке «Защиты аккаунта»
 * (tests/support/security-keys.php собирает `security_*` сам).
 */

function two_factor_ux_keys(): array
{
    return [
        'two_factor_step_qr',
        'two_factor_qr_alt',
        'two_factor_required',
        'two_factor_required_cannot_disable',
        'two_factor_trust_device',
        'two_factor_trust_hint',
    ];
}
