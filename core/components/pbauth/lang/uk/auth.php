<?php

return [
    // Controllers
    'user_confirm_password_success' => 'Ваш пароль підтверджено.',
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
    'confirm_password_title' => 'Підтвердження пароля',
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
    'form_confirm_password_title' => 'Підтвердіть пароль',
    'form_confirm_password_subtitle' => 'Це захищена зона. Підтвердіть пароль.',
    'form_confirm_password_submit' => 'Підтвердити',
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
];
