<?php

namespace Boshnik\PbAuth\Social\Drivers;

use Boshnik\PbAuth\Social\AbstractDriver;
use Boshnik\PbAuth\Social\SocialUser;

/**
 * Вход через VK ID (OAuth 2.1 + обязательный PKCE S256).
 *
 * В отличие от классического OAuth2, VK ID не требует client_secret при обмене
 * кода (достаточно client_id + code_verifier + device_id из callback) и отдаёт
 * профиль POST-запросом на /oauth2/user_info.
 *
 * Почта от VK ID не помечается флагом подтверждения адреса (поле `verified`
 * в ответе означает галочку верификации профиля, а не email), поэтому
 * `emailVerified` по умолчанию false, пока сайт явно не включит `trust_email`.
 */
class VkIdDriver extends AbstractDriver
{
    public static function key(): string
    {
        return 'vkid';
    }

    public function supportsPkce(): bool
    {
        return true;
    }

    public function isConfigured(): bool
    {
        return !empty($this->config['client_id']);
    }

    protected function authUrl(): string
    {
        return 'https://id.vk.com/authorize';
    }

    protected function tokenUrl(): string
    {
        return 'https://id.vk.com/oauth2/auth';
    }

    protected function userUrl(): string
    {
        return 'https://id.vk.com/oauth2/user_info';
    }

    protected function scope(): string
    {
        return 'email';
    }

    public function user(array $request, string $redirectUri): ?SocialUser
    {
        $code = (string)($request['code'] ?? '');
        $deviceId = (string)($request['device_id'] ?? '');
        $state = (string)($request['state'] ?? '');
        if ($code === '' || $deviceId === '' || $this->pkceVerifier === '') {
            return null;
        }

        $token = $this->post($this->tokenUrl(), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $this->pkceVerifier,
            'client_id' => $this->config['client_id'] ?? '',
            'device_id' => $deviceId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ]);

        if (empty($token['access_token'])) {
            return null;
        }

        $profile = $this->fetchUser($token);
        if ($profile === null) {
            return null;
        }

        return $this->mapUser($profile, $token);
    }

    protected function fetchUser(array $token): ?array
    {
        $response = $this->post($this->userUrl(), [
            'client_id' => $this->config['client_id'] ?? '',
            'access_token' => (string)$token['access_token'],
        ]);

        return $response !== [] ? $response : null;
    }

    protected function mapUser(array $response, array $token): SocialUser
    {
        $user = is_array($response['user'] ?? null) ? $response['user'] : $response;
        $id = (string)($user['user_id'] ?? $token['user_id'] ?? '');
        $email = (string)($user['email'] ?? $token['email'] ?? '');
        $name = trim(implode(' ', array_filter([
            (string)($user['first_name'] ?? ''),
            (string)($user['last_name'] ?? ''),
        ])));

        return new SocialUser(
            id: $id,
            email: $email,
            emailVerified: $email !== '' && !empty($this->config['trust_email']),
            nickname: $name,
            avatar: (string)($user['avatar'] ?? ''),
            raw: $user
        );
    }
}
