<?php

namespace Boshnik\PbAuth\Social;

use Boshnik\PbAuth\Models\PbaSocialAccount;
use Boshnik\PbAuth\Support\UserState;

/**
 * Привязки соцсетей и заведение пользователей по ним.
 */
class SocialAccounts
{
    /**
     * Пользователь создан входом через соцсеть и своего пароля не знает.
     *
     * Отмечаем это, чтобы не дать ему отвязать последнюю сеть и остаться совсем
     * без способа войти. Снимается, как только пароль задан осознанно — при
     * смене пароля или восстановлении.
     */
    public static function markPasswordless($user, bool $value = true): void
    {
        $id = $user ? (int)$user->get('id') : 0;
        if ($id > 0) {
            UserState::setSocialOnly($id, $value);
        }
    }

    public static function isPasswordless($user): bool
    {
        $id = $user ? (int)$user->get('id') : 0;

        return $id > 0 && UserState::socialOnly($id);
    }

    /**
     * `$account` — привязка этой пары (провайдер, id), если вызывающий её уже
     * нашёл: искать второй раз незачем.
     */
    public static function link(int $userId, string $provider, SocialUser $socialUser, ?PbaSocialAccount $account = null): PbaSocialAccount
    {
        $account = $account
            ?: PbaSocialAccount::findAccount($provider, $socialUser->id)
            ?: new PbaSocialAccount(['provider' => $provider, 'provider_id' => $socialUser->id]);

        $account->fill([
            'user_id' => $userId,
            'provider' => $provider,
            'provider_id' => $socialUser->id,
            'email' => $socialUser->email,
            'nickname' => $socialUser->nickname,
            'avatar' => $socialUser->avatar,
            'properties' => $socialUser->raw,
        ]);

        if (!$account->exists || $account->isDirty()) {
            $account->save();
        }

        return $account;
    }

    /**
     * Свободное имя пользователя на основе того, что прислал провайдер.
     */
    public static function username(\modX $modx, SocialUser $socialUser, string $provider): string
    {
        $base = $socialUser->nickname ?: strstr($socialUser->email, '@', true) ?: $provider;
        $base = preg_replace('/[^a-zA-Z0-9_.-]/', '', static::translit($base));
        $base = trim(substr($base, 0, 24), '._-');

        if (strlen($base) < 3) {
            $base = $provider . '_user';
        }

        $taken = static::takenUsernames($modx, $base);
        $username = static::freeUsername($base, $taken);

        // Среди не-ASCII логинов MySQL считает равными и буквы с диакритикой
        // (`josé1` = `jose1`, сравнение ai_ci), а PHP — нет. Тогда найденное
        // перепроверяется базой, как это делал прежний цикл.
        if (!static::comparableInPhp($taken)) {
            while ($modx->getCount(\modUser::class, ['username' => $username]) > 0) {
                $taken[] = $username;
                $username = static::freeUsername($base, $taken);
            }
        }

        return $username;
    }

    /**
     * Совпадает ли сравнение в PHP с MySQL: для одной латиницы (ASCII) —
     * да, это просто «без учёта регистра».
     *
     * @param string[] $taken
     */
    public static function comparableInPhp(array $taken): bool
    {
        foreach ($taken as $name) {
            if (preg_match('/[^\x00-\x7F]/', (string)$name)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Первое свободное из `base`, `base1`, `base2`, … `$taken` — занятые
     * логины, сравниваются без учёта регистра, как `username` в MySQL.
     *
     * @param string[] $taken
     */
    public static function freeUsername(string $base, array $taken): string
    {
        $busy = [];
        foreach ($taken as $name) {
            $busy[mb_strtolower((string)$name, 'UTF-8')] = true;
        }

        $username = $base;
        $suffix = 0;
        while (isset($busy[mb_strtolower($username, 'UTF-8')])) {
            $suffix++;
            $username = $base . $suffix;
        }

        return $username;
    }

    /**
     * Занятые логины, начинающиеся с `base`, одним запросом. Лишние (`base_x`,
     * `basement`) отсеет freeUsername(): ему нужны только `base` и `base<цифры>`.
     *
     * @return string[]
     */
    protected static function takenUsernames(\modX $modx, string $base): array
    {
        $query = $modx->newQuery(\modUser::class);
        $query->select('username');
        $query->where(['username:LIKE' => addcslashes($base, '\\%_') . '%']);

        if (!$query->prepare() || !$query->stmt->execute()) {
            return [];
        }

        return $query->stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * Имена из соцсетей чаще всего кириллические, а `username` в MODX проверяется
     * на латиницу. Транслитерация нужна только чтобы получить читаемую основу —
     * при совпадении к ней всё равно добавится число.
     */
    protected static function translit(string $value): string
    {
        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'i', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'h', 'ц' => 'c', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch',
            'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
            'і' => 'i', 'ї' => 'i', 'є' => 'e', 'ґ' => 'g',
        ];

        return strtr(mb_strtolower($value, 'UTF-8'), $map);
    }
}
