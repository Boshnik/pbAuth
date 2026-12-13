<?php

return [
    // Controllers
    'forgot_password_success' => 'If the address is registered and confirmed, we have sent a link to reset the password. Check your inbox and the spam folder.',
    'update_profile_success' => 'Profile successfully updated.',
    'register_error' => 'Could not register user.',
    'register_success' => 'Check your email for the confirmation link.',
    'invalid_token' => 'Invalid Token',
    'old_password_error' => 'Old password is incorrect',
    'change_password_success' => 'Password successfully changed',
    'recaptcha_failed' => 'reCAPTCHA verification failed. Please try again.',
    'register_ip_error' => 'Too many registrations from your IP. Try again later.',

    // Title
    'reset_password_title' => 'Reset Password',
    'register_title' => 'Register',
    'profile_title' => 'Profile',
    'login_title' => 'Login',
    'forgot_password_title' => 'Forgot Password',
    'change_password_title' => 'Change Password',

    // Emails
    'register_subject' => 'Confirm your account',
    'reset_password_subject' => 'Reset Password',

    // Form
    'forgot_password' => 'Forgot your password?',
    'remember' => 'Remember me',
    'log_in' => 'Log in',
    'sign_up' => 'Sign up',
    'signup_prompt' => 'Don\'t have an account?',
    'login_prompt' => 'Already have an account?',
    'return_ro' => 'Or, return to',
    'delete_photo' => 'Delete photo',

    'field_login' => 'Login or Email address',
    'field_username' => 'Name',
    'username_forbidden_chars' => 'The name cannot be blank or contain the characters < > " \' & or control characters',
    'field_fullname' => 'Fullname',
    'field_password' => 'Password',
    'field_new_password' => 'New password',
    'field_current_password' => 'Current password',
    'field_confirm_password' => 'Confirm password',
    'field_email' => 'Email address',
    'field_phone' => 'Phone',

    // form login
    'form_login_title' => 'Log in to your account',
    'form_login_subtitle' => 'Enter your login or email, and your password below to log in',
    'form_login_submit' => 'Log in',
    // form register
    'form_register_title' => 'Create an account',
    'form_register_subtitle' => 'Enter your infomation bellow to create account',
    'form_register_submit' => 'Create Account',
    // form reset password
    'form_reset_password_title' => 'Reset password',
    'form_reset_password_subtitle' => 'Please enter your new password below',
    'form_reset_password_submit' => 'Reset password',
    // form forgot password
    'form_forgot_password_title' => 'Forgot password',
    'form_forgot_password_subtitle' => 'Enter your email to receive a password reset link',
    'form_forgot_password_submit' => 'Email password reset link',
    // form configrm password
    // form change password
    'form_change_password_title' => 'Update password',
    'form_change_password_subtitle' => 'Ensure your account is using a long, random password to stay secure',
    'form_change_password_submit' => 'Save',
    // form profile
    'form_profile_title' => 'Profile',
    'form_profile_submit' => 'Save',

    // impersonate
    'impersonate_no_manager' => 'Manager login required',
    'impersonate_denied' => 'Not enough permissions',
    'impersonate_not_found' => 'User not found',
    'impersonate_blocked' => 'User is blocked',
    'impersonate_banner' => 'You are signed in as :username (id :id)',
    'impersonate_stop' => 'Back to the manager',
    'impersonate_inactive' => 'Not signed in as a user from the manager',

    // resend verification
    'resend_verification_title' => 'Resend confirmation link',
    'resend_verification_success' => 'If the address is registered and not confirmed yet, we have sent the link again. Check your inbox and the spam folder.',
    'resend_verification_limit_error' => 'Too many attempts. Try again in an hour.',
    'form_resend_verification_title' => 'Confirmation link',
    'form_resend_verification_subtitle' => 'Lost the letter? Enter your address and we will send the link again.',
    'form_resend_verification_submit' => 'Send the link',
    'resend_prompt' => 'Never received the confirmation letter?',
    'resend_link' => 'Send it again',
    'forgot_password_limit_error' => 'Too many attempts. Try again in an hour.',

    // two factor
    'two_factor_title' => 'Two-step confirmation',
    'two_factor_settings_title' => 'Two-step confirmation',
    'field_code' => 'Code from the app',
    'form_two_factor_title' => 'One more step',
    'form_two_factor_subtitle' => 'Open your authenticator app and enter the current code.',
    'form_two_factor_submit' => 'Confirm',
    'two_factor_backup_hint' => 'Lost the phone? Enter one of your backup codes instead.',
    'two_factor_invalid' => 'The code did not match. Check the time on your phone and try the next one.',
    'two_factor_expired' => 'The wait has expired. Please sign in again.',
    'two_factor_too_many' => 'Too many wrong codes. Please sign in again.',
    'two_factor_setup_expired' => 'Setup has expired. Reload the page and start again.',
    'two_factor_already_enabled' => 'Two-step confirmation is already on.',
    'two_factor_not_enabled' => 'Two-step confirmation is off.',
    'two_factor_is_on' => 'Two-step confirmation is on.',
    'two_factor_enabled_success' => 'Two-step confirmation is on. Save the backup codes.',
    'two_factor_disabled_success' => 'Two-step confirmation is off.',
    'two_factor_codes_regenerated' => 'New backup codes issued. The old ones no longer work.',
    'two_factor_codes_title' => 'Backup codes',
    'two_factor_codes_warning' => 'Save them somewhere safe. Each works once and they are shown only now — losing both the phone and these codes means losing the account.',
    'two_factor_codes_left' => 'Backup codes left',
    'two_factor_setup_intro' => 'A code from your phone will be asked in addition to the password. Even a stolen password will not be enough to sign in.',
    'two_factor_step_app' => 'Install an authenticator app — Google Authenticator, 1Password, Authy or any other.',
    'two_factor_step_secret' => 'Add the account to it: tap the link on a phone, or type the key by hand.',
    'two_factor_step_code' => 'Enter the code the app shows to make sure it works.',
    'two_factor_open_app' => 'Open in the authenticator app',
    'two_factor_enable_submit' => 'Turn on',
    'two_factor_disable_title' => 'Turn off',
    'two_factor_disable_hint' => 'You will no longer be asked for a code when signing in.',
    'two_factor_disable_submit' => 'Turn off',
    'two_factor_regenerate_title' => 'Reissue backup codes',
    'two_factor_regenerate_hint' => 'The old codes stop working immediately.',
    'two_factor_regenerate_submit' => 'Reissue',
    'field_two_factor_code' => 'Authenticator code or backup code',
    'two_factor_confirm_hint' => 'Confirm with your current password or an authenticator code — a backup code works too.',
    'two_factor_confirm_hint_code' => 'Confirm with an authenticator code or a backup code.',
    'two_factor_confirm_required' => 'Enter your current password or an authenticator code.',
    'two_factor_code_required' => 'Enter an authenticator code or a backup code.',
    'two_factor_confirm_too_many' => 'Too many wrong codes. Try again later.',
    'two_factor_link' => 'Two-step confirmation',

    // social
    'social_or' => 'or sign in with',
    'social_google' => 'Google',
    'social_yandex' => 'Yandex',
    'social_mailru' => 'Mail.ru',
    'social_github' => 'GitHub',
    'social_facebook' => 'Facebook',
    'social_telegram' => 'Telegram',
    'social_state_error' => 'The sign-in did not complete. Please try again.',
    'social_failed' => 'The service did not confirm your identity. Please try again.',
    'social_taken' => 'That account is already linked to another user.',
    'social_email_unverified' => 'An account with this address already exists, and the service does not confirm the address belongs to you. Sign in with your password and link the network in your profile.',
    'social_linked' => 'The network is linked.',
    'social_unlinked' => 'The network is unlinked.',
    'social_not_linked' => 'That network is not linked.',
    'social_last_account' => 'This is your only way to sign in. Set a password first — use password recovery.',
    'social_expired' => 'Time is up. Please start again.',
    'social_confirm_email' => 'Almost done: confirm your address with the link we sent.',
    'social_email_title' => 'One more thing',
    'form_social_email_title' => 'Your email',
    'form_social_email_subtitle' => 'The service did not share your address. We need it to restore access and to write to you.',
    'form_social_email_submit' => 'Continue',
    'social_accounts_title' => 'Linked networks',
    'social_link' => 'Link',
    'social_unlink' => 'Unlink',

    // account
    'account_blocked' => 'This account is blocked.',
    'account_inactive' => 'This account is not activated.',

    // single session
    'session_taken_over' => 'You have been signed out: the same account was used to sign in elsewhere.',

    // вход: один ответ на неизвестный логин и неверный пароль
    'login_invalid' => 'Incorrect login or password.',

    // вход: предел попыток с одного адреса
    'login_rate_limited' => 'Too many sign-in attempts. Wait a few minutes and try again.',

    // профиль: логин
    'username_is_others_email' => 'This login matches another user\'s e-mail address. Choose a different one.',

    // подтверждение почты: срок ссылки
    'verify_email_expired' => 'The confirmation link has expired. Enter your e-mail address and we will send a new one.',

    // смена почты с подтверждением
    'email_taken' => 'This e-mail address is already used by another account.',
    'email_change_sent' => 'Profile saved. We have sent an email to :email — the address will change once you follow the link in it.',
    'email_change_pending' => 'Awaiting confirmation: :email. Your current address stays until the link in the email is opened.',
    'email_change_cancel' => 'Cancel email change',
    'email_change_cancelled' => 'The email change has been cancelled.',
    'email_change_done' => 'Your email address has been changed to :email.',
    'email_change_expired' => 'The email change link has expired. Enter the new address in your profile again.',
    'email_change_invalid' => 'The email change link is not valid: it has already been used, replaced by a newer one or belongs to another account.',
    'email_change_rate_limited' => 'Too many email change requests. Please try again later.',
    'email_change_subject' => 'Confirm your new email address',
    'email_change_notice_subject' => 'An account email change was requested',
    'email_greeting' => 'Hello, :username!',
    'email_verify_text' => 'Please confirm your email address by clicking the link below:',
    'email_verify_ignore' => 'If you did not register on our website, please ignore this email.',
    'email_reset_text' => 'To reset your password, please follow the link below:',
    'email_reset_ttl' => 'This link is valid for 1 hour.',
    'email_reset_ignore' => 'If you did not request a password reset, please ignore this email.',
    'email_change_confirm_text' => 'A new email address was entered in your profile on our website: :email. To replace your current address with it, follow the link:',
    'email_change_confirm_ignore' => 'The link is valid for one day and must be opened in the browser where you are signed in. If you did not change the address, simply ignore this email.',
    'email_change_notice_text' => 'A change of your account email to :email was requested. A confirmation link was sent to the new address; until it is opened, this address remains your account email.',
    'email_change_notice_action' => 'If this was not you, sign in, cancel the change in your profile and change your password:',

    // письма о событиях безопасности
    'security_subject_password_changed' => 'Your account password was changed',
    'security_text_password_changed' => 'The password of your account was changed in the profile.',
    'security_subject_password_reset' => 'Your account password was reset',
    'security_text_password_reset' => 'The password of your account was set anew using the password recovery link.',
    'security_subject_two_factor_enabled' => 'Two-step verification turned on',
    'security_text_two_factor_enabled' => 'Sign-in confirmation with an authenticator app code was turned on for your account.',
    'security_subject_two_factor_disabled' => 'Two-step verification turned off',
    'security_text_two_factor_disabled' => 'Sign-in confirmation with an authenticator app code was turned off for your account. A password alone is now enough to sign in.',
    'security_subject_backup_codes' => 'New backup codes issued',
    'security_text_backup_codes' => 'New backup sign-in codes were issued for your account. The previous ones no longer work.',
    'security_subject_social_linked' => 'A social account was linked',
    'security_text_social_linked' => 'Sign-in with :provider was linked to your account. It can now be used to sign in.',
    'security_subject_social_unlinked' => 'A social account was unlinked',
    'security_text_social_unlinked' => 'Sign-in with :provider was unlinked from your account.',
    'security_subject_email_changed' => 'Your account email was changed',
    'security_text_email_changed' => 'The email of your account was changed to :email. Messages from the site now go to the new address.',
    'security_when' => 'When: :time',
    'security_ip' => 'IP address: :ip',
    'security_not_you' => 'If this was not you, change your password using this link:',

    // страница «Безопасность»: журнал входов
    'security_title' => 'Security',
    'security_log_title' => 'Recent sign-ins',
    'security_log_hint' => 'When, from where and how your account was accessed. If you see a sign-in you do not recognise, change your password.',
    'security_log_empty' => 'No records yet.',
    'security_col_date' => 'Date',
    'security_col_event' => 'Event',
    'security_col_method' => 'Method',
    'security_col_ip' => 'IP address',
    'security_col_device' => 'Device',
    'security_device_unknown' => 'unknown device',
    'security_event_login' => 'Sign-in',
    'security_event_login_failed' => 'Wrong password',
    'security_event_two_factor_failed' => 'Wrong verification code',
    'security_event_impersonate' => 'Administrator sign-in',
    'security_event_password_changed' => 'Password change',
    'security_method_password' => 'password',
    'security_method_two_factor' => 'password and verification code',
    'security_method_social' => 'with :provider',
    'security_method_verify_email' => 'email confirmation link',
    'security_method_reset_password' => 'password recovery link',
    'security_method_profile' => 'in the profile',
    'security_method_manager' => 'from the site control panel',

    // выйти на всех устройствах
    'security_subject_logout_everywhere' => 'Signed out on all devices',
    'security_text_logout_everywhere' => 'Sessions in your account were closed on all devices except the one it was done from.',
    'security_event_logout_everywhere' => 'Sign-out on all devices',
    'security_logout_title' => 'Sign out on all devices',
    'security_logout_hint' => 'Closes every session in your account except this one: other devices will have to sign in again. Changing the password does the same.',
    'security_logout_submit' => 'Sign out on all devices',
    'security_logout_done' => 'Sessions on all other devices were closed.',
    'sessions_revoked' => 'You were signed out: sessions on all devices were closed. Please sign in again.',

    // QR-код при подключении второго фактора
    'two_factor_step_qr' => 'Add the account to it: scan the QR code with the app. On a phone you can tap the link instead, and with nothing to scan, type the key by hand.',
    'two_factor_qr_alt' => 'QR code for the authenticator app',

    // обязательный второй фактор для групп
    'two_factor_required' => 'Two-step confirmation is required for your account. Turn it on to keep using the site.',
    'two_factor_required_cannot_disable' => 'Two-step confirmation is required for your account and cannot be turned off.',
];
