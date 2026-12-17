<?php

namespace Boshnik\PbAuth\Social\Drivers;

use Boshnik\PbAuth\Social\AbstractDriver;
use Boshnik\PbAuth\Social\SocialUser;

class YandexDriver extends AbstractDriver
{
    public static function key(): string
    {
        return 'yandex';
    }

    public function supportsPkce(): bool
    {
        return true;
    }

    protected function authUrl(): string
    {
        return 'https://oauth.yandex.ru/authorize';
    }

    protected function tokenUrl(): string
    {
        return 'https://oauth.yandex.ru/token';
    }

    protected function userUrl(): string
    {
        return 'https://login.yandex.ru/info?format=json';
    }

    protected function scope(): string
    {
        return 'login:email login:info login:avatar';
    }

    protected function fetchUser(array $token): ?array
    {
        // Яндекс ждёт свою схему авторизации, не Bearer.
        return $this->get($this->userUrl(), [
            'Authorization: OAuth ' . $token['access_token'],
        ]);
    }

    /** Почтовые домены самого Яндекса: ящик на них принадлежит владельцу аккаунта. */
    public const OWN_DOMAINS = ['yandex.ru', 'yandex.com', 'yandex.by', 'yandex.kz', 'yandex.ua', 'yandex.com.tr', 'ya.ru', 'narod.ru'];

    /**
     * Признака «адрес подтверждён» Яндекс не отдаёт, а адресом по умолчанию
     * (`default_email`) можно сделать и внешний ящик. Документация API не
     * говорит, проверен ли он, поэтому ручаемся только за ящики на доменах
     * самого Яндекса. Внешний адрес идёт как неподтверждённый: в чужой
     * профиль по нему не входим, человек подтверждает почту письмом.
     */
    public static function emailVerified(string $email): bool
    {
        $at = strrpos($email, '@');
        if ($at === false) {
            return false;
        }

        return in_array(strtolower(substr($email, $at + 1)), static::OWN_DOMAINS, true);
    }

    protected function mapUser(array $response, array $token): SocialUser
    {
        $avatarId = (string)($response['default_avatar_id'] ?? '');

        return new SocialUser(
            id: (string)($response['id'] ?? ''),
            email: (string)($response['default_email'] ?? ''),
            emailVerified: static::emailVerified((string)($response['default_email'] ?? '')),
            nickname: (string)($response['real_name'] ?: $response['display_name'] ?? ''),
            avatar: $avatarId ? "https://avatars.yandex.net/get-yapic/{$avatarId}/islands-200" : '',
            raw: $response
        );
    }
}
