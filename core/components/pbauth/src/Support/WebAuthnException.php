<?php

namespace Boshnik\PbAuth\Support;

/**
 * Отказ проверки WebAuthn (Support\WebAuthn, Support\Cbor, Support\CoseKey).
 *
 * `reason` — короткий код для лога и тестов; человеку он не показывается:
 * вход по ключу отвечает на любой отказ одним общим текстом, иначе по ответу
 * было бы видно, нашёлся ли ключ.
 */
class WebAuthnException extends \RuntimeException
{
    public const MALFORMED = 'malformed';
    public const TYPE = 'type';
    public const CHALLENGE = 'challenge';
    public const ORIGIN = 'origin';
    public const CROSS_ORIGIN = 'cross_origin';
    public const RP_ID = 'rp_id';
    public const USER_PRESENT = 'user_present';
    public const USER_VERIFIED = 'user_verified';
    public const NO_CREDENTIAL = 'no_credential';
    public const CREDENTIAL_ID = 'credential_id';
    public const ALGORITHM = 'algorithm';
    public const KEY = 'key';
    public const SIGNATURE = 'signature';
    public const COUNTER = 'counter';

    private string $reason;

    public function __construct(string $reason, string $message = '')
    {
        $this->reason = $reason;

        parent::__construct($message !== '' ? $message : $reason);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
