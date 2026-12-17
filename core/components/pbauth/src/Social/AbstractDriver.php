<?php

namespace Boshnik\PbAuth\Social;

/**
 * Общая часть входа через OAuth2: увести к провайдеру, вернуться с кодом,
 * обменять код на токен, спросить о пользователе.
 *
 * Драйверу остаётся описать четыре адреса и разобрать ответ. Библиотека для
 * этого не нужна: весь протокол — два HTTP-запроса, а composer на SFTP-сервере
 * всё равно не запустить.
 */
abstract class AbstractDriver implements SocialDriver
{
    /** Одноразовый `code_verifier` для PKCE (S256), если драйвер его поддерживает. */
    protected string $pkceVerifier = '';

    public function __construct(
        protected array $config = []
    ) {
    }

    /** Поддерживает ли провайдер PKCE (RFC 7636, метод S256). */
    public function supportsPkce(): bool
    {
        return false;
    }

    /** Возвращает ли провайдер ответ кросс-доменным POST (`response_mode=form_post`). */
    public function usesFormPost(): bool
    {
        return false;
    }

    public function setPkceVerifier(string $verifier): void
    {
        $this->pkceVerifier = $verifier;
    }

    public static function generateCodeVerifier(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    abstract protected function authUrl(): string;

    abstract protected function tokenUrl(): string;

    abstract protected function userUrl(): string;

    abstract protected function mapUser(array $response, array $token): SocialUser;

    protected function scope(): string
    {
        return 'email';
    }

    /**
     * Дополнительные параметры адреса авторизации — там, где провайдер требует
     * своего (например, `access_type=offline` у Google).
     */
    protected function authParams(): array
    {
        return [];
    }

    public function isRedirectBased(): bool
    {
        return true;
    }

    public function isConfigured(): bool
    {
        return !empty($this->config['client_id']) && !empty($this->config['client_secret']);
    }

    public function redirectUrl(string $redirectUri, string $state): string
    {
        $params = array_merge([
            'client_id' => $this->config['client_id'] ?? '',
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $this->scope(),
            'state' => $state,
        ], $this->authParams());

        if ($this->pkceVerifier !== '' && $this->supportsPkce()) {
            $params['code_challenge'] = static::codeChallenge($this->pkceVerifier);
            $params['code_challenge_method'] = 'S256';
        }

        return $this->authUrl() . '?' . http_build_query($params);
    }

    public function user(array $request, string $redirectUri): ?SocialUser
    {
        $code = (string)($request['code'] ?? '');
        if ($code === '') {
            return null;
        }

        $token = $this->exchangeCode($code, $redirectUri);
        if (empty($token['access_token'])) {
            return null;
        }

        $profile = $this->fetchUser($token);
        if ($profile === null) {
            return null;
        }

        return $this->mapUser($profile, $token);
    }

    protected function exchangeCode(string $code, string $redirectUri): array
    {
        $payload = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'client_id' => $this->config['client_id'] ?? '',
            'client_secret' => $this->config['client_secret'] ?? '',
            'redirect_uri' => $redirectUri,
        ];

        if ($this->pkceVerifier !== '' && $this->supportsPkce()) {
            $payload['code_verifier'] = $this->pkceVerifier;
        }

        return $this->post($this->tokenUrl(), $payload);
    }

    protected function fetchUser(array $token): ?array
    {
        return $this->get($this->userUrl(), [
            'Authorization: Bearer ' . $token['access_token'],
        ]);
    }

    protected function post(string $url, array $data, array $headers = []): array
    {
        return $this->request($url, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        ]) ?? [];
    }

    protected function get(string $url, array $headers = []): ?array
    {
        return $this->request($url, [
            CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        ]);
    }

    protected function request(string $url, array $options): ?array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, $options + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 10,
            // Проверка сертификата остаётся включённой: через это соединение
            // приходят и токен, и личные данные.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status >= 400) {
            // Обрезаем query string: часть провайдеров (Mail.ru и др.) принимает
            // access_token в URL, и он не должен утекать в журнал ошибок.
            $safeUrl = (string)strtok($url, '?');
            $this->log("запрос к {$safeUrl} не удался: HTTP {$status} {$error} {$body}");

            return null;
        }

        $decoded = json_decode((string)$body, true);

        return is_array($decoded) ? $decoded : null;
    }

    protected function log(string $message): void
    {
        if (isset($GLOBALS['modx']) && $GLOBALS['modx'] instanceof \modX) {
            $GLOBALS['modx']->log(\modX::LOG_LEVEL_ERROR, '[pbAuth] ' . static::key() . ': ' . $message);
        }
    }
}
