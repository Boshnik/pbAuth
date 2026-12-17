<?php
/**
 * Поставочные настройки pbAuth.
 *
 * Не редактировать: файл принадлежит компоненту и перезаписывается при
 * обновлении. Всё, что нужно изменить сайту, кладётся в `core/App/config/pbauth.php`
 * — образец в `docs/pbauth.config.example.php`.
 */

use Boshnik\PbAuth\Events\Dispatcher;

return [
    // Шаблоны-обёртки страниц. Раскладываются в App/elements/ при установке и
    // с тех пор принадлежат сайту, но путь до них сайт может и переназначить.
    'views' => [
        'auth' => 'file:auth/templates/auth',
        'profile' => 'file:auth/templates/profile',
    ],

    // Чанк формы, который подставляется в шаблон. null — не передавать
    // переменную `form` вовсе: шаблон сайта рисует форму сам.
    'forms' => [
        'login' => 'form.login',
        'register' => 'form.register',
        'forgot_password' => 'form.forgotPassword',
        'reset_password' => 'form.resetPassword',
        'change_password' => 'form.changePassword',
        'resend_verification' => 'form.resendVerification',
        'two_factor_challenge' => 'form.twoFactorChallenge',
        'email_login' => 'form.emailLogin',
        'email_login_code' => 'form.emailLoginCode',
        'email_login_link' => 'form.emailLoginLink',
        'two_factor' => 'form.twoFactor',
        'security' => 'form.security',
        'social_email' => 'form.socialEmail',
        'verify_email' => 'form.verifyEmail',
        'profile' => 'form.profile',
    ],

    // Правила валидации по действиям. `:user_id` и `:profile_id` подставляются
    // на лету — без них правило unique не смогло бы исключить самого себя.
    'rules' => [
        'login' => [
            'honeypot' => 'empty',
            'username' => 'required|string',
            // Без `min`: длину задаёт правило нового пароля, а здесь сверяется
            // уже существующий. У перенесённых и заведённых менеджером пароли
            // бывают короче восьми знаков, и с `min:8` такой человек не мог бы
            // ни войти, ни сменить пароль. То же у `old_password` ниже.
            'password' => 'required|string',
        ],
        'register' => [
            'honeypot' => 'empty|exclude',
            // `string` обязателен: без него min и max у логина из одних цифр
            // сравнивают величину, а не длину, и «2385672156» не проходит
            // max:30 как число два с лишним миллиарда.
            'username' => 'required|string|alpha_dash:ascii|min:3|max:30|unique:users',
            'email' => 'required|email|unique:user_attributes',
            'password' => 'required|string|min:8|confirmed',
        ],
        // Без exists: форма не должна отвечать по-разному на известный и
        // неизвестный адрес — иначе по ней можно перебирать почты.
        'forgot_password' => [
            'honeypot' => 'empty|exclude',
            'email' => 'required|email',
        ],
        'resend_verification' => [
            'honeypot' => 'empty|exclude',
            'email' => 'required|email',
        ],
        // Запрос входа из письма: тоже без exists.
        'email_login' => [
            'honeypot' => 'empty|exclude',
            'email' => 'required|email',
        ],
        // Код из письма: шесть цифр, пробелы и дефис контроллер уберёт сам.
        'email_login_code' => [
            'code' => 'required|string|max:16',
        ],
        // Кнопка «Войти» для ссылки, открытой в другом браузере.
        'email_login_confirm' => [
            'token' => 'required|string|max:64',
        ],
        // Кнопка «Подтвердить почту» на странице ссылки из письма.
        'verify_email_confirm' => [
            'token' => 'required|string|max:64',
        ],
        'reset_password' => [
            'honeypot' => 'empty|exclude',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ],
        'change_password' => [
            'old_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ],
        'two_factor_challenge' => [
            'code' => 'required|string|min:6|max:12',
        ],
        'two_factor_enable' => [
            'code' => 'required|string|min:6|max:6',
        ],
        // Выключение и перевыпуск кодов: текущий пароль или код из приложения
        // (резервный тоже). Оба необязательны правилом - что прислано и чего
        // не хватает, решает контроллер (Support\TwoFactorConfirm): у
        // заведённого соцсетью пароля нет, ему годится только код.
        'two_factor_disable' => [
            'password' => 'nullable|string',
            'code' => 'nullable|string|min:6|max:12',
        ],
        'social_email' => [
            'email' => 'required|email|unique:user_attributes',
        ],
        // Ключ доступа: подтверждение перед добавлением — как у выключения
        // второго фактора, пароль или код; что годится, решает контроллер.
        'passkey_confirm' => [
            'password' => 'nullable|string',
            'code' => 'nullable|string|min:6|max:12',
        ],
        // Ответ браузера base64url. Идентификатор ключа — до 1023 байт, то
        // есть до 1364 знаков; остальное — с запасом.
        'passkey_register' => [
            'name' => 'nullable|string|max:64',
            'id' => 'required|string|max:1400',
            'clientDataJSON' => 'required|string|max:8192',
            'attestationObject' => 'required|string|max:65536',
        ],
        'passkey_delete' => [
            'id' => 'required|integer',
        ],
        'passkey_rename' => [
            'id' => 'required|integer',
            'name' => 'required|string|max:64',
        ],
        'trusted_device_delete' => [
            'id' => 'required|integer',
        ],
        'account_delete' => [
            'password' => 'nullable|string',
            'code' => 'nullable|string|min:6|max:12',
            'confirm' => 'required',
        ],
        // Ответ браузера на вход ключом, base64url. `userHandle` обязателен:
        // ключ без логина обязан назвать своего пользователя.
        'passkey_login' => [
            'id' => 'required|string|max:1400',
            'clientDataJSON' => 'required|string|max:8192',
            'authenticatorData' => 'required|string|max:8192',
            'signature' => 'required|string|max:2048',
            'userHandle' => 'required|string|max:128',
        ],
        'profile' => [
            // Запрет ровно на пять знаков разметки, а не белый список.
            // Регистрация выше строже - там `alpha_dash:ascii`, - но правило
            // профиля применяется и к именам, завёденным не через pbAuth:
            // менеджером MODX, переносом, входом через соцсеть. Белый список
            // отрезал бы их владельцам возможность сохранить свой профиль
            // вообще, а кириллическое имя на русском сайте - обычное дело.
            //
            // Это второй рубеж, а не защита: XSS закрыт экранированием в
            // шаблонах, см. tests/templates-escaping.php. Здесь - чтобы имя не
            // ломало разметку там, где его напечатают без `|escape`: в чужом
            // шаблоне сайта, в письме, в окне менеджера.
            //
            // Шаблон без `|`, `:` и `,` намеренно: правило разбирается
            // explode('|'), затем explode(':', 2) и explode(',') - любой из
            // этих знаков внутри развалил бы его на куски.
            //
            // Кроме знаков разметки шаблон отсекает управляющие символы
            // (`\p{Cc}`: табуляция, перевод строки, NUL, DEL) и имя из одних
            // пробелов, включая неразрывный (`\p{Z}`). Флаг `u` - чтобы
            // классы понимали UTF-8, а не байты; `\z`, а не `$`: доллар
            // пропускает перевод строки в конце. `string` стоит до `max`:
            // иначе у имени из цифр max мерил бы величину, а не длину.
            // `max:100` - ширина колонки `modx_users.username`.
            //
            // Знак `@` не запрещён: у перенесённых пользователей логином бывает
            // их собственный адрес. Чужой адрес логином взять нельзя - это
            // проверяет ProfileController, правилом такое не выразить.
            'username' => 'required|regex:/^(?=.*[^\s\p{Z}])[^<>"\'&\p{Cc}]+\z/u|string|max:100|unique:users,username,:user_id',
            'email' => 'required|email|unique:user_attributes,email,:profile_id',
            'fullname' => 'nullable|string',
            'phone' => 'nullable|string',
            // `photo` правила не имеет намеренно, и это не упущение.
            //
            // Прежде оно было `nullable|string`, а форма возвращала текущий
            // путь скрытым полем - значит путь к аватару можно было просто
            // **прислать**: `fromArray()` писал в профиль что угодно, и оттуда
            // оно уезжало в `src` картинки, в том числе на чужие страницы и в
            // обработчик превью. Загрузка файла при этом перезаписывала
            // значение только когда файл действительно пришёл.
            //
            // Теперь путь ставит исключительно сервер - из `store()` или
            // пустым при удалении, - а форма присылает лишь намерение.
            // Валидатор собирает `$validated` обходом **правил**
            // (`Validator::validated()`), поэтому поле без правила в него не
            // попадает вовсе, и присланное `photo` не доезжает до профиля.
            'delete_photo' => 'nullable|boolean|exclude',
            'newphoto' => 'nullable|file|image|mimes:jpg,jpeg,png|max:2048|exclude',
        ],
    ],

    // Куда уводить после успешного действия.
    'redirects' => [
        'login' => '/',
        'logout' => '/',
        'reset_password' => '/',
        'verify_email' => '/',
        'account_deleted' => '/',
        'impersonate' => '/',
        // «Вернуться в админку» с плашки. Пусто — страница пользователя в
        // менеджере (`manager_url?a=security/user/update&id=…`); `{id}` в
        // своём адресе заменяется на id пользователя.
        'impersonate_stop' => '',
    ],

    // «Авторизоваться на сайте» из менеджера: кнопка в гриде пользователей и на
    // странице пользователя. Работает только для менеджеров с флагом sudo.
    'impersonate_enabled' => true,
    // Вкладка «Безопасность (pbAuth)» на странице пользователя в менеджере MODX
    // (сброс 2FA, выход везде, passkeys, соцсети, журнал входов; только sudo).
    'manager_security_panel' => true,
    // Сколько секунд действует вход менеджера под пользователем. Режим
    // кончается и раньше: выход из панели, выход с сайта, любой обычный вход
    // в этой сессии. Кончился — сессия сайта под пользователем закрывается на
    // следующем запросе. 0 — без срока.
    'impersonate_ttl' => 7200,

    // Один вход на учётную запись: новый вход закрывает предыдущий. Логин с
    // паролем иначе передают по кругу, и одна подписка обслуживает десятерых.
    // Менеджерская сессия и вход менеджера под пользователем не в счёт.
    'single_session' => false,

    // Письма владельцу аккаунта о событиях безопасности: что произошло, когда
    // и с какого IP, плюс ссылка на восстановление пароля. Сайт выключает
    // письма поштучно (`'social_linked' => false`) или все разом
    // (`'notifications' => false`). Смена почты сообщается на прежний адрес.
    'notifications' => [
        'password_changed' => true,
        'password_reset' => true,
        'two_factor_enabled' => true,
        'two_factor_disabled' => true,
        'backup_codes' => true,
        'social_linked' => true,
        'social_unlinked' => true,
        'email_changed' => true,
        'logout_everywhere' => true,
        'trusted_device_added' => true,
        'trusted_devices_forgotten' => true,
        'passkey_added' => true,
        'passkey_removed' => true,
    ],

    // Журнал входов: удачные входы всеми путями, неверный пароль и неверный
    // код второго фактора у существующего пользователя, вход менеджера под
    // пользователем, смена пароля. Последние записи пользователь видит на
    // странице «Безопасность» (`/profile/security`). Срок хранения в днях,
    // 0 — хранить вечно; старые строки удаляет изредка сам вход, без крона.
    'login_log_enabled' => true,
    'login_log_days' => 90,

    // «Выйти на всех устройствах»: кнопка на странице «Безопасность» и
    // проверка на каждом запросе вошедшего пользователя (+1 чтение строки
    // `pba_user_state`, общее с `single_session`). false убирает и то и другое.
    'logout_everywhere' => true,
    // Самостоятельное удаление аккаунта на странице «Безопасность» (GDPR / 152-ФЗ).
    // Выключено по умолчанию; требует подтверждения владельца и не допускает
    // удаления sudo-пользователей или в режиме имперсонации.
    'account_deletion_enabled' => false,
    // Смена пароля в профиле и сброс по ссылке закрывают остальные сессии,
    // текущая остаётся. Работает, только пока включён `logout_everywhere`.
    'logout_others_on_password_change' => true,

    // Разрешить ли `?redirect=` в форме входа. Значение всегда приводится к
    // пути внутри сайта, чтобы форма не превратилась в открытый редирект.
    'login_redirect_param' => 'redirect',

    // Группы, куда попадает новый пользователь.
    'user_groups' => [],

    // Каталог, куда складываются аватары. `:user_id` — id пользователя.
    // Сюда же скачивается фото провайдера при регистрации через соцсеть.
    // Заменённый и удалённый аватар стирается с диска, только если лежит в
    // этом каталоге этого пользователя; шаблон без `:user_id` (общий каталог)
    // не стирает ничего.
    'avatar_path' => 'assets/images/avatars/:user_id',

    // Сколько секунд живёт ссылка подтверждения почты (трое суток). Устаревшая
    // ведёт на страницу повторной отправки; повторная отправка выдаёт новую.
    'verify_email_ttl' => 259200,

    // Смена почты в профиле: новый адрес ждёт подтверждения ссылкой, ушедшей
    // на него. Срок ссылки (сутки) и сколько писем со ссылкой можно запросить
    // за час одному пользователю (0 — без ограничения).
    'email_change_ttl' => 86400,
    'email_change_limit' => 5,

    // Пределы частоты. Счётчики атомарные (RateLimiter PageBlocks), окно
    // отсчитывается от первой попытки. 0 — без ограничения.
    //
    // Не больше стольких регистраций с одного IP в час.
    'register_ip_limit' => 3,

    // Не больше стольких повторных отправок ссылки на один почтовый адрес в час
    // и стольких запросов с одного IP в час.
    'resend_verification_limit' => 3,
    'resend_verification_ip_limit' => 10,

    // То же для писем со ссылкой на восстановление пароля.
    'forgot_password_limit' => 3,
    'forgot_password_ip_limit' => 10,

    // Вход из письма: человек вводит почту и получает письмо со ссылкой и
    // шестизначным кодом, войти можно любым из двух. Письмо уходит только
    // тому, кто может войти паролем (активен, не заблокирован, почта у одного
    // аккаунта); ответ формы для любой почты одинаков. Второй фактор этот вход
    // не отменяет. false — адреса `/login/email…` отвечают 404, ссылки на
    // форме входа нет, таблица `pba_email_logins` не читается.
    'email_login_enabled' => false,
    // Сколько секунд живут ссылка и код. Запрос одноразовый: сработала ссылка
    // — мёртв код, и наоборот; новый запрос гасит прежние.
    'email_login_ttl' => 900,
    // Писем на один адрес в час и запросов с одного IP в час.
    'email_login_limit' => 3,
    'email_login_ip_limit' => 10,
    // Неверных кодов на один запрос: на последнем запрос гасится целиком,
    // вместе со ссылкой. Код принимается только в браузере, который запросил
    // вход. 0 — без предела (не надо).
    'email_login_attempts' => 5,

    // Ключи доступа (passkeys, WebAuthn): вход без пароля отпечатком, лицом
    // или PIN-кодом устройства. Ключи добавляются на странице «Безопасность»,
    // вход — отдельной кнопкой на форме входа, логин вводить не надо. Ключ
    // обязан проверить человека на устройстве (биометрия или PIN), поэтому
    // кода второго фактора вход по ключу не спрашивает (`passkey_two_factor`).
    // Аттестация не запрашивается и не проверяется. Ключи не зависят от
    // пароля: смена, сброс и «выйти на всех устройствах» их не удаляют.
    // false — адреса `/login/passkey…` и `/profile/passkeys…` отвечают 404,
    // кнопки и раздела нет, таблица `pba_passkeys` не читается.
    'passkeys_enabled' => false,
    // Ключей у одного пользователя.
    'passkey_limit' => 10,
    // Домен, к которому браузер привязывает ключ (rpId). Пусто — хост
    // запроса. Ключ работает на этом домене и его поддоменах и больше нигде:
    // ключи тестового стенда на боевом сайте не входят, и наоборот. Задайте,
    // если сайт живёт на нескольких поддоменах одного домена.
    'passkey_rp_id' => '',
    // Имя сайта в диалоге браузера. Пусто — `site_name` MODX.
    'passkey_rp_name' => '',
    // Адреса страниц, с которых принимается ответ браузера, вида
    // `https://example.com` (список или строка через запятую). Пусто —
    // `https://<хост запроса>`. Не https принимается только для localhost.
    'passkey_origins' => [],
    // Секунд на диалог браузера; столько же живёт одноразовый challenge.
    // От 30 до 600.
    'passkey_timeout' => 300,
    // Спрашивать ли после входа по ключу код второго фактора, если он у
    // человека включён. Доверенные устройства при этом работают как обычно.
    'passkey_two_factor' => false,
    // Человек без пароля (заведён соцсетью) и без второго фактора
    // подтвердить себя при добавлении ключа нечем, поэтому ему нужен свежий
    // вход: не раньше стольких секунд назад.
    'passkey_fresh_login' => 600,

    // Попыток входа с одного IP — удачных и нет — за `login_ip_window` секунд.
    // Перебор паролей по разным аккаунтам блокировка MODX не видит: она
    // считает промахи на аккаунт.
    'login_ip_limit' => 20,
    'login_ip_window' => 300,

    // Проверка нового пароля по базе утечек Pwned Passwords: регистрация,
    // сброс и смена пароля отвергают пароль, который там встречается. Наружу
    // уходят только первые 5 знаков SHA-1 пароля (диапазонный запрос), сам
    // пароль и полный хеш — никуда. Сервис не ответил — пароль принимается, а
    // следующие пять минут проверка пропускается без похода наружу. Пароли,
    // которые pbAuth придумывает сам (вход соцсетью), не проверяются.
    'password_leak_check' => false,
    // С какого числа вхождений в базе пароль считается слитым.
    'password_leak_threshold' => 1,
    // Секунд на соединение и на весь ответ (1–10): дольше человек не ждёт.
    'password_leak_timeout' => 2,
    // Адрес диапазонного API; к нему дописываются 5 знаков хеша. Своё
    // зеркало должно отвечать в том же формате (`ХВОСТ:ЧИСЛО` построчно).
    'password_leak_endpoint' => 'https://api.pwnedpasswords.com/range/',
    // То же для уже заданного пароля — после удачного входа паролем, один раз
    // на пароль (в `pba_user_state` отпечаток хеша и результат). Слитый —
    // предупреждение на страницах «Безопасность» и смены пароля; вход не
    // блокируется, писем нет. Работает только вместе с `password_leak_check`.
    'password_leak_check_on_login' => false,

    // Предел неудачных попыток подтверждения текущим паролем в профиле
    // (смена пароля, отключение 2FA, перевыпуск кодов, добавление passkey).
    // 0 — без ограничения.
    'confirm_password_attempts' => 10,
    'confirm_password_lockout' => 900,

    // Двухфакторная проверка. Выключатель убирает раздел из профиля и снимает
    // требование кода при входе — уже подключённые секреты при этом сохраняются.
    'two_factor_enabled' => true,
    // Сколько соседних интервалов по 30 секунд принимать, кроме текущего:
    // часы на телефоне и на сервере всегда немного расходятся.
    'two_factor_window' => 1,
    // Сколько секунд между вводом пароля и вводом кода.
    'two_factor_challenge_ttl' => 300,
    // Неверных кодов на пользователя, после которых ввод закрывается на
    // `two_factor_lockout` секунд, а ожидание сбрасывается. Считается по
    // аккаунту, а не по сессии. 0 — без предела.
    'two_factor_attempts' => 5,
    // На сколько секунд закрывать ввод кода после `two_factor_attempts` промахов.
    'two_factor_lockout' => 900,
    // Сколько резервных кодов выдавать.
    'two_factor_backup_codes' => 8,
    // Чьё имя показывает приложение-аутентификатор. Пусто — название сайта.
    'two_factor_issuer' => '',
    // QR-код ссылки `otpauth://` на странице подключения. Рисуется сервером
    // прямо в HTML страницы (Support\QrCode), без запросов наружу; ссылка и
    // ключ текстом остаются запасным путём. false — только они.
    'two_factor_qr' => true,
    // Пикселей на модуль QR-кода, целое; меньше 3 не бывает. Сторона картинки
    // = (модули + 8 тихой зоны) × это число: ссылка обычной длины даёт 41
    // модуль, то есть 245 px при 5.
    'two_factor_qr_module' => 5,
    // Группы пользователей MODX, которым второй фактор обязателен. Вошедший
    // из такой группы без включённого фактора видит только страницу
    // подключения (плюс выход), выключить фактор не может. Пусто — выключено
    // и ничего не стоит. Решение запоминается в сессии; состав групп,
    // изменившийся посреди сессии, подхватывается при следующем входе.
    // Менеджер, вошедший под пользователем, под требование не попадает.
    'two_factor_required_groups' => [],
    // «Не спрашивать код на этом устройстве N дней» — флажок на шаге кода.
    // Браузер получает cookie со случайным токеном, в `pba_trusted_devices`
    // — его хеш. Резервный код доверия не даёт. Все устройства забываются
    // при выключении и включении второго фактора, смене и сбросе пароля,
    // «выйти на всех устройствах» и кнопкой на странице «Безопасность».
    // 0 — выключено: флажка нет, cookie не читается.
    'two_factor_trust_days' => 30,
    // Не больше стольких устройств на пользователя; лишнее — самое старое.
    'two_factor_trust_limit' => 10,
    // Разрешить доверие устройству группам из `two_factor_required_groups`.
    'two_factor_trust_for_required' => true,
    // Имя cookie доверенного устройства (латиница, цифры, `_` и `-`).
    'two_factor_trust_cookie' => 'pbauth_trusted_device',

    // Вход через сторонние службы. Доступы задаются по провайдерам; провайдер
    // без доступов просто не показывается.
    'social' => [
        'enabled' => true,
        // Спрашивать почту, если провайдер её не дал (Telegram не даёт никогда).
        // false — заводить аккаунт вовсе без почты.
        'require_email' => true,
        'providers' => [
            'google' => ['client_id' => '', 'client_secret' => ''],
            'yandex' => ['client_id' => '', 'client_secret' => ''],
            'mailru' => ['client_id' => '', 'client_secret' => ''],
            'github' => ['client_id' => '', 'client_secret' => ''],
            // Facebook не сообщает, проверял ли он адрес, поэтому почта от
            // него неподтверждённая, пока сайт не решит иначе `trust_email`.
            'facebook' => ['client_id' => '', 'client_secret' => '', 'trust_email' => false],
            'telegram' => ['bot_name' => '', 'bot_token' => ''],
            // VK ID (OAuth 2.1 + PKCE): достаточно client_id; почта по умолчанию
            // считается неподтверждённой (trust_email => false).
            'vkid' => ['client_id' => '', 'trust_email' => false],
            // Sign in with Apple (OIDC + ES256 client_secret + RS256 JWKS).
            // `private_key` — содержимое ключа `.p8` (PEM) либо путь к файлу `.p8`.
            'apple' => ['client_id' => '', 'team_id' => '', 'key_id' => '', 'private_key' => ''],
        ],
        // Свои драйверы: 'ключ' => Класс::class
        'drivers' => [],
    ],

    // Подмена контроллера: класс сайта наследует поставочный и переопределяет
    // нужные методы, а роуты компонента начинают вести в него.
    'controllers' => [
        'auth' => \Boshnik\PbAuth\Http\Controllers\Auth\AuthController::class,
        'login' => \Boshnik\PbAuth\Http\Controllers\Auth\LoginController::class,
        'register' => \Boshnik\PbAuth\Http\Controllers\Auth\RegisterController::class,
        'profile' => \Boshnik\PbAuth\Http\Controllers\Auth\ProfileController::class,
        'forgot_password' => \Boshnik\PbAuth\Http\Controllers\Auth\ForgotPasswordController::class,
        'reset_password' => \Boshnik\PbAuth\Http\Controllers\Auth\ResetPasswordController::class,
        'change_password' => \Boshnik\PbAuth\Http\Controllers\Auth\ChangePasswordController::class,
        'resend_verification' => \Boshnik\PbAuth\Http\Controllers\Auth\ResendVerificationController::class,
        'two_factor' => \Boshnik\PbAuth\Http\Controllers\Auth\TwoFactorController::class,
        'social' => \Boshnik\PbAuth\Http\Controllers\Auth\SocialController::class,
        'impersonate' => \Boshnik\PbAuth\Http\Controllers\Auth\ImpersonateController::class,
        'security' => \Boshnik\PbAuth\Http\Controllers\Auth\SecurityController::class,
        'email_login' => \Boshnik\PbAuth\Http\Controllers\Auth\EmailLoginController::class,
        'passkey' => \Boshnik\PbAuth\Http\Controllers\Auth\PasskeyController::class,
        'manager_security' => \Boshnik\PbAuth\Http\Controllers\Mgr\SecurityController::class,
    ],

    // Слушатели событий. Ключи — константы Dispatcher.
    'listeners' => [
        Dispatcher::USER_SAVING => [],
        Dispatcher::AFTER_REGISTER => [],
        Dispatcher::AFTER_LOGIN => [],
        Dispatcher::AFTER_LOGOUT => [],
        Dispatcher::AFTER_PROFILE_UPDATE => [],
        Dispatcher::AFTER_EMAIL_CHANGE => [],
        Dispatcher::AFTER_VERIFY_EMAIL => [],
        Dispatcher::AFTER_RESET_PASSWORD => [],
        Dispatcher::AFTER_CHANGE_PASSWORD => [],
        Dispatcher::AFTER_RESEND_VERIFICATION => [],
        Dispatcher::TWO_FACTOR_ENABLED => [],
        Dispatcher::TWO_FACTOR_DISABLED => [],
        Dispatcher::SOCIAL_LINKED => [],
        Dispatcher::SOCIAL_UNLINKED => [],
        Dispatcher::AFTER_IMPERSONATE => [],
        Dispatcher::IMPERSONATE_STOPPED => [],
        Dispatcher::LOGOUT_EVERYWHERE => [],
        Dispatcher::TRUSTED_DEVICE_ADDED => [],
        Dispatcher::TRUSTED_DEVICES_FORGOTTEN => [],
        Dispatcher::PASSKEY_ADDED => [],
        Dispatcher::PASSKEY_REMOVED => [],
        Dispatcher::BEFORE_ACCOUNT_DELETE => [],
        Dispatcher::AFTER_ACCOUNT_DELETE => [],
    ],
];
