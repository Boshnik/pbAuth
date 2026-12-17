<?php

namespace Boshnik\PbAuth\Support;

/**
 * Собственная проверка reCAPTCHA на регистрации (`pbauth_recaptcha_secret_key`).
 *
 * PageBlocks проверяет тот же токен на каждом POST своим middleware, если задан
 * `pageblocks_recaptcha_secret_key`. Токен одноразовый: вторая проверка того же
 * токена всегда отвечает `timeout-or-duplicate`, и регистрация с обоими
 * ключами была невозможна. Поэтому своя проверка — только когда PageBlocks не
 * проверяет.
 */
class Recaptcha
{
    public const VERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    public const MIN_SCORE = 0.5;

    /**
     * Нужна ли своя проверка: свой ключ задан, а ключа PageBlocks нет —
     * с ним токен уже проверен до контроллера.
     */
    public static function ownCheckNeeded(?string $ownSecret, ?string $pageblocksSecret): bool
    {
        return trim((string)$ownSecret) !== '' && trim((string)$pageblocksSecret) === '';
    }

    /**
     * Разбор ответа siteverify. `success` обязателен и строго true. `score`
     * есть только у v3: присланный должен быть числом не ниже порога,
     * отсутствующий (v2, невидимая капча) — не повод отказать.
     */
    public static function passed($result, float $minScore = self::MIN_SCORE): bool
    {
        if (!is_array($result) || ($result['success'] ?? null) !== true) {
            return false;
        }

        if (!array_key_exists('score', $result)) {
            return true;
        }

        return is_numeric($result['score']) && (float)$result['score'] >= $minScore;
    }

    /**
     * Запрос к Google. Любой сбой сети — отказ: капча, которую не удалось
     * проверить, не пройдена.
     */
    public static function verify(string $token, string $secret, string $ip = ''): bool
    {
        if ($token === '' || $secret === '' || !function_exists('curl_init')) {
            return false;
        }

        $data = ['secret' => $secret, 'response' => $token];
        if ($ip !== '') {
            $data['remoteip'] = $ip;
        }

        $ch = curl_init(static::VERIFY_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
        ]);

        $response = curl_exec($ch);
        curl_close($ch);

        if (!is_string($response) || $response === '') {
            return false;
        }

        return static::passed(json_decode($response, true));
    }
}
