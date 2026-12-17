<?php
/**
 * Настройки pbAuth для этого сайта.
 *
 * Установщик кладёт эту заготовку в core/App/config/pbauth.php, если её там ещё
 * нет. Дальше файл принадлежит сайту: pbAuth его только читает, обновление
 * компонента его не трогает.
 *
 * Раскомментируйте то, что нужно изменить. Всё остальное берётся из
 * core/components/pbauth/config/defaults.php — там же смотрите поставочные
 * значения. Пустая секция ничего не меняет.
 */

use Boshnik\PbAuth\Events\Dispatcher;

return [
    // Свои шаблоны-обёртки вместо поставочных.
    'views' => [
        // 'profile' => 'file:templates/profile',
    ],

    // Чанк формы для страницы. null — не передавать `form` вовсе, если шаблон
    // сайта рисует форму сам.
    'forms' => [
        // 'profile' => null,
    ],

    // Поля и правила. Словарь сливается по ключам: неизвестное поле
    // добавляется, известное заменяется, null — убирает поставочное.
    'rules' => [
        // 'register' => [
        //     'phone' => 'nullable|string|unique:user_attributes',
        // ],
        // 'profile' => [
        //     'phone'    => 'required|string',
        //     'country'  => 'required|integer',
        //     'telegram' => 'nullable|string',
        //     'fullname' => null,
        // ],
    ],

    // Куда уводить после успешного действия.
    'redirects' => [
        // 'login' => '/profile',
        // «Вернуться в админку» с плашки; пусто — страница пользователя в
        // менеджере, {id} — id пользователя.
        // 'impersonate_stop' => '',
    ],

    // Группы, в которые попадает новый пользователь.
    'user_groups' => [
        // 'Users',
    ],

    // Сколько секунд живёт ссылка подтверждения почты.
    // 'verify_email_ttl' => 259200,

    // Смена почты в профиле: срок ссылки на новый адрес и сколько таких писем
    // одному пользователю в час (0 — без ограничения).
    // 'email_change_ttl'   => 86400,
    // 'email_change_limit' => 5,

    // Пределы частоты, 0 — без ограничения. Окно — час, у входа — login_ip_window.
    // 'register_ip_limit'            => 3,   // регистраций с одного IP
    // 'resend_verification_limit'    => 3,   // писем подтверждения на адрес
    // 'resend_verification_ip_limit' => 10,  // запросов повторной отправки с IP
    // 'forgot_password_limit'        => 3,   // писем сброса на адрес
    // 'forgot_password_ip_limit'     => 10,  // запросов сброса с IP
    // 'login_ip_limit'               => 20,  // попыток входа с IP
    // 'login_ip_window'              => 300, // секунд

    // Вход из письма: ссылка и шестизначный код без пароля. Письмо — только
    // тому, кто может войти паролем; второй фактор этот вход не отменяет.
    // 'email_login_enabled'  => false,
    // 'email_login_ttl'      => 900, // секунд живут ссылка и код
    // 'email_login_limit'    => 3,   // писем на адрес в час
    // 'email_login_ip_limit' => 10,  // запросов с IP в час
    // 'email_login_attempts' => 5,   // неверных кодов на запрос, потом гасится

    // Новый пароль не из утечек (Pwned Passwords). Наружу уходят только первые
    // 5 знаков SHA-1 пароля; сервис не ответил — пароль принимается.
    // 'password_leak_check'     => false,
    // 'password_leak_threshold' => 1,  // с какого числа вхождений слит
    // 'password_leak_timeout'   => 2,  // секунд на соединение и ответ
    // 'password_leak_endpoint'  => 'https://api.pwnedpasswords.com/range/',
    // Уже заданный пароль — при входе паролем, один раз на пароль; слитый
    // видно на страницах «Безопасность» и смены пароля, вход не блокируется.
    // 'password_leak_check_on_login' => false,

    // Ключи доступа (WebAuthn): вход отпечатком, лицом или ПИН-кодом устройства.
    // Ключ привязан к домену: ключи стенда на боевом не работают.
    // 'passkeys_enabled'    => false,
    // 'passkey_limit'       => 10,  // ключей на пользователя
    // 'passkey_rp_id'       => '',  // домен ключа; пусто — домен запроса
    // 'passkey_rp_name'     => '',  // имя в окне браузера; пусто — site_name
    // 'passkey_origins'     => [],  // разрешённые источники; пусто — https://домен
    // 'passkey_timeout'     => 300, // секунд на ответ браузера (30–600)
    // 'passkey_fresh_login' => 600, // без пароля и 2FA добавить ключ можно столько секунд после входа
    // 'passkey_two_factor'  => false, // спрашивать код 2FA после входа ключом

    // Письма владельцу о событиях безопасности; по умолчанию все включены.
    // false вместо словаря выключает все разом.
    'notifications' => [
        // 'password_changed'    => true, // пароль сменён в профиле
        // 'password_reset'      => true, // пароль сброшен по ссылке
        // 'two_factor_enabled'  => true,
        // 'two_factor_disabled' => true,
        // 'backup_codes'        => true, // перевыпущены резервные коды
        // 'social_linked'       => true,
        // 'social_unlinked'     => true,
        // 'email_changed'       => true, // уходит на прежний адрес
        // 'logout_everywhere'   => true, // нажата «Выйти на всех устройствах»
        // 'trusted_device_added'      => true, // устройство добавлено в доверенные
        // 'trusted_devices_forgotten' => true, // доверенные устройства забыты
        // 'passkey_added'             => true, // добавлен ключ доступа
        // 'passkey_removed'           => true, // удалён ключ доступа
    ],

    // Журнал входов и страница «Безопасность». Срок в днях, 0 — вечно.
    // 'login_log_enabled' => true,
    // 'login_log_days'    => 90,

    // «Выйти на всех устройствах» и закрытие остальных сеансов при смене пароля.
    // 'logout_everywhere'                => true,
    // 'logout_others_on_password_change' => true,

    // Сколько секунд действует вход менеджера под пользователем; кончился —
    // сессия сайта под пользователем закрывается. 0 — без срока.
    // 'impersonate_ttl' => 7200,

    // Второй фактор: QR-код ссылки на странице подключения (рисуется сервером
    // в самой странице; ссылка и ключ текстом остаются).
    // 'two_factor_qr' => true,
    // Пикселей на модуль QR-кода (целое, не меньше 3).
    // 'two_factor_qr_module' => 5,

    // Группы, которым второй фактор обязателен: без него — только страница
    // подключения, выключить нельзя. Пусто — выключено.
    // 'two_factor_required_groups' => ['Administrator', 'Managers'],

    // «Не спрашивать код на этом устройстве N дней» на шаге кода; 0 — выключено.
    // Лимит устройств на пользователя (лишнее — самое старое), доверие
    // обязательным группам и имя cookie.
    // 'two_factor_trust_days'         => 30,
    // 'two_factor_trust_limit'        => 10,
    // 'two_factor_trust_for_required' => true,
    // 'two_factor_trust_cookie'       => 'pbauth_trusted_device',

    // Предел неудачных попыток подтверждения текущим паролем в профиле
    // (смена пароля, отключение 2FA, перевыпуск кодов, добавление passkey).
    // 'confirm_password_attempts' => 10,
    // 'confirm_password_lockout'  => 900,

    // Вкладка «Безопасность (pbAuth)» в менеджере MODX (только sudo).
    // 'manager_security_panel' => true,

    // Самостоятельное удаление аккаунта на странице «Безопасность» (выключено
    // по умолчанию). Слушатель Dispatcher::BEFORE_ACCOUNT_DELETE может вернуть
    // false или строку с причиной, чтобы запретить удаление.
    // 'account_deletion_enabled' => false,
    // 'redirects' => ['account_deleted' => '/'],

    // Подмена контроллера: класс сайта наследует поставочный и переопределяет
    // нужные методы. Роуты компонента начинают вести в него сами.
    'controllers' => [
        // 'register' => \PageBlocks\App\Http\Controllers\Auth\RegisterController::class,
    ],

    // Вход через соцсети. Провайдер без доступов просто не показывается.
    // Адрес возврата у провайдера: https://ваш-сайт/auth/<провайдер>/callback
    'social' => [
        // 'providers' => [
        //     'google'   => ['client_id' => '', 'client_secret' => ''],
        //     'yandex'   => ['client_id' => '', 'client_secret' => ''],
        //     // Facebook не сообщает, проверял ли он почту; true — доверять ей.
        //     'facebook' => ['client_id' => '', 'client_secret' => '', 'trust_email' => false],
        //     'telegram' => ['bot_name' => '', 'bot_token' => ''],
        //     // VK ID (OAuth 2.1 + PKCE): достаточно client_id.
        //     'vkid'     => ['client_id' => '', 'trust_email' => false],
        //     // Sign in with Apple: client_id (Services ID), team_id, key_id и PEM (или путь к .p8).
        //     'apple'    => ['client_id' => '', 'team_id' => '', 'key_id' => '', 'private_key' => ''],
        // ],
    ],

    // Слушатель — класс с методом handle(array $params, string $event) либо
    // любой callable. Исключение в слушателе логируется и не роняет действие.
    'listeners' => [
        // Вызывается до save() и при регистрации, и при правке профиля.
        // $params: user, profile, validated, action ('register' | 'profile').
        // Сюда сайт кладёт поля, которых нет среди колонок modUserProfile.
        // Dispatcher::USER_SAVING => [
        //     \PageBlocks\App\Events\Auth\StoreExtendedFields::class,
        // ],
        // Dispatcher::AFTER_REGISTER => [],
        // Dispatcher::AFTER_LOGIN => [],
        // Dispatcher::AFTER_PROFILE_UPDATE => [],
    ],
];
