<?php

namespace Boshnik\PbAuth\Support;

/**
 * Один вход на учётную запись: новый вход выкидывает предыдущий.
 *
 * Зачем: логин и пароль от платного аккаунта иначе передают по кругу, и вместо
 * десяти подписок сайт получает одну на десятерых.
 *
 * Как: при входе запоминаем хеш идентификатора сессии (Support\UserState), а
 * на каждом запросе сверяем его с хешем текущего. Не совпал — значит этой сессии уже нашлась замена, и её
 * закрываем. Никаких попыток дотянуться до чужой сессии и убить её на месте:
 * хранилище сессий бывает разное (файлы, база, redis), а так работает везде.
 */
class SingleSession
{
    /** Сессия, которую выкидывать нельзя (менеджер зашёл под пользователем). */
    public const EXEMPT = 'pbauth.session_exempt';

    /** Флаг для страницы входа: «вас выкинуло, потому что вошли в другом месте». */
    public const KICKED = 'pbauth.session_kicked';

    public static function enabled(): bool
    {
        return (bool)Config::get('single_session', false);
    }

    /**
     * Закрепляет учётную запись за текущей сессией.
     */
    public static function claim($user): void
    {
        if (!static::enabled() || !$user || empty($user->id) || static::isExempt()) {
            return;
        }

        UserState::claimSession((int)$user->get('id'), (string)session_id());
    }

    /**
     * Помечает сессию неприкосновенной. Нужно для входа менеджера под чужой
     * учётной записью: посмотреть сайт глазами пользователя — не повод
     * выставлять самого пользователя за дверь.
     */
    public static function exempt(): void
    {
        $_SESSION[static::EXEMPT] = true;
    }

    /**
     * Снимает пометку: выход или обычный вход в этой же сессии. Иначе после
     * входа менеджера под пользователем сессия так и оставалась бы вне
     * проверки — и для того же пользователя, и для любого следующего.
     */
    public static function release(): void
    {
        unset($_SESSION[static::EXEMPT]);
    }

    public static function isExempt(): bool
    {
        return !empty($_SESSION[static::EXEMPT]);
    }

    /**
     * Проверка на каждом запросе.
     */
    public static function check(\modX $modx): void
    {
        if (!static::enabled() || static::isExempt()) {
            return;
        }

        $context = $modx->context->key ?? 'web';
        // Менеджер живёт своей жизнью: вход в панель не должен закрывать
        // пользователю сайт и наоборот.
        if ($context === 'mgr') {
            return;
        }

        $user = $modx->user ?? null;
        if (!$user || empty($user->id) || !$user->isAuthenticated($context)) {
            return;
        }

        $userId = (int)$user->get('id');
        $claimed = UserState::sessionHash($userId);
        // Пусто — значит вход был ещё до включения проверки. Не выкидываем, а
        // тихо закрепляем: иначе включение настройки разом выбросило бы всех.
        if ($claimed === '') {
            UserState::claimSession($userId, (string)session_id());

            return;
        }

        if (UserState::sessionMatches($claimed, (string)session_id())) {
            return;
        }

        static::kick($modx, $user);
    }

    protected static function kick(\modX $modx, $user): void
    {
        static::endSiteSession($user, $modx);

        $_SESSION[static::KICKED] = true;
    }

    /**
     * Закрывает пользователю сессию сайта во всех контекстах, кроме `mgr`.
     * Общая для «одного входа», «выйти на всех устройствах» и имперсонации.
     *
     * Сняв последний контекст, MODX уничтожает сессию целиком
     * (modUser::endSession()) и удаляет её cookie — а с ней и флаг, по
     * которому страница входа объясняет, что произошло. Поэтому на месте
     * уничтоженной открывается новая пустая сессия: вызывающий кладёт в неё
     * свой флаг.
     *
     * Кроме токенов в `$_SESSION`, сбрасывается и `$modx->user` в памяти
     * текущего запроса: иначе сниппеты и шаблоны, читающие `$modx->user->id`
     * без проверки `isAuthenticated()`, до конца запроса видели бы выкинутого
     * пользователя.
     */
    public static function endSiteSession($user, ?\modX $modx = null): void
    {
        $wasActive = session_status() === PHP_SESSION_ACTIVE;

        foreach (array_keys($_SESSION['modx.user.contextTokens'] ?? []) as $context) {
            if ($context === 'mgr') {
                continue;
            }

            $user->removeSessionContext($context);
            // isAuthenticated() смотрит ещё и сюда, а removeSessionContext
            // этот ключ не трогает.
            unset($_SESSION[$context . 'Validated']);
        }

        if ($wasActive && session_status() === PHP_SESSION_NONE && !headers_sent()) {
            session_id(session_create_id());
            session_start();
        }

        $modx = $modx ?? (($GLOBALS['modx'] ?? null) instanceof \modX ? $GLOBALS['modx'] : null);
        if ($modx !== null && method_exists($modx, 'newObject')) {
            $anonymous = $modx->newObject(\modUser::class);
            if (is_object($anonymous)) {
                $anonymous->fromArray([
                    'id' => 0,
                    'username' => method_exists($modx, 'getOption')
                        ? (string)$modx->getOption('default_username', null, '(anonymous)')
                        : '(anonymous)',
                    'active' => 0,
                ], '', true);
                $modx->user = $anonymous;
            }
        }
    }
}
