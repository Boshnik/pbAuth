<?php

namespace Boshnik\PbAuth\Support;

/**
 * Чем пользователь подтверждает действие со вторым фактором в профиле
 * (выключение, перевыпуск резервных кодов): текущим паролем либо действующим
 * кодом из приложения или резервным кодом.
 *
 * Код нужен тем, кто завёлся через соцсеть: пароль у них случайный, его не
 * знает никто, и с одним паролем такой человек не мог бы ни выключить второй
 * фактор, ни перевыпустить коды.
 */
class TwoFactorConfirm
{
    public const PASSWORD = 'password';
    public const CODE = 'code';
    public const NONE = '';

    /**
     * Что сверять: PASSWORD, CODE или NONE, если не прислано ничего годного.
     *
     * Пользователю без пароля поле пароля не показывается, и присланное в нём
     * не читается: свой случайный пароль он знать не может. Остальным пароль
     * сверяется первым, если прислан, иначе код. Оба сразу не нужны: любой из
     * двух доказывает, что за клавиатурой владелец.
     */
    public static function method(?string $password, ?string $code, bool $passwordless): string
    {
        $hasCode = trim((string)$code) !== '';

        if (!$passwordless && (string)$password !== '') {
            return static::PASSWORD;
        }

        return $hasCode ? static::CODE : static::NONE;
    }
}
