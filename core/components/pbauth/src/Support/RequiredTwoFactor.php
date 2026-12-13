<?php

namespace Boshnik\PbAuth\Support;

/**
 * Обязательный второй фактор для групп из `two_factor_required_groups`.
 *
 * Пользователь такой группы без включённого второго фактора не открывает на
 * сайте ничего, кроме страницы подключения и её форм, выхода и возврата
 * менеджера в админку. Проверка — на каждом запросе сайта
 * (Events\OnHandleRequest), поэтому стоить она должна почти ничего:
 *
 * - список групп пуст — выход на первой строке, ни одного запроса;
 * - решение запоминается в сессии: «не требуется» (вне групп) и «выполнено»
 *   (фактор включён) больше не проверяются, состав групп читается один раз;
 * - пока требование не выполнено, на каждом запросе смотрится только
 *   включён ли фактор — строка `pba_user_state` уже прочитана проверками
 *   сессии (UserState держит её до конца запроса).
 *
 * Запомненное привязано к пользователю и моменту входа
 * (LogoutEverywhere::startedAt()): новый вход проверяет группы заново. Значит,
 * пользователь, добавленный в группу посреди сессии, попадёт под требование
 * при следующем входе.
 *
 * Сессия менеджера под пользователем (Support\Impersonation) под требование
 * не попадает: менеджер смотрит сайт глазами пользователя, подключать за него
 * второй фактор не его дело. Решение (decide(), pathAllowed()) — без MODX:
 * его проверяет tests/required-two-factor.php.
 */
class RequiredTwoFactor
{
    /** Запомненное решение: ['user' => id, 'since' => время входа, 'state' => …]. */
    public const KEY = 'pbauth.2fa_required';

    public const NOT_REQUIRED = 'not_required';
    public const REQUIRED = 'required';
    public const MET = 'met';

    public const ALLOW = 'allow';
    public const SETUP = 'setup';

    /** Пути, открытые до подключения: страница и её формы, выход, возврат менеджера, шаг кода. */
    public const ALLOWED_PATHS = ['profile/two-factor', 'logout', 'impersonate/stop', 'two-factor'];

    public const SETUP_PATH = 'profile/two-factor';

    /**
     * Имена групп из настройки: список или строка через запятую.
     *
     * @return string[]
     */
    public static function groups($value = null): array
    {
        $value = func_num_args() ? $value : Config::get('two_factor_required_groups', []);
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        $groups = [];
        foreach ((array)$value as $group) {
            $group = is_scalar($group) ? trim((string)$group) : '';
            if ($group !== '') {
                $groups[] = $group;
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * Включена ли возможность: есть группы и второй фактор вообще включён.
     */
    public static function active(): bool
    {
        return (bool)Config::get('two_factor_enabled', true) && static::groups() !== [];
    }

    /**
     * Решение без MODX: пускать на запрошенный адрес или вести на подключение.
     */
    public static function decide(bool $required, bool $enabled, bool $impersonating, bool $pathAllowed): string
    {
        if (!$required || $enabled || $impersonating || $pathAllowed) {
            return static::ALLOW;
        }

        return static::SETUP;
    }

    /**
     * Открыт ли путь (без языкового префикса, без ведущего и замыкающего
     * слэша) тому, кто ещё не подключил второй фактор.
     */
    public static function pathAllowed(string $path): bool
    {
        $path = trim($path, '/');

        return in_array($path, static::ALLOWED_PATHS, true)
            || str_starts_with($path, static::SETUP_PATH . '/');
    }

    /**
     * Обязателен ли второй фактор этому пользователю — без запомненного:
     * для страницы подключения и отказа в выключении.
     */
    public static function requiredFor($user): bool
    {
        if (!$user || empty($user->id) || !static::active()) {
            return false;
        }

        return static::inGroups($user, static::groups());
    }

    public static function inGroups($user, array $groups): bool
    {
        return $groups !== [] && (bool)$user->isMember($groups, false);
    }

    /**
     * Запомненное решение для этого пользователя и этого входа или null.
     */
    public static function remembered(int $userId, int $since): ?string
    {
        $record = $_SESSION[static::KEY] ?? null;

        if (!is_array($record)
            || (int)($record['user'] ?? 0) !== $userId
            || (int)($record['since'] ?? -1) !== $since
            || !in_array($record['state'] ?? null, [static::NOT_REQUIRED, static::REQUIRED, static::MET], true)
        ) {
            return null;
        }

        return $record['state'];
    }

    public static function remember(int $userId, int $since, string $state): void
    {
        $_SESSION[static::KEY] = ['user' => $userId, 'since' => $since, 'state' => $state];
    }

    public static function forget(): void
    {
        unset($_SESSION[static::KEY]);
    }

    /**
     * Проверка на каждом запросе сайта.
     */
    public static function check(\modX $modx): void
    {
        if (static::evaluate($modx) === static::SETUP) {
            static::refuse($modx);
        }
    }

    /**
     * Решение для текущего запроса: ALLOW или SETUP. Отказ не отправляет —
     * только решает и запоминает решённое в сессии.
     */
    public static function evaluate(\modX $modx, ?string $path = null): string
    {
        if (!static::active()) {
            return static::ALLOW;
        }

        $context = $modx->context->key ?? 'web';
        if ($context === 'mgr') {
            return static::ALLOW;
        }

        $user = $modx->user ?? null;
        if (!$user || empty($user->id) || !$user->isAuthenticated($context)) {
            return static::ALLOW;
        }

        if (Impersonation::active($modx)) {
            return static::ALLOW;
        }

        $userId = (int)$user->get('id');
        $since = (int)(LogoutEverywhere::startedAt($userId) ?? 0);
        $state = static::remembered($userId, $since);

        if ($state === static::NOT_REQUIRED || $state === static::MET) {
            return static::ALLOW;
        }

        if ($state === null) {
            if (!static::inGroups($user, static::groups())) {
                static::remember($userId, $since, static::NOT_REQUIRED);

                return static::ALLOW;
            }

            static::remember($userId, $since, static::REQUIRED);
        }

        if (TwoFactor::isEnabled($user)) {
            static::remember($userId, $since, static::MET);

            return static::ALLOW;
        }

        return static::decide(true, false, false, static::pathAllowed($path ?? static::currentPath()));
    }

    /**
     * Путь запроса так, как его видит маршрутизатор PageBlocks: без
     * `index.php`, `.html`, слэшей по краям и языкового префикса.
     */
    public static function currentPath(): string
    {
        if (function_exists('uri')) {
            $path = (string)uri();
        } else {
            $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
            $path = str_replace('.html', '', (string)preg_replace('#^/?index\.php/?#', '', $path));
        }

        $resolver = '\\Boshnik\\PageBlocks\\Services\\LanguageResolver';
        if (class_exists($resolver)) {
            try {
                $path = $resolver::stripPrefix($path);
            } catch (\Throwable $e) {
            }
        }

        return trim($path, '/');
    }

    /**
     * Отказ: запросу, ждущему JSON, — 403 с сообщением и адресом страницы
     * подключения, остальным — переход на неё.
     */
    protected static function refuse(\modX $modx): void
    {
        $url = static::setupUrl();

        if (static::expectsJson()) {
            if (!headers_sent()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                header('Cache-Control: no-store');
            }

            echo json_encode([
                'success' => false,
                'message' => static::message($modx),
                'errors' => [],
                'redirect' => $url,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            exit;
        }

        if (!headers_sent()) {
            header('Cache-Control: no-store');
            header('Location: ' . $url, true, 303);
        }

        exit;
    }

    public static function setupUrl(): string
    {
        if (function_exists('route')) {
            try {
                $url = (string)route('pageTwoFactorSettings');
                if ($url !== '') {
                    return $url;
                }
            } catch (\Throwable $e) {
            }
        }

        $base = defined('MODX_SITE_URL') ? rtrim(MODX_SITE_URL, '/') : '';

        return $base . '/' . static::SETUP_PATH;
    }

    protected static function expectsJson(): bool
    {
        $request = '\\Boshnik\\PageBlocks\\Http\\Request';
        if (class_exists($request) && method_exists($request, 'expectsJsonFromServer')) {
            return (bool)$request::expectsJsonFromServer($_SERVER);
        }

        return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest'
            || stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    }

    /**
     * Текст отказа на языке страницы. Язык PageBlocks выбирает позже, на
     * своём обработчике того же события, поэтому здесь он берётся сам.
     */
    protected static function message(\modX $modx): string
    {
        $locale = (string)$modx->getOption('cultureKey', null, '');

        $resolver = '\\Boshnik\\PageBlocks\\Services\\LanguageResolver';
        if (class_exists($resolver)) {
            try {
                $language = $resolver::current();
                $locale = (string)($language['culture_key'] ?? $locale);
            } catch (\Throwable $e) {
            }
        }

        $lang = '\\Boshnik\\PageBlocks\\Support\\Lang';
        if (class_exists($lang)) {
            return (string)$lang::get('auth.two_factor_required', [], $locale);
        }

        return function_exists('lang') ? (string)lang('auth.two_factor_required') : 'auth.two_factor_required';
    }
}
