<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PageBlocks\Support\Mail;
use Boshnik\PageBlocks\Support\RateLimiter;
use Boshnik\PbAuth\Social\DriverRegistry;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\AfterResponse;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\EmailLogin;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\LogoutEverywhere;
use Boshnik\PbAuth\Support\Passkeys;
use Boshnik\PbAuth\Support\PasswordLeak;
use Boshnik\PbAuth\Support\RequiredTwoFactor;
use Boshnik\PbAuth\Support\SafeRedirect;
use Boshnik\PbAuth\Support\SingleSession;
use Boshnik\PbAuth\Support\SocialState;
use Boshnik\PbAuth\Support\Token;
use Boshnik\PbAuth\Support\TrustedDevices;
use Boshnik\PbAuth\Support\TwoFactor;
use Boshnik\PbAuth\Support\VerifyToken;
use Boshnik\PbAuth\Support\WebLogin;
use PageBlocks\App\Http\Controllers\Controller;

class AuthController extends Controller
{
    public $userClassKey = \modUser::class;
    public $profileClassKey = \modUserProfile::class;

    /**
     * Не снимать с сессии пометку SingleSession::EXEMPT и запись режима
     * Support\Impersonation при входе. Ставит только вход менеджера под
     * пользователем; любой другой вход и то и другое снимает.
     */
    protected bool $keepSessionExempt = false;

    /**
     * Строка доверенного устройства, которым requiresTwoFactor() пропустил
     * шаг кода. Вход состоялся — recordLogin() отмечает устройство и пишет
     * способ «доверенное устройство».
     */
    protected ?array $trustedDevice = null;

    public function __construct(\modX $modx)
    {
        parent::__construct($modx);

        $this->modx->lexicon->load('core:default');
        $this->modx->lexicon->load('core:user');
    }

    public function getProccesorPath(string $name): string
    {
        $map = [
            'login' => 'Security/Login',
            'logout' => 'Security/Logout',
        ];

        return $map[$name] ?? '';
    }

    /**
     * Страница компонента: шаблон-обёртка и чанк формы берутся из конфига,
     * чтобы сайт менял вёрстку, не переписывая контроллер.
     */
    protected function page(string $view, string $action, array $data = [])
    {
        $form = Config::get("forms.$action");
        if ($form !== null && !array_key_exists('form', $data)) {
            $data['form'] = $form;
        }

        // Меню профиля должно знать, показывать ли раздел второго фактора, а
        // рисуется оно в шаблоне-обёртке любой страницы профиля.
        $data['two_factor_available'] = (bool)Config::get('two_factor_enabled', true);
        $data['security_available'] = $this->securityPageAvailable();
        // Ссылка «Войти по ссылке из письма» на форме входа.
        $data['email_login_available'] = EmailLogin::enabled();
        // Кнопка «Войти с ключом доступа» на форме входа и раздел ключей на
        // «Безопасности»; скрипт у них общий.
        $data['passkeys_available'] = Passkeys::enabled();
        if ($data['passkeys_available']) {
            $data['passkeys_script'] = $this->modx->getOption('assets_url', null, '/assets/') . 'components/pbauth/js/passkeys.js';
        }

        if (!empty($_SESSION[SingleSession::KICKED])) {
            $data['kicked_message'] = lang('auth.session_taken_over');
            unset($_SESSION[SingleSession::KICKED]);
        }

        if (!empty($_SESSION[LogoutEverywhere::REVOKED])) {
            $data['kicked_message'] = lang('auth.sessions_revoked');
            unset($_SESSION[LogoutEverywhere::REVOKED]);
        }

        // Провайдер возвращает человека переходом по ссылке, поэтому сообщение
        // об исходе везём через сессию и показываем на первой же странице.
        if (!empty($_SESSION['pbauth.social_message'])) {
            $data['social_message'] = $_SESSION['pbauth.social_message'];
            unset($_SESSION['pbauth.social_message']);
        }

        $data['social_providers'] = $this->socialProviders();

        // Плашку режима менеджера под пользователем подключает обёртка
        // (`auth/chunks/impersonate.banner`), данные ей приносит страница.
        $data['impersonation'] = Impersonation::status($this->modx);

        // Обычно хватает двух обёрток на все страницы, но отдельной странице
        // можно назначить свою: `views.two_factor` перебивает `views.profile`.
        $template = Config::get("views.$action") ?: Config::get("views.$view");

        return view($template, $data);
    }

    /**
     * Настроенные провайдеры для кнопок входа.
     *
     * Список собирается здесь, а не тегом в шаблоне: чанк с кнопками включают
     * из разных форм, и данные ему должна приносить страница.
     */
    protected function socialProviders(): array
    {
        $providers = [];

        foreach (DriverRegistry::available() as $key => $driver) {
            $config = Config::get("social.providers.$key", []);
            $callback = rtrim(MODX_SITE_URL, '/') . '/auth/' . $key . '/callback';
            if (!$driver->isRedirectBased()) {
                $callback .= '?state=' . SocialState::issue();
            }

            $providers[$key] = [
                'key' => $key,
                'title' => lang("auth.social_$key"),
                'redirect' => $driver->isRedirectBased(),
                'url' => route('socialRedirect', ['provider' => $key]),
                'callback' => $callback,
                'bot_name' => $config['bot_name'] ?? '',
            ];
        }

        return $providers;
    }

    /**
     * Есть ли что показать на странице «Безопасность».
     */
    protected function securityPageAvailable(): bool
    {
        return LoginLog::enabled() || LogoutEverywhere::enabled() || TrustedDevices::enabled() || Passkeys::enabled();
    }

    /**
     * Новый пароль, который человек задал сам, — из известных утечек
     * (Support\PasswordLeak, `password_leak_check`): готовый ответ с ошибкой
     * поля `password` либо null. Зовётся последним перед записью: остальные
     * проверки прошли, но ещё ничего не создано, не сменено и не погашено.
     * Сервис не ответил — null, пароль принимается. Пароли, которые pbAuth
     * придумывает сам (вход соцсетью), сюда не идут.
     */
    protected function passwordLeakError(string $password)
    {
        if (!PasswordLeak::rejects($password)) {
            return null;
        }

        return response()->error('', [
            'password' => lang('auth.password_leak_error'),
        ]);
    }

    /**
     * Смена и сброс пароля забывают доверенные устройства пользователя, гасят
     * его запросы входа из письма, снимают отметку «пароль из утечек» и
     * закрывают остальные его сессии (`logout_others_on_password_change`).
     * Пароль уже сменён, поэтому сбой здесь — строка в лог, а не ошибка в
     * ответ.
     */
    protected function closeOtherSessions(int $userId): void
    {
        $this->dropTrustedDevices($userId);
        EmailLogin::forgetAll($userId);
        PasswordLeak::forget($userId);

        if (!LogoutEverywhere::onPasswordChange()) {
            return;
        }

        try {
            LogoutEverywhere::revoke($userId);
        } catch (\Throwable $e) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, '[pbAuth] Не закрыты остальные сессии пользователя ' . $userId . ': ' . $e->getMessage());
        }
    }

    /**
     * Забывает доверенные устройства пользователя и гасит cookie в этом
     * браузере: выключение и включение второго фактора, смена пароля,
     * «выйти на всех устройствах», кнопка на странице «Безопасность».
     */
    protected function dropTrustedDevices(int $userId): int
    {
        $count = TrustedDevices::forgetAll($userId);
        TrustedDevices::clearCookie();

        return $count;
    }

    /**
     * Строка в журнал входов (Support\LoginLog). Сбой записи вход не ломает.
     *
     * Удачный вход после того, как шаг кода пропустило доверенное устройство,
     * пишется способом «доверенное устройство», и устройству обновляется
     * время использования — здесь, а не в requiresTwoFactor(): там вход ещё
     * может не состояться (неверный пароль). Вход из письма и ключом
     * доступа свой способ сохраняют (LoginLog::isEmailMethod(),
     * LoginLog::isPasskeyMethod()).
     */
    protected function recordLogin($user, string $method, string $event = LoginLog::LOGIN): void
    {
        if ($event === LoginLog::LOGIN && $this->trustedDevice !== null) {
            TrustedDevices::touch((int)($this->trustedDevice['id'] ?? 0));
            $this->trustedDevice = null;
            if (!LoginLog::isEmailMethod($method) && !LoginLog::isPasskeyMethod($method)) {
                $method = LoginLog::METHOD_TRUSTED_DEVICE;
            }
        }

        LoginLog::record((int)($user ? $user->get('id') : 0), $event, $method);
    }

    protected function redirectTo(string $action, string $default = '/'): string
    {
        return Config::get("redirects.$action", $default);
    }

    /**
     * Адрес возврата, присланный извне: путь внутри сайта или пустая строка.
     * Правило — в SafeRedirect::path().
     */
    protected function safeRedirect($target): string
    {
        return SafeRedirect::path($target);
    }

    /**
     * Почему этому пользователю нельзя открыть сессию: AccountAccess::INACTIVE,
     * AccountAccess::BLOCKED или null, если можно.
     */
    protected function loginDenial($user, bool $requireActive = true): ?string
    {
        return AccountAccess::check($user, $requireActive);
    }

    /**
     * Засчитывает попытку и говорит, вышла ли она за предел.
     *
     * Через RateLimiter PageBlocks, а не cache(): там чтение и запись счётчика
     * идут под блокировкой файла, и параллельные запросы не проскакивают
     * предел, прочитав одно и то же старое значение. Попытка засчитывается до
     * действия, поэтому и отказ, и неудача тоже считаются. Окно отсчитывается
     * от первой попытки и отказами не продлевается. Предел 0 — без
     * ограничения.
     */
    protected function throttled(string $key, int $limit, int $decaySeconds): bool
    {
        if ($limit <= 0) {
            return false;
        }

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return true;
        }

        return RateLimiter::hit($key, max(1, $decaySeconds)) > $limit;
    }

    /**
     * Ключ счётчика по адресу почты: без самого адреса, кэш лежит на диске.
     */
    protected function emailLimitKey(string $prefix, string $email): string
    {
        return $prefix . ':' . sha1(mb_strtolower(trim($email), 'UTF-8'));
    }

    /**
     * Группы нового пользователя из `user_groups`: регистрация формой и
     * регистрация через соцсеть.
     */
    protected function setUserGroups($user): void
    {
        foreach (Config::get('user_groups', []) as $group) {
            $user->joinGroup($group);
        }
    }

    public function getContexts(): array
    {
        $addContexts = [];
        if (!$this->modx->getOption('pageblocks_context_aware', null, false)) {
            return $addContexts;
        }

        $contexts = $this->modx->getOption('pageblocks_contexts', null, '');
        if (!empty($contexts)) {
            $contexts = json_decode($contexts, true);
            $addContexts = array_column($contexts, 'key');
        }

        $defaultContext = $this->modx->context->key ?? 'web';
        $addContexts = array_filter($addContexts, fn($context) => $context !== $defaultContext);

        return array_values($addContexts);
    }

    /**
     * Открывает пользователю сессию в текущем контексте и во всех дополнительных.
     *
     * Через addSessionContext(), а не правкой $_SESSION напрямую: MODX при этом
     * ещё и обновляет отметку последнего входа и внутреннее состояние
     * пользователя. Процессор входа тут не подходит — им пользуются те места,
     * где пароля на руках уже нет: подтверждение почты, второй фактор, вход
     * менеджера под чужой учётной записью.
     *
     * `$attributes` — то, что процессор называет атрибутами входа
     * (loginAttributes()): контексты и «запомнить меня». Переданы — сессия
     * открывается в их контекстах и cookie получает срок, как в
     * `addSessionContexts()` процессора. Не переданы — текущий контекст плюс
     * дополнительные, срок cookie не трогается.
     *
     * Неактивному и заблокированному сессию не открывает. Вызывающий проверяет
     * это заранее через loginDenial() и сам решает, что ответить; здесь —
     * страховка на случай, если проверку забудут.
     */
    protected function authenticate($user, ?array $attributes = null): void
    {
        if ($this->loginDenial($user) !== null) {
            $this->modx->log(\modX::LOG_LEVEL_ERROR, '[pbAuth] Отказано в сессии неактивному или заблокированному пользователю ' . (int)($user->id ?? 0));

            return;
        }

        if (!$this->keepSessionExempt) {
            Impersonation::forget();
        }

        if ($attributes === null) {
            $contexts = array_merge([$this->modx->context->key ?? 'web'], $this->getContexts());
        } else {
            $contexts = array_merge([(string)($attributes['loginContext'] ?? '')], (array)($attributes['addContexts'] ?? []));
        }

        $lifetime = $attributes === null ? null : WebLogin::cookieLifetime(
            !empty($attributes['rememberme']),
            (int)($attributes['lifetime'] ?? 0)
        );

        $contexts = array_unique(array_filter(array_map('strval', $contexts)));
        if (!$contexts) {
            $contexts = [$this->modx->context->key ?? 'web'];
        }

        foreach ($contexts as $context) {
            $user->addSessionContext($context);

            if ($lifetime !== null) {
                $_SESSION['modx.' . $context . '.session.cookie.lifetime'] = $lifetime;
            }
        }

        SingleSession::claim($user);
        LogoutEverywhere::stamp((int)$user->get('id'));
    }

    /**
     * Атрибуты входа в том виде, в каком их собирает процессор MODX и получают
     * обработчики `OnBeforeWebLogin` и `OnWebLogin`.
     */
    protected function loginAttributes(bool $remember = false, ?int $lifetime = null): array
    {
        return [
            'rememberme' => $remember,
            'lifetime' => $lifetime ?? (int)$this->modx->getOption('session_cookie_lifetime', null, 0),
            'loginContext' => $this->modx->context->key ?? 'web',
            'addContexts' => $this->getContexts(),
        ];
    }

    /**
     * `OnBeforeWebLogin` с параметрами процессора. Обработчик может поправить
     * атрибуты (по ссылке, как у процессора) или запретить вход. Возвращает
     * текст отказа либо null; отказ без текста — общий «доступ запрещён».
     */
    protected function beforeWebLogin(string $username, string $password, array &$attributes): ?string
    {
        $response = $this->modx->invokeEvent('OnBeforeWebLogin', [
            'username' => $username,
            'password' => $password,
            'attributes' => [
                'rememberme' => &$attributes['rememberme'],
                'lifetime' => &$attributes['lifetime'],
                'loginContext' => &$attributes['loginContext'],
                'addContexts' => &$attributes['addContexts'],
            ],
        ]);

        $denial = WebLogin::denial($response);
        if ($denial === null) {
            return null;
        }

        return $denial !== '' ? $denial : (string)$this->modx->lexicon('access_denied');
    }

    /**
     * `OnWebLogin` после открытия сессии — на входах мимо процессора: второй
     * фактор, подтверждение почты, соцсеть. Вход менеджера под пользователем
     * его не вызывает: это не вход самого пользователя.
     */
    protected function fireWebLogin($user, ?array $attributes = null): void
    {
        $this->modx->invokeEvent('OnWebLogin', [
            'user' => $user,
            'attributes' => $attributes ?? $this->loginAttributes(),
        ]);
    }

    /**
     * Копия `checkUserSettings()` процессора: настройки пользователя
     * `allowed_ip` и `allowed_days`. Текст отказа или null.
     */
    protected function userSettingsDenial($user, string $fallbackIp = ''): ?string
    {
        $settings = [];
        foreach ($user->getMany('UserSettings') as $setting) {
            $settings[] = [$setting->get('key'), (string)$setting->get('value')];
        }

        if (!$settings) {
            return null;
        }

        $ip = $fallbackIp;
        if (is_object($this->modx->request ?? null) && method_exists($this->modx->request, 'getClientIp')) {
            $ip = (string)($this->modx->request->getClientIp()['ip'] ?? $fallbackIp);
        }

        $key = WebLogin::settingsDenial($settings, $ip, (int)getdate()['wday']);
        if ($key === null) {
            return null;
        }

        $this->modx->lexicon->load('core:login');

        return (string)$this->modx->lexicon($key);
    }

    /**
     * Нужен ли шаг кода. Не нужен и тогда, когда браузер — доверенное
     * устройство этого пользователя (Support\TrustedDevices): строка
     * запоминается, вход отметит её в recordLogin().
     */
    protected function requiresTwoFactor($user): bool
    {
        $this->trustedDevice = null;

        if (!Config::get('two_factor_enabled', true) || !TwoFactor::isEnabled($user)) {
            return false;
        }

        if (!TrustedDevices::enabled()) {
            return true;
        }

        $this->trustedDevice = TrustedDevices::recognize((int)$user->get('id'), RequiredTwoFactor::requiredFor($user));

        return $this->trustedDevice === null;
    }

    /**
     * Заводит ожидание второго фактора вместо сессии и отдаёт адрес страницы
     * ввода кода. В сессии остаются id, срок ожидания и атрибуты входа
     * (loginAttributes(): «запомнить меня» и контексты) — пароля там нет.
     * Без атрибутов (вход соцсетью) сессия после кода откроется как обычно.
     * `$method` — способ первого шага для журнала (LoginLog::afterTwoFactor()),
     * пусто — пароль и прочие, как прежде.
     */
    protected function beginTwoFactor($user, string $redirect, ?array $attributes = null, string $method = ''): string
    {
        $_SESSION[TwoFactorController::PENDING] = [
            'id' => $user->get('id'),
            'expires' => time() + (int)Config::get('two_factor_challenge_ttl', 300),
            'redirect' => $redirect ?: $this->redirectTo('login'),
            'attributes' => $attributes,
            'method' => $method,
        ];

        return route('pageTwoFactorChallenge');
    }

    public const VERIFY_EXPIRED = 'pbauth.verify_expired';

    public function verifyEmail(string $token)
    {
        $user = $this->findUserByVerifyToken($token);
        if (!$user) {
            return redirect(route('login'));
        }

        $state = VerifyToken::state((bool)$user->get('active'), $user->get('remote_data'), time());

        // Ссылка устарела — человеку нужна новая, а не страница входа, на
        // которой он упрётся в «аккаунт не активирован».
        if ($state === VerifyToken::EXPIRED) {
            $_SESSION[static::VERIFY_EXPIRED] = true;

            return redirect(route('pageResendVerification'));
        }

        if ($state !== VerifyToken::VALID) {
            return redirect(route('login'));
        }

        if ($this->loginDenial($user, false) !== null) {
            return redirect(route('login'));
        }

        $user->set('active', true);
        $user->set('remote_key', null);
        $user->set('remote_data', null);
        $user->save();

        $this->authenticate($user);
        $this->fireWebLogin($user);
        $this->recordLogin($user, LoginLog::METHOD_VERIFY_EMAIL);

        Dispatcher::fire(Dispatcher::AFTER_VERIFY_EMAIL, ['user' => $user]);

        return redirect($this->redirectTo('verify_email'));
    }

    /**
     * Пользователь по токену из ссылки подтверждения.
     *
     * В базе лежит хеш (Token::hash()). Токены, выданные до этого, лежат
     * открытым текстом с пустым `remote_data` — их ищем вторым шагом, и только
     * токен нашего вида: короткие коды старых сайтов, перенесённые в
     * `remote_key`, ссылкой подтверждения не считаются, иначе `/verify-email/5`
     * активировал бы чужой аккаунт.
     */
    protected function findUserByVerifyToken(string $token)
    {
        if ($token === '') {
            return null;
        }

        $user = $this->modx->getObject($this->userClassKey, ['remote_key' => Token::hash($token)]);
        if ($user) {
            return $user;
        }

        if (!Token::wellFormed($token)) {
            return null;
        }

        $user = $this->modx->getObject($this->userClassKey, ['remote_key' => $token]);

        return $user && VerifyToken::legacy($user->get('remote_data')) ? $user : null;
    }

    /**
     * Выдаёт пользователю новый токен подтверждения: в `remote_key` — хеш, в
     * `remote_data` — срок (`verify_email_ttl`). Возвращает исходный токен для
     * письма. Не сохраняет — это делает вызывающий.
     */
    protected function issueVerifyToken($user): string
    {
        $token = Token::generate();
        $ttl = max(60, (int)Config::get('verify_email_ttl', 259200));

        $user->set('remote_key', Token::hash($token));
        $user->set('remote_data', VerifyToken::remoteData(time() + $ttl));

        return $token;
    }

    /**
     * Письмо со ссылкой подтверждения. Живёт здесь, а не в RegisterController,
     * потому что то же письмо шлёт и повторная отправка.
     */
    protected function sendNotificationEmail(array $data): void
    {
        $username = htmlspecialchars($data['username'] ?? '', ENT_QUOTES, 'UTF-8');
        $email = filter_var($data['email'], FILTER_VALIDATE_EMAIL);
        $token = preg_replace('/[^a-f0-9]/i', '', $data['token'] ?? '');

        if (!$email || !$token) {
            return;
        }

        $verifyUrl = MODX_SITE_URL . 'verify-email/' . $token;

        // После ответа: по задержке не должно быть видно, есть ли аккаунт.
        AfterResponse::run(static fn () => Mail::to($email)
            ->subject(lang('auth.register_subject'))
            ->view('file:auth/chunks/email.verifyEmail', [
                'username' => $username,
                'email' => $email,
                'verifyUrl' => $verifyUrl,
            ])
            ->send());
    }

    public function getProcessorError($response)
    {
        $errors = [];
        $message = $response->getMessage();
        foreach ($response->getAllErrors() as $error) {
            if (strpos($error, ':') !== false) {
                [$key, $value] = explode(': ', $error, 2);
                $errors[$key] = trim($value);
                if (empty($message)) {
                    $message = trim($value);
                }
            }
        }

        return response()->error($message, $errors);
    }
}
