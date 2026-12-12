<?php

namespace Boshnik\PbAuth\Support;

/**
 * Состояние двухфакторной проверки у пользователя.
 *
 * Хранится в `pba_user_state` (Support\UserState), а не в `extended`: там его
 * было видно в менеджере, и сохранение давно открытой формы пользователя
 * откатывало его. Константа KEY осталась для совместимости — так назывался
 * ключ в `extended`.
 */
class TwoFactor
{
    public const KEY = 'pbauth';

    public static function state($user): array
    {
        $id = static::userId($user);

        return $id ? UserState::totp($id) : [];
    }

    public static function isEnabled($user): bool
    {
        $state = static::state($user);

        return !empty($state['enabled']) && !empty($state['secret']);
    }

    /**
     * Включает проверку и выдаёт резервные коды — единственный раз, когда они
     * видны открытым текстом.
     *
     * @return string[]
     */
    public static function enable($user, string $secret, int $backupCount = 8): array
    {
        $codes = static::generateBackupCodes($backupCount);

        static::write($user, [
            'secret' => $secret,
            'enabled' => true,
            'confirmed_at' => time(),
            'last_counter' => 0,
            'backup' => array_map([static::class, 'hashCode'], $codes),
        ]);

        return $codes;
    }

    public static function disable($user): void
    {
        static::write($user, null);
    }

    /**
     * @return string[] новые коды
     */
    public static function regenerateBackupCodes($user, int $count = 8): array
    {
        $state = static::state($user);
        if (!$state) {
            return [];
        }

        $codes = static::generateBackupCodes($count);
        $state['backup'] = array_map([static::class, 'hashCode'], $codes);
        static::write($user, $state);

        return $codes;
    }

    /**
     * Принимает код из приложения либо резервный код.
     *
     * Оба одноразовые: подошедший интервал запоминается, а использованный
     * резервный код вычёркивается. Без этого подсмотренный код работал бы ещё
     * полминуты, а резервный — вечно.
     */
    public static function verify($user, string $code, int $window = 1): bool
    {
        $id = static::userId($user);
        $state = $id ? UserState::totp($id) : [];
        if (empty($state['secret'])) {
            return false;
        }

        // Интервал занимается условным UPDATE: два параллельных запроса с одним
        // кодом не пройдут оба, хотя прочитали одно и то же.
        $counter = Totp::verify($state['secret'], $code, $window);
        if ($counter !== null) {
            if ($counter <= (int)($state['last_counter'] ?? 0)) {
                return false;
            }

            return UserState::advanceCounter($id, $counter);
        }

        return static::consumeBackupCode($id, $code, $state);
    }

    public static function backupCodesLeft($user): int
    {
        return count(static::state($user)['backup'] ?? []);
    }

    /**
     * Вычёркивает резервный код условным UPDATE: список меняется, только если
     * в базе он всё ещё тот, что прочитан. Проиграл гонку — код уже потрачен
     * параллельным запросом, и этот запрос его не принимает.
     */
    protected static function consumeBackupCode(int $userId, string $code, array $state): bool
    {
        $hash = static::hashCode($code);
        $stored = $state['backup'] ?? [];
        $remaining = [];
        $used = false;

        foreach ($stored as $item) {
            if (!$used && hash_equals($item, $hash)) {
                $used = true;
                continue;
            }
            $remaining[] = $item;
        }

        if (!$used) {
            return false;
        }

        return UserState::replaceCodes($userId, $stored, $remaining);
    }

    /**
     * @return string[]
     */
    protected static function generateBackupCodes(int $count): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            // Десять знаков из алфавита base32 — полсотни бит, подобрать нельзя.
            // В нём нет нуля и единицы, поэтому переписанные с экрана на бумагу
            // O и I ни с чем не спутать.
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= Totp::ALPHABET[random_int(0, strlen(Totp::ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }

        return $codes;
    }

    /**
     * Резервный код — случайные полсотни бит, перебрать его нельзя, поэтому
     * медленный хеш не нужен. Наоборот, вреден: восемь bcrypt на каждую попытку
     * дали бы дешёвый способ нагрузить сервер.
     */
    protected static function hashCode(string $code): string
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $code));

        return hash('sha256', $normalized);
    }

    protected static function write($user, ?array $state): void
    {
        $id = static::userId($user);
        if ($id) {
            UserState::saveTotp($id, $state);
        }
    }

    protected static function userId($user): int
    {
        return $user ? (int)$user->get('id') : 0;
    }
}
