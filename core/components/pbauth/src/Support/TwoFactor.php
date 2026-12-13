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
     * `$counter` — интервал кода, которым подтвердили включение (его вернул
     * Totp::verify()). Он записывается как использованный: иначе тот же
     * шестизначный код ещё полминуты годился бы для входа.
     *
     * @return string[]
     */
    public static function enable($user, string $secret, int $backupCount = 8, int $counter = 0): array
    {
        $codes = static::generateBackupCodes($backupCount);

        static::write($user, static::enabledState($secret, $codes, $counter, time()));

        return $codes;
    }

    /**
     * Состояние только что включённой проверки: интервал подтверждающего кода
     * — последний использованный.
     *
     * @param string[] $codes резервные коды открытым текстом
     */
    public static function enabledState(string $secret, array $codes, int $counter, int $now): array
    {
        return [
            'secret' => $secret,
            'enabled' => true,
            'confirmed_at' => $now,
            'last_counter' => max(0, $counter),
            'backup' => array_map([static::class, 'hashCode'], array_values($codes)),
        ];
    }

    /**
     * Годится ли код этого интервала: только интервал позже последнего
     * использованного.
     */
    public static function counterFresh(int $counter, array $state): bool
    {
        return $counter > (int)($state['last_counter'] ?? 0);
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
        $id = static::userId($user);
        if (!$id || !static::state($user)) {
            return [];
        }

        $codes = static::generateBackupCodes($count);
        if (!UserState::resetCodes($id, array_map([static::class, 'hashCode'], $codes))) {
            return [];
        }

        return $codes;
    }

    /** Чем подтверждён вход: кодом приложения или резервным. */
    public const BY_APP = 'app';
    public const BY_BACKUP = 'backup';

    /**
     * Принимает код из приложения либо резервный код.
     *
     * Оба одноразовые: подошедший интервал запоминается, а использованный
     * резервный код вычёркивается. Без этого подсмотренный код работал бы ещё
     * полминуты, а резервный — вечно.
     */
    public static function verify($user, string $code, int $window = 1): bool
    {
        return static::verifyMethod($user, $code, $window) !== null;
    }

    /**
     * То же, что verify(), но говорит, чем подтвердили: BY_APP, BY_BACKUP
     * или null. Резервный код, например, доверия устройству не даёт.
     */
    public static function verifyMethod($user, string $code, int $window = 1): ?string
    {
        $id = static::userId($user);
        $state = $id ? UserState::totp($id) : [];
        if (empty($state['secret'])) {
            return null;
        }

        // Интервал занимается условным UPDATE: два параллельных запроса с одним
        // кодом не пройдут оба, хотя прочитали одно и то же.
        $counter = Totp::verify($state['secret'], $code, $window);
        if ($counter !== null) {
            if (!static::counterFresh($counter, $state)) {
                return null;
            }

            return UserState::advanceCounter($id, $counter) ? static::BY_APP : null;
        }

        return static::consumeBackupCode($id, $code, $state) ? static::BY_BACKUP : null;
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
