<?php

return [
    // Controllers
    'forgot_password_success' => 'Если адрес зарегистрирован и подтверждён, мы отправили ссылку для смены пароля. Проверьте почту и папку «Спам».',
    'update_profile_success' => 'Профиль успешно обновлён.',
    'register_error' => 'Не удалось зарегистрировать пользователя.',
    'register_success' => 'Проверьте электронную почту для подтверждения регистрации.',
    'invalid_token' => 'Недопустимый токен',
    'old_password_error' => 'Старый пароль введён неверно',
    'change_password_success' => 'Пароль успешно изменён',
    'recaptcha_failed' => 'Ошибка проверки reCAPTCHA. Попробуйте еще раз.',
    'register_ip_error' => 'С вашего IP слишком много регистраций. Попробуйте позже.',

    // Title
    'reset_password_title' => 'Сброс пароля',
    'register_title' => 'Регистрация',
    'profile_title' => 'Профиль',
    'login_title' => 'Вход',
    'forgot_password_title' => 'Забыли пароль',
    'change_password_title' => 'Изменить пароль',

    // Emails
    'register_subject' => 'Подтвердите свой аккаунт',
    'reset_password_subject' => 'Сброс пароля',

    // Form
    'forgot_password' => 'Забыли пароль?',
    'remember' => 'Запомнить меня',
    'log_in' => 'Войти',
    'sign_up' => 'Зарегистрироваться',
    'signup_prompt' => 'Нет аккаунта?',
    'login_prompt' => 'Уже есть аккаунт?',
    'return_ro' => 'Или вернитесь к',
    'delete_photo' => 'Удалить фото',

    'field_login' => 'Логин или Email',
    'field_username' => 'Имя',
    'username_forbidden_chars' => 'Имя не может быть пустым и не может содержать знаки < > " \' & и управляющие символы',
    'field_fullname' => 'Полное имя',
    'field_password' => 'Пароль',
    'field_new_password' => 'Новый пароль',
    'field_current_password' => 'Текущий пароль',
    'field_confirm_password' => 'Подтвердите пароль',
    'field_email' => 'Email',
    'field_phone' => 'Телефон',

    // form login
    'form_login_title' => 'Вход в аккаунт',
    'form_login_subtitle' => 'Введите логин или email и пароль',
    'form_login_submit' => 'Войти',
    // form register
    'form_register_title' => 'Создать аккаунт',
    'form_register_subtitle' => 'Введите данные для регистрации',
    'form_register_submit' => 'Создать аккаунт',
    // form reset password
    'form_reset_password_title' => 'Сброс пароля',
    'form_reset_password_subtitle' => 'Введите новый пароль',
    'form_reset_password_submit' => 'Сбросить пароль',
    // form forgot password
    'form_forgot_password_title' => 'Восстановление пароля',
    'form_forgot_password_subtitle' => 'Введите email для получения ссылки',
    'form_forgot_password_submit' => 'Отправить ссылку',
    // form confirm password
    // form change password
    'form_change_password_title' => 'Обновить пароль',
    'form_change_password_subtitle' => 'Используйте надежный пароль',
    'form_change_password_submit' => 'Сохранить',
    // form profile
    'form_profile_title' => 'Профиль',
    'form_profile_submit' => 'Сохранить',

    // impersonate
    'impersonate_no_manager' => 'Требуется вход в панель управления',
    'impersonate_denied' => 'Недостаточно прав',
    'impersonate_not_found' => 'Пользователь не найден',
    'impersonate_blocked' => 'Пользователь заблокирован',
    'impersonate_banner' => 'Вы вошли как :username (id :id)',
    'impersonate_stop' => 'Вернуться в админку',
    'impersonate_inactive' => 'Вход под пользователем из панели управления не действует',

    // resend verification
    'resend_verification_title' => 'Повторная отправка ссылки',
    'resend_verification_success' => 'Если адрес зарегистрирован и ещё не подтверждён, мы отправили ссылку повторно. Проверьте почту и папку «Спам».',
    'resend_verification_limit_error' => 'Слишком много попыток. Попробуйте через час.',
    'form_resend_verification_title' => 'Ссылка для подтверждения',
    'form_resend_verification_subtitle' => 'Письмо не пришло или потерялось? Укажите адрес, и мы отправим ссылку заново.',
    'form_resend_verification_submit' => 'Отправить ссылку',
    'resend_prompt' => 'Не пришло письмо с подтверждением?',
    'resend_link' => 'Отправить заново',
    'forgot_password_limit_error' => 'Слишком много попыток. Попробуйте через час.',

    // two factor
    'two_factor_title' => 'Подтверждение входа',
    'two_factor_settings_title' => 'Подтверждение входа',
    'field_code' => 'Код из приложения',
    'form_two_factor_title' => 'Остался один шаг',
    'form_two_factor_subtitle' => 'Откройте приложение-аутентификатор и введите код, который оно показывает.',
    'form_two_factor_submit' => 'Подтвердить',
    'two_factor_backup_hint' => 'Потеряли телефон? Введите вместо кода один из резервных.',
    'two_factor_invalid' => 'Код не подошёл. Проверьте время на телефоне и введите следующий.',
    'two_factor_expired' => 'Время ожидания вышло. Войдите заново.',
    'two_factor_too_many' => 'Слишком много неверных кодов. Войдите заново.',
    'two_factor_setup_expired' => 'Время на подключение вышло. Обновите страницу и начните заново.',
    'two_factor_already_enabled' => 'Подтверждение входа уже включено.',
    'two_factor_not_enabled' => 'Подтверждение входа выключено.',
    'two_factor_is_on' => 'Подтверждение входа включено.',
    'two_factor_enabled_success' => 'Подтверждение входа включено. Сохраните резервные коды.',
    'two_factor_disabled_success' => 'Подтверждение входа выключено.',
    'two_factor_codes_regenerated' => 'Выпущены новые резервные коды. Старые больше не работают.',
    'two_factor_codes_title' => 'Резервные коды',
    'two_factor_codes_warning' => 'Сохраните их в надёжном месте. Каждый срабатывает один раз, и показываются они только сейчас — потеряв и телефон, и коды, вы потеряете доступ к аккаунту.',
    'two_factor_codes_left' => 'Осталось резервных кодов',
    'two_factor_setup_intro' => 'Кроме пароля при входе будет спрашиваться код с вашего телефона. Даже украденного пароля станет недостаточно, чтобы войти.',
    'two_factor_step_app' => 'Установите приложение-аутентификатор — Google Authenticator, 1Password, Authy или любое другое.',
    'two_factor_step_secret' => 'Добавьте в него аккаунт: с телефона нажмите на ссылку, с компьютера введите ключ вручную.',
    'two_factor_step_code' => 'Введите код, который показало приложение, — так мы убедимся, что всё работает.',
    'two_factor_open_app' => 'Открыть в приложении',
    'two_factor_enable_submit' => 'Включить',
    'two_factor_disable_title' => 'Выключить',
    'two_factor_disable_hint' => 'Код при входе больше не будет спрашиваться.',
    'two_factor_disable_submit' => 'Выключить',
    'two_factor_regenerate_title' => 'Выпустить новые резервные коды',
    'two_factor_regenerate_hint' => 'Старые коды перестанут работать сразу.',
    'two_factor_regenerate_submit' => 'Выпустить',
    'field_two_factor_code' => 'Код из приложения или резервный код',
    'two_factor_confirm_hint' => 'Подтвердите текущим паролем или кодом из приложения — подойдёт и резервный код.',
    'two_factor_confirm_hint_code' => 'Подтвердите кодом из приложения или резервным кодом.',
    'two_factor_confirm_required' => 'Введите текущий пароль или код из приложения.',
    'two_factor_code_required' => 'Введите код из приложения или резервный код.',
    'two_factor_confirm_too_many' => 'Слишком много неверных кодов. Попробуйте позже.',
    'two_factor_link' => 'Подтверждение входа',

    // social
    'social_or' => 'или войдите через',
    'social_google' => 'Google',
    'social_yandex' => 'Яндекс',
    'social_mailru' => 'Mail.ru',
    'social_github' => 'GitHub',
    'social_facebook' => 'Facebook',
    'social_telegram' => 'Telegram',
    'social_state_error' => 'Вход не завершился. Попробуйте ещё раз.',
    'social_failed' => 'Служба не подтвердила вашу личность. Попробуйте ещё раз.',
    'social_taken' => 'Этот аккаунт уже привязан к другому пользователю.',
    'social_email_unverified' => 'Аккаунт с таким адресом уже есть, а служба не подтверждает, что адрес ваш. Войдите паролем и привяжите сеть в профиле.',
    'social_linked' => 'Сеть привязана.',
    'social_unlinked' => 'Сеть отвязана.',
    'social_not_linked' => 'Эта сеть не привязана.',
    'social_last_account' => 'Это ваш единственный способ входа. Сначала задайте пароль — через восстановление доступа.',
    'social_expired' => 'Время вышло. Начните заново.',
    'social_confirm_email' => 'Почти готово: подтвердите адрес по ссылке из письма.',
    'social_email_title' => 'Ещё один шаг',
    'form_social_email_title' => 'Ваша почта',
    'form_social_email_subtitle' => 'Служба не передала адрес. Он нужен, чтобы вы могли восстановить доступ и получать письма.',
    'form_social_email_submit' => 'Продолжить',
    'social_accounts_title' => 'Привязанные сети',
    'social_link' => 'Привязать',
    'social_unlink' => 'Отвязать',

    // account
    'account_blocked' => 'Аккаунт заблокирован.',
    'account_inactive' => 'Аккаунт не активирован.',

    // single session
    'session_taken_over' => 'Вы вышли из аккаунта: под этим логином вошли с другого устройства.',

    // вход: один ответ на неизвестный логин и неверный пароль
    'login_invalid' => 'Неверный логин или пароль.',

    // вход: предел попыток с одного адреса
    'login_rate_limited' => 'Слишком много попыток входа. Подождите несколько минут и попробуйте снова.',

    // профиль: логин
    'username_is_others_email' => 'Этот логин совпадает с адресом почты другого пользователя. Выберите другой.',

    // подтверждение почты: срок ссылки
    'verify_email_expired' => 'Ссылка для подтверждения устарела. Укажите адрес почты, и мы отправим новую.',

    // смена почты с подтверждением
    'email_taken' => 'Эта почта уже указана в другом аккаунте.',
    'email_change_sent' => 'Профиль сохранён. Мы отправили письмо на :email — почта сменится, когда вы перейдёте по ссылке из него.',
    'email_change_pending' => 'Ждёт подтверждения: :email. До перехода по ссылке из письма остаётся прежняя почта.',
    'email_change_cancel' => 'Отменить смену почты',
    'email_change_cancelled' => 'Смена почты отменена.',
    'email_change_done' => 'Почта изменена: :email.',
    'email_change_expired' => 'Ссылка для смены почты устарела. Укажите новый адрес в профиле ещё раз.',
    'email_change_invalid' => 'Ссылка для смены почты недействительна: её уже использовали, заменили новой или она от другого аккаунта.',
    'email_change_rate_limited' => 'Слишком много запросов на смену почты. Попробуйте позже.',
    'email_change_subject' => 'Подтвердите новый адрес почты',
    'email_change_notice_subject' => 'Запрошена смена почты аккаунта',
    'email_greeting' => 'Здравствуйте, :username!',
    'email_verify_text' => 'Пожалуйста, подтвердите ваш email, перейдя по ссылке:',
    'email_verify_ignore' => 'Если вы не регистрировались на нашем сайте, просто проигнорируйте это письмо.',
    'email_reset_text' => 'Для сброса пароля перейдите по ссылке:',
    'email_reset_ttl' => 'Ссылка действительна в течение 1 часа.',
    'email_reset_ignore' => 'Если вы не запрашивали сброс пароля, просто проигнорируйте это письмо.',
    'email_change_confirm_text' => 'В профиле на нашем сайте указан новый адрес почты: :email. Чтобы он заменил прежний, перейдите по ссылке:',
    'email_change_confirm_ignore' => 'Ссылка действует сутки и открывается в браузере, где вы вошли в аккаунт. Если адрес меняли не вы, просто проигнорируйте это письмо.',
    'email_change_notice_text' => 'В вашем профиле запрошена смена почты на :email. На новый адрес ушло письмо со ссылкой; до перехода по ней почтой аккаунта остаётся этот адрес.',
    'email_change_notice_action' => 'Если это были не вы, войдите в аккаунт, отмените смену в профиле и смените пароль:',

    // письма о событиях безопасности
    'security_subject_password_changed' => 'Пароль аккаунта изменён',
    'security_text_password_changed' => 'Пароль вашего аккаунта изменён в профиле.',
    'security_subject_password_reset' => 'Пароль аккаунта сброшен',
    'security_text_password_reset' => 'Пароль вашего аккаунта задан заново по ссылке из письма для восстановления.',
    'security_subject_two_factor_enabled' => 'Включено подтверждение входа',
    'security_text_two_factor_enabled' => 'Для вашего аккаунта включено подтверждение входа кодом из приложения.',
    'security_subject_two_factor_disabled' => 'Выключено подтверждение входа',
    'security_text_two_factor_disabled' => 'Для вашего аккаунта выключено подтверждение входа кодом из приложения. Теперь войти можно одним паролем.',
    'security_subject_backup_codes' => 'Выпущены новые резервные коды',
    'security_text_backup_codes' => 'Для вашего аккаунта выпущены новые резервные коды подтверждения входа. Прежние больше не действуют.',
    'security_subject_social_linked' => 'К аккаунту привязана соцсеть',
    'security_text_social_linked' => 'К вашему аккаунту привязан вход через :provider. Теперь войти можно и через эту службу.',
    'security_subject_social_unlinked' => 'От аккаунта отвязана соцсеть',
    'security_text_social_unlinked' => 'От вашего аккаунта отвязан вход через :provider.',
    'security_subject_email_changed' => 'Почта аккаунта изменена',
    'security_text_email_changed' => 'Почта вашего аккаунта заменена на :email. Письма с сайта теперь уходят на новый адрес.',
    'security_when' => 'Когда: :time',
    'security_ip' => 'IP-адрес: :ip',
    'security_not_you' => 'Если это были не вы, смените пароль по ссылке:',

    // страница «Безопасность»: журнал входов
    'security_title' => 'Безопасность',
    'security_log_title' => 'Последние входы',
    'security_log_hint' => 'Когда, откуда и как входили в ваш аккаунт. Видите незнакомый вход — смените пароль.',
    'security_log_empty' => 'Записей пока нет.',
    'security_col_date' => 'Дата',
    'security_col_event' => 'Событие',
    'security_col_method' => 'Способ',
    'security_col_ip' => 'IP-адрес',
    'security_col_device' => 'Устройство',
    'security_device_unknown' => 'неизвестное устройство',
    'security_event_login' => 'Вход',
    'security_event_login_failed' => 'Неверный пароль',
    'security_event_two_factor_failed' => 'Неверный код подтверждения',
    'security_event_impersonate' => 'Вход администратора',
    'security_event_password_changed' => 'Смена пароля',
    'security_method_password' => 'пароль',
    'security_method_two_factor' => 'пароль и код подтверждения',
    'security_method_social' => 'через :provider',
    'security_method_verify_email' => 'ссылка подтверждения почты',
    'security_method_reset_password' => 'ссылка восстановления пароля',
    'security_method_profile' => 'в профиле',
    'security_method_manager' => 'из панели управления сайтом',

    // выйти на всех устройствах
    'security_subject_logout_everywhere' => 'Выполнен выход на всех устройствах',
    'security_text_logout_everywhere' => 'В вашем аккаунте закрыты сеансы на всех устройствах, кроме того, с которого это сделали.',
    'security_event_logout_everywhere' => 'Выход на всех устройствах',
    'security_logout_title' => 'Выйти на всех устройствах',
    'security_logout_hint' => 'Закроет все сеансы в вашем аккаунте, кроме этого: на других устройствах придётся войти заново. Смена пароля делает то же самое.',
    'security_logout_submit' => 'Выйти на всех устройствах',
    'security_logout_done' => 'Сеансы на всех остальных устройствах закрыты.',
    'sessions_revoked' => 'Вы вышли из аккаунта: сеансы на всех устройствах были закрыты. Войдите заново.',

    // QR-код при подключении второго фактора
    'two_factor_step_qr' => 'Добавьте в него аккаунт: отсканируйте QR-код приложением. С телефона можно нажать на ссылку, а если сканировать нечем — ввести ключ вручную.',
    'two_factor_qr_alt' => 'QR-код для приложения-аутентификатора',

    // обязательный второй фактор для групп
    'two_factor_required' => 'Для вашей учётной записи обязательно подтверждение входа. Подключите его, чтобы продолжить работу с сайтом.',
    'two_factor_required_cannot_disable' => 'Для вашей учётной записи подтверждение входа обязательно — выключить его нельзя.',
];
