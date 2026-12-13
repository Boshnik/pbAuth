<?php

return [
    // Controllers
    'forgot_password_success' => 'Якщо адресу зареєстровано та підтверджено, ми надіслали посилання для зміни пароля. Перевірте пошту та теку «Спам».',
    'update_profile_success' => 'Профіль успішно оновлено.',
    'register_error' => 'Не вдалося зареєструвати користувача.',
    'register_success' => 'Перевірте електронну пошту для підтвердження реєстрації.',
    'invalid_token' => 'Недійсний токен',
    'old_password_error' => 'Старий пароль невірний',
    'change_password_success' => 'Пароль успішно змінено',
    'recaptcha_failed' => 'Помилка перевірки reCAPTCHA. Спробуйте ще раз.',
    'register_ip_error' => 'З вашої IP-адреси занадто багато реєстрацій. Спробуйте пізніше.',

    // Title
    'reset_password_title' => 'Скидання пароля',
    'register_title' => 'Реєстрація',
    'profile_title' => 'Профіль',
    'login_title' => 'Вхід',
    'forgot_password_title' => 'Забули пароль',
    'change_password_title' => 'Змінити пароль',

    // Emails
    'register_subject' => 'Підтвердіть обліковий запис',
    'reset_password_subject' => 'Скидання пароля',

    // Form
    'forgot_password' => 'Забули пароль?',
    'remember' => 'Запам\'ятати мене',
    'log_in' => 'Увійти',
    'sign_up' => 'Зареєструватися',
    'signup_prompt' => 'Немає облікового запису?',
    'login_prompt' => 'Вже є обліковий запис?',
    'return_ro' => 'Або поверніться до',
    'delete_photo' => 'Видалити фото',

    'field_login' => 'Логін або Email',
    'field_username' => 'Ім\'я',
    'username_forbidden_chars' => 'Ім\'я не може бути порожнім і не може містити знаки < > " \' & та керівні символи',
    'field_fullname' => 'Повне ім\'я',
    'field_password' => 'Пароль',
    'field_new_password' => 'Новий пароль',
    'field_current_password' => 'Поточний пароль',
    'field_confirm_password' => 'Підтвердіть пароль',
    'field_email' => 'Email',
    'field_phone' => 'Телефон',

    // form login
    'form_login_title' => 'Увійти в обліковий запис',
    'form_login_subtitle' => 'Введіть логін або email та пароль',
    'form_login_submit' => 'Увійти',
    // form register
    'form_register_title' => 'Створити обліковий запис',
    'form_register_subtitle' => 'Введіть дані для реєстрації',
    'form_register_submit' => 'Створити обліковий запис',
    // form reset password
    'form_reset_password_title' => 'Скидання пароля',
    'form_reset_password_subtitle' => 'Введіть новий пароль',
    'form_reset_password_submit' => 'Скинути пароль',
    // form forgot password
    'form_forgot_password_title' => 'Відновлення пароля',
    'form_forgot_password_subtitle' => 'Введіть email для отримання посилання',
    'form_forgot_password_submit' => 'Надіслати посилання',
    // form confirm password
    // form change password
    'form_change_password_title' => 'Оновити пароль',
    'form_change_password_subtitle' => 'Використовуйте надійний пароль',
    'form_change_password_submit' => 'Зберегти',
    // form profile
    'form_profile_title' => 'Профіль',
    'form_profile_submit' => 'Зберегти',

    // impersonate
    'impersonate_no_manager' => 'Потрібен вхід до панелі керування',
    'impersonate_denied' => 'Недостатньо прав',
    'impersonate_not_found' => 'Користувача не знайдено',
    'impersonate_blocked' => 'Користувача заблоковано',
    'impersonate_banner' => 'Ви увійшли як :username (id :id)',
    'impersonate_stop' => 'Повернутися в адмінку',
    'impersonate_inactive' => 'Вхід під користувачем з панелі керування не діє',

    // resend verification
    'resend_verification_title' => 'Повторне надсилання посилання',
    'resend_verification_success' => 'Якщо адресу зареєстровано і ще не підтверджено, ми надіслали посилання повторно. Перевірте пошту та теку «Спам».',
    'resend_verification_limit_error' => 'Забагато спроб. Спробуйте за годину.',
    'form_resend_verification_title' => 'Посилання для підтвердження',
    'form_resend_verification_subtitle' => 'Лист не надійшов або загубився? Вкажіть адресу, і ми надішлемо посилання знову.',
    'form_resend_verification_submit' => 'Надіслати посилання',
    'resend_prompt' => 'Не надійшов лист із підтвердженням?',
    'resend_link' => 'Надіслати знову',
    'forgot_password_limit_error' => 'Забагато спроб. Спробуйте за годину.',

    // two factor
    'two_factor_title' => 'Підтвердження входу',
    'two_factor_settings_title' => 'Підтвердження входу',
    'field_code' => 'Код із застосунку',
    'form_two_factor_title' => 'Лишився один крок',
    'form_two_factor_subtitle' => 'Відкрийте застосунок-автентифікатор і введіть код, який він показує.',
    'form_two_factor_submit' => 'Підтвердити',
    'two_factor_backup_hint' => 'Загубили телефон? Введіть замість коду один із резервних.',
    'two_factor_invalid' => 'Код не підійшов. Перевірте час на телефоні та введіть наступний.',
    'two_factor_expired' => 'Час очікування вичерпано. Увійдіть знову.',
    'two_factor_too_many' => 'Забагато невірних кодів. Увійдіть знову.',
    'two_factor_setup_expired' => 'Час на підключення вичерпано. Оновіть сторінку та почніть знову.',
    'two_factor_already_enabled' => 'Підтвердження входу вже увімкнено.',
    'two_factor_not_enabled' => 'Підтвердження входу вимкнено.',
    'two_factor_is_on' => 'Підтвердження входу увімкнено.',
    'two_factor_enabled_success' => 'Підтвердження входу увімкнено. Збережіть резервні коди.',
    'two_factor_disabled_success' => 'Підтвердження входу вимкнено.',
    'two_factor_codes_regenerated' => 'Випущено нові резервні коди. Старі більше не працюють.',
    'two_factor_codes_title' => 'Резервні коди',
    'two_factor_codes_warning' => 'Збережіть їх у надійному місці. Кожен спрацьовує один раз, і показуються вони лише зараз — втративши і телефон, і коди, ви втратите доступ до акаунта.',
    'two_factor_codes_left' => 'Залишилось резервних кодів',
    'two_factor_setup_intro' => 'Окрім пароля під час входу запитуватиметься код із вашого телефона. Навіть викраденого пароля буде замало, щоб увійти.',
    'two_factor_step_app' => 'Установіть застосунок-автентифікатор — Google Authenticator, 1Password, Authy або будь-який інший.',
    'two_factor_step_secret' => 'Додайте до нього акаунт: з телефона натисніть на посилання, з комп’ютера введіть ключ вручну.',
    'two_factor_step_code' => 'Введіть код, який показав застосунок, — так ми переконаємось, що все працює.',
    'two_factor_open_app' => 'Відкрити в застосунку',
    'two_factor_enable_submit' => 'Увімкнути',
    'two_factor_disable_title' => 'Вимкнути',
    'two_factor_disable_hint' => 'Код під час входу більше не запитуватиметься.',
    'two_factor_disable_submit' => 'Вимкнути',
    'two_factor_regenerate_title' => 'Випустити нові резервні коди',
    'two_factor_regenerate_hint' => 'Старі коди перестануть працювати одразу.',
    'two_factor_regenerate_submit' => 'Випустити',
    'field_two_factor_code' => 'Код із застосунку або резервний код',
    'two_factor_confirm_hint' => 'Підтвердьте поточним паролем або кодом із застосунку — підійде й резервний код.',
    'two_factor_confirm_hint_code' => 'Підтвердьте кодом із застосунку або резервним кодом.',
    'two_factor_confirm_required' => 'Введіть поточний пароль або код із застосунку.',
    'two_factor_code_required' => 'Введіть код із застосунку або резервний код.',
    'two_factor_confirm_too_many' => 'Забагато невірних кодів. Спробуйте пізніше.',
    'two_factor_link' => 'Підтвердження входу',

    // social
    'social_or' => 'або увійдіть через',
    'social_google' => 'Google',
    'social_yandex' => 'Яндекс',
    'social_mailru' => 'Mail.ru',
    'social_github' => 'GitHub',
    'social_facebook' => 'Facebook',
    'social_telegram' => 'Telegram',
    'social_state_error' => 'Вхід не завершився. Спробуйте ще раз.',
    'social_failed' => 'Служба не підтвердила вашу особу. Спробуйте ще раз.',
    'social_taken' => 'Цей акаунт уже прив’язано до іншого користувача.',
    'social_email_unverified' => 'Акаунт із такою адресою вже є, а служба не підтверджує, що адреса ваша. Увійдіть паролем і прив’яжіть мережу в профілі.',
    'social_linked' => 'Мережу прив’язано.',
    'social_unlinked' => 'Мережу відв’язано.',
    'social_not_linked' => 'Цю мережу не прив’язано.',
    'social_last_account' => 'Це ваш єдиний спосіб входу. Спершу задайте пароль — через відновлення доступу.',
    'social_expired' => 'Час вичерпано. Почніть знову.',
    'social_confirm_email' => 'Майже готово: підтвердіть адресу за посиланням із листа.',
    'social_email_title' => 'Ще один крок',
    'form_social_email_title' => 'Ваша пошта',
    'form_social_email_subtitle' => 'Служба не передала адресу. Вона потрібна, щоб ви могли відновити доступ і отримувати листи.',
    'form_social_email_submit' => 'Продовжити',
    'social_accounts_title' => 'Прив’язані мережі',
    'social_link' => 'Прив’язати',
    'social_unlink' => 'Відв’язати',

    // account
    'account_blocked' => 'Обліковий запис заблоковано.',
    'account_inactive' => 'Обліковий запис не активовано.',

    // single session
    'session_taken_over' => 'Вас вийшло з акаунта: під цим логіном увійшли з іншого пристрою.',

    // вход: один ответ на неизвестный логин и неверный пароль
    'login_invalid' => 'Неправильний логін або пароль.',

    // вход: предел попыток с одного адреса
    'login_rate_limited' => 'Забагато спроб входу. Зачекайте кілька хвилин і спробуйте знову.',

    // профиль: логин
    'username_is_others_email' => 'Цей логін збігається з адресою пошти іншого користувача. Виберіть інший.',

    // подтверждение почты: срок ссылки
    'verify_email_expired' => 'Посилання для підтвердження застаріло. Вкажіть адресу пошти, і ми надішлемо нове.',

    // смена почты с подтверждением
    'email_taken' => 'Ця пошта вже вказана в іншому акаунті.',
    'email_change_sent' => 'Профіль збережено. Ми надіслали лист на :email — пошта зміниться, коли ви перейдете за посиланням із нього.',
    'email_change_pending' => 'Очікує підтвердження: :email. Доки не перейдете за посиланням із листа, залишається попередня пошта.',
    'email_change_cancel' => 'Скасувати зміну пошти',
    'email_change_cancelled' => 'Зміну пошти скасовано.',
    'email_change_done' => 'Пошту змінено: :email.',
    'email_change_expired' => 'Посилання для зміни пошти застаріло. Вкажіть нову адресу в профілі ще раз.',
    'email_change_invalid' => 'Посилання для зміни пошти недійсне: його вже використали, замінили новим або воно від іншого акаунта.',
    'email_change_rate_limited' => 'Забагато запитів на зміну пошти. Спробуйте пізніше.',
    'email_change_subject' => 'Підтвердьте нову адресу пошти',
    'email_change_notice_subject' => 'Запитано зміну пошти акаунта',
    'email_greeting' => 'Вітаємо, :username!',
    'email_verify_text' => 'Будь ласка, підтвердьте свою електронну адресу, перейшовши за посиланням:',
    'email_verify_ignore' => 'Якщо ви не реєструвалися на нашому сайті, просто проігноруйте цей лист.',
    'email_reset_text' => 'Щоб скинути пароль, перейдіть за посиланням:',
    'email_reset_ttl' => 'Посилання дійсне протягом 1 години.',
    'email_reset_ignore' => 'Якщо ви не надсилали запит на скидання пароля, просто проігноруйте цей лист.',
    'email_change_confirm_text' => 'У профілі на нашому сайті вказано нову адресу пошти: :email. Щоб вона замінила попередню, перейдіть за посиланням:',
    'email_change_confirm_ignore' => 'Посилання діє добу і відкривається в браузері, де ви увійшли в акаунт. Якщо адресу змінювали не ви, просто проігноруйте цей лист.',
    'email_change_notice_text' => 'У вашому профілі запитано зміну пошти на :email. На нову адресу надіслано лист із посиланням; доки за ним не перейдуть, поштою акаунта залишається ця адреса.',
    'email_change_notice_action' => 'Якщо це були не ви, увійдіть в акаунт, скасуйте зміну в профілі та змініть пароль:',

    // письма о событиях безопасности
    'security_subject_password_changed' => 'Пароль акаунта змінено',
    'security_text_password_changed' => 'Пароль вашого акаунта змінено в профілі.',
    'security_subject_password_reset' => 'Пароль акаунта скинуто',
    'security_text_password_reset' => 'Пароль вашого акаунта задано заново за посиланням з листа для відновлення.',
    'security_subject_two_factor_enabled' => 'Увімкнено підтвердження входу',
    'security_text_two_factor_enabled' => 'Для вашого акаунта увімкнено підтвердження входу кодом із застосунку.',
    'security_subject_two_factor_disabled' => 'Вимкнено підтвердження входу',
    'security_text_two_factor_disabled' => 'Для вашого акаунта вимкнено підтвердження входу кодом із застосунку. Тепер увійти можна лише паролем.',
    'security_subject_backup_codes' => 'Випущено нові резервні коди',
    'security_text_backup_codes' => 'Для вашого акаунта випущено нові резервні коди підтвердження входу. Попередні більше не діють.',
    'security_subject_social_linked' => 'До акаунта прив\'язано соцмережу',
    'security_text_social_linked' => 'До вашого акаунта прив\'язано вхід через :provider. Тепер увійти можна і через цю службу.',
    'security_subject_social_unlinked' => 'Від акаунта відв\'язано соцмережу',
    'security_text_social_unlinked' => 'Від вашого акаунта відв\'язано вхід через :provider.',
    'security_subject_email_changed' => 'Пошту акаунта змінено',
    'security_text_email_changed' => 'Пошту вашого акаунта змінено на :email. Листи з сайту тепер надходять на нову адресу.',
    'security_when' => 'Коли: :time',
    'security_ip' => 'IP-адреса: :ip',
    'security_not_you' => 'Якщо це були не ви, змініть пароль за посиланням:',

    // страница «Безопасность»: журнал входов
    'security_title' => 'Безпека',
    'security_log_title' => 'Останні входи',
    'security_log_hint' => 'Коли, звідки і як входили у ваш акаунт. Бачите незнайомий вхід — змініть пароль.',
    'security_log_empty' => 'Записів поки немає.',
    'security_col_date' => 'Дата',
    'security_col_event' => 'Подія',
    'security_col_method' => 'Спосіб',
    'security_col_ip' => 'IP-адреса',
    'security_col_device' => 'Пристрій',
    'security_device_unknown' => 'невідомий пристрій',
    'security_event_login' => 'Вхід',
    'security_event_login_failed' => 'Невірний пароль',
    'security_event_two_factor_failed' => 'Невірний код підтвердження',
    'security_event_impersonate' => 'Вхід адміністратора',
    'security_event_password_changed' => 'Зміна пароля',
    'security_method_password' => 'пароль',
    'security_method_two_factor' => 'пароль і код підтвердження',
    'security_method_social' => 'через :provider',
    'security_method_verify_email' => 'посилання підтвердження пошти',
    'security_method_reset_password' => 'посилання відновлення пароля',
    'security_method_profile' => 'у профілі',
    'security_method_manager' => 'з панелі керування сайтом',

    // выйти на всех устройствах
    'security_subject_logout_everywhere' => 'Виконано вихід на всіх пристроях',
    'security_text_logout_everywhere' => 'У вашому акаунті закрито сеанси на всіх пристроях, крім того, з якого це зробили.',
    'security_event_logout_everywhere' => 'Вихід на всіх пристроях',
    'security_logout_title' => 'Вийти на всіх пристроях',
    'security_logout_hint' => 'Закриє всі сеанси у вашому акаунті, крім цього: на інших пристроях доведеться увійти знову. Зміна пароля робить те саме.',
    'security_logout_submit' => 'Вийти на всіх пристроях',
    'security_logout_done' => 'Сеанси на всіх інших пристроях закрито.',
    'sessions_revoked' => 'Ви вийшли з акаунта: сеанси на всіх пристроях було закрито. Увійдіть знову.',

    // QR-код при подключении второго фактора
    'two_factor_step_qr' => 'Додайте до нього акаунт: відскануйте QR-код застосунком. З телефона можна натиснути на посилання, а якщо сканувати нічим — ввести ключ вручну.',
    'two_factor_qr_alt' => 'QR-код для застосунку-автентифікатора',

    // обязательный второй фактор для групп
    'two_factor_required' => 'Для вашого облікового запису обов’язкове підтвердження входу. Підключіть його, щоб продовжити роботу із сайтом.',
    'two_factor_required_cannot_disable' => 'Для вашого облікового запису підтвердження входу обов’язкове — вимкнути його не можна.',
];
