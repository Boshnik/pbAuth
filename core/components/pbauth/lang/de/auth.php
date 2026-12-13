<?php

return [
    // Controller
    'forgot_password_success' => 'Ist die Adresse registriert und bestätigt, haben wir einen Link zum Zurücksetzen des Passworts gesendet. Prüfen Sie den Posteingang und den Spam-Ordner.',
    'update_profile_success' => 'Profil erfolgreich aktualisiert.',
    'register_error' => 'Benutzer konnte nicht registriert werden.',
    'register_success' => 'Überprüfen Sie Ihre E-Mail für den Bestätigungslink.',
    'invalid_token' => 'Ungültiger Token',
    'old_password_error' => 'Altes Passwort ist falsch',
    'change_password_success' => 'Passwort erfolgreich geändert',
    'recaptcha_failed' => 'reCAPTCHA-Überprüfung fehlgeschlagen. Bitte versuchen Sie es erneut.',
    'register_ip_error' => 'Zu viele Registrierungen von Ihrer IP. Bitte versuchen Sie es später erneut.',

    // Titel
    'reset_password_title' => 'Passwort zurücksetzen',
    'register_title' => 'Registrieren',
    'profile_title' => 'Profil',
    'login_title' => 'Anmelden',
    'forgot_password_title' => 'Passwort vergessen',
    'change_password_title' => 'Passwort ändern',

    // Emails
    'register_subject' => 'Bestätigen Sie Ihr Konto',
    'reset_password_subject' => 'Passwort zurücksetzen',

    // Form
    'forgot_password' => 'Passwort vergessen?',
    'remember' => 'Angemeldet bleiben',
    'log_in' => 'Anmelden',
    'sign_up' => 'Registrieren',
    'signup_prompt' => 'Noch kein Konto?',
    'login_prompt' => 'Sie haben bereits ein Konto?',
    'return_ro' => 'Oder kehren Sie zurück zu',
    'delete_photo' => 'Foto löschen',

    'field_login' => 'Benutzername oder E-Mail-Adresse',
    'field_username' => 'Name',
    'username_forbidden_chars' => 'Der Name darf nicht leer sein und weder die Zeichen < > " \' & noch Steuerzeichen enthalten.',
    'field_fullname' => 'Vollständiger Name',
    'field_password' => 'Passwort',
    'field_new_password' => 'Neues Passwort',
    'field_current_password' => 'Aktuelles Passwort',
    'field_confirm_password' => 'Passwort bestätigen',
    'field_email' => 'E-Mail-Adresse',
    'field_phone' => 'Telefon',

    // form login
    'form_login_title' => 'Melden Sie sich an',
    'form_login_subtitle' => 'Geben Sie Ihren Benutzernamen oder E-Mail und Ihr Passwort ein',
    'form_login_submit' => 'Anmelden',
    // form register
    'form_register_title' => 'Konto erstellen',
    'form_register_subtitle' => 'Geben Sie Ihre Daten ein, um ein Konto zu erstellen',
    'form_register_submit' => 'Konto erstellen',
    // form reset password
    'form_reset_password_title' => 'Passwort zurücksetzen',
    'form_reset_password_subtitle' => 'Bitte geben Sie Ihr neues Passwort ein',
    'form_reset_password_submit' => 'Passwort zurücksetzen',
    // form forgot password
    'form_forgot_password_title' => 'Passwort vergessen',
    'form_forgot_password_subtitle' => 'Geben Sie Ihre E-Mail ein, um einen Link zum Zurücksetzen zu erhalten',
    'form_forgot_password_submit' => 'Link zum Zurücksetzen senden',
    // form confirm password
    // form change password
    'form_change_password_title' => 'Passwort aktualisieren',
    'form_change_password_subtitle' => 'Verwenden Sie ein sicheres, zufälliges Passwort',
    'form_change_password_submit' => 'Speichern',
    // form profile
    'form_profile_title' => 'Profil',
    'form_profile_submit' => 'Speichern',

    // impersonate
    'impersonate_no_manager' => 'Anmeldung im Manager erforderlich',
    'impersonate_denied' => 'Nicht genügend Rechte',
    'impersonate_not_found' => 'Benutzer nicht gefunden',
    'impersonate_blocked' => 'Benutzer ist gesperrt',
    'impersonate_banner' => 'Sie sind angemeldet als :username (ID :id)',
    'impersonate_stop' => 'Zurück zum Manager',
    'impersonate_inactive' => 'Keine Anmeldung als Benutzer aus dem Manager aktiv',

    // resend verification
    'resend_verification_title' => 'Bestätigungslink erneut senden',
    'resend_verification_success' => 'Ist die Adresse registriert und noch nicht bestätigt, haben wir den Link erneut gesendet. Prüfen Sie den Posteingang und den Spam-Ordner.',
    'resend_verification_limit_error' => 'Zu viele Versuche. Versuchen Sie es in einer Stunde erneut.',
    'form_resend_verification_title' => 'Bestätigungslink',
    'form_resend_verification_subtitle' => 'Brief verloren? Geben Sie Ihre Adresse ein, wir senden den Link erneut.',
    'form_resend_verification_submit' => 'Link senden',
    'resend_prompt' => 'Keine Bestätigungsmail erhalten?',
    'resend_link' => 'Erneut senden',
    'forgot_password_limit_error' => 'Zu viele Versuche. Versuchen Sie es in einer Stunde erneut.',

    // two factor
    'two_factor_title' => 'Bestätigung der Anmeldung',
    'two_factor_settings_title' => 'Bestätigung der Anmeldung',
    'field_code' => 'Code aus der App',
    'form_two_factor_title' => 'Noch ein Schritt',
    'form_two_factor_subtitle' => 'Öffnen Sie Ihre Authenticator-App und geben Sie den aktuellen Code ein.',
    'form_two_factor_submit' => 'Bestätigen',
    'two_factor_backup_hint' => 'Telefon verloren? Geben Sie stattdessen einen Ihrer Backup-Codes ein.',
    'two_factor_invalid' => 'Der Code passt nicht. Prüfen Sie die Uhrzeit am Telefon und nehmen Sie den nächsten.',
    'two_factor_expired' => 'Die Wartezeit ist abgelaufen. Bitte melden Sie sich erneut an.',
    'two_factor_too_many' => 'Zu viele falsche Codes. Bitte melden Sie sich erneut an.',
    'two_factor_setup_expired' => 'Die Einrichtung ist abgelaufen. Laden Sie die Seite neu und beginnen Sie von vorn.',
    'two_factor_already_enabled' => 'Die Bestätigung ist bereits aktiv.',
    'two_factor_not_enabled' => 'Die Bestätigung ist ausgeschaltet.',
    'two_factor_is_on' => 'Die Bestätigung ist aktiv.',
    'two_factor_enabled_success' => 'Die Bestätigung ist aktiv. Speichern Sie die Backup-Codes.',
    'two_factor_disabled_success' => 'Die Bestätigung ist ausgeschaltet.',
    'two_factor_codes_regenerated' => 'Neue Backup-Codes ausgestellt. Die alten funktionieren nicht mehr.',
    'two_factor_codes_title' => 'Backup-Codes',
    'two_factor_codes_warning' => 'Bewahren Sie sie sicher auf. Jeder funktioniert einmal und sie werden nur jetzt angezeigt — verlieren Sie Telefon und Codes, verlieren Sie das Konto.',
    'two_factor_codes_left' => 'Verbleibende Backup-Codes',
    'two_factor_setup_intro' => 'Zusätzlich zum Passwort wird bei der Anmeldung ein Code von Ihrem Telefon abgefragt. Ein gestohlenes Passwort allein genügt dann nicht mehr.',
    'two_factor_step_app' => 'Installieren Sie eine Authenticator-App — Google Authenticator, 1Password, Authy oder eine andere.',
    'two_factor_step_secret' => 'Fügen Sie das Konto hinzu: am Telefon auf den Link tippen, am Rechner den Schlüssel von Hand eingeben.',
    'two_factor_step_code' => 'Geben Sie den angezeigten Code ein, damit wir sicher sind, dass alles funktioniert.',
    'two_factor_open_app' => 'In der App öffnen',
    'two_factor_enable_submit' => 'Einschalten',
    'two_factor_disable_title' => 'Ausschalten',
    'two_factor_disable_hint' => 'Beim Anmelden wird kein Code mehr abgefragt.',
    'two_factor_disable_submit' => 'Ausschalten',
    'two_factor_regenerate_title' => 'Neue Backup-Codes ausstellen',
    'two_factor_regenerate_hint' => 'Die alten Codes funktionieren sofort nicht mehr.',
    'two_factor_regenerate_submit' => 'Ausstellen',
    'field_two_factor_code' => 'Code aus der App oder Backup-Code',
    'two_factor_confirm_hint' => 'Bestätigen Sie mit Ihrem aktuellen Passwort oder einem Code aus der App – ein Backup-Code geht auch.',
    'two_factor_confirm_hint_code' => 'Bestätigen Sie mit einem Code aus der App oder einem Backup-Code.',
    'two_factor_confirm_required' => 'Geben Sie Ihr aktuelles Passwort oder einen Code aus der App ein.',
    'two_factor_code_required' => 'Geben Sie einen Code aus der App oder einen Backup-Code ein.',
    'two_factor_confirm_too_many' => 'Zu viele falsche Codes. Versuchen Sie es später erneut.',
    'two_factor_link' => 'Bestätigung der Anmeldung',

    // social
    'social_or' => 'oder anmelden mit',
    'social_google' => 'Google',
    'social_yandex' => 'Yandex',
    'social_mailru' => 'Mail.ru',
    'social_github' => 'GitHub',
    'social_facebook' => 'Facebook',
    'social_telegram' => 'Telegram',
    'social_state_error' => 'Die Anmeldung wurde nicht abgeschlossen. Bitte erneut versuchen.',
    'social_failed' => 'Der Dienst hat Ihre Identität nicht bestätigt. Bitte erneut versuchen.',
    'social_taken' => 'Dieses Konto ist bereits mit einem anderen Benutzer verknüpft.',
    'social_email_unverified' => 'Ein Konto mit dieser Adresse existiert bereits, und der Dienst bestätigt nicht, dass die Adresse Ihnen gehört. Melden Sie sich mit Passwort an und verknüpfen Sie das Netzwerk im Profil.',
    'social_linked' => 'Das Netzwerk ist verknüpft.',
    'social_unlinked' => 'Das Netzwerk ist getrennt.',
    'social_not_linked' => 'Dieses Netzwerk ist nicht verknüpft.',
    'social_last_account' => 'Das ist Ihr einziger Weg zur Anmeldung. Vergeben Sie zuerst ein Passwort über die Wiederherstellung.',
    'social_expired' => 'Die Zeit ist abgelaufen. Bitte von vorn beginnen.',
    'social_confirm_email' => 'Fast geschafft: bestätigen Sie die Adresse über den Link in der E-Mail.',
    'social_email_title' => 'Noch eine Sache',
    'form_social_email_title' => 'Ihre E-Mail',
    'form_social_email_subtitle' => 'Der Dienst hat keine Adresse übermittelt. Wir brauchen sie für die Wiederherstellung und für Nachrichten an Sie.',
    'form_social_email_submit' => 'Weiter',
    'social_accounts_title' => 'Verknüpfte Netzwerke',
    'social_link' => 'Verknüpfen',
    'social_unlink' => 'Trennen',

    // account
    'account_blocked' => 'Dieses Konto ist gesperrt.',
    'account_inactive' => 'Dieses Konto ist nicht aktiviert.',

    // single session
    'session_taken_over' => 'Sie wurden abgemeldet: dasselbe Konto wurde anderswo angemeldet.',

    // вход: один ответ на неизвестный логин и неверный пароль
    'login_invalid' => 'Benutzername oder Passwort ist falsch.',

    // вход: предел попыток с одного адреса
    'login_rate_limited' => 'Zu viele Anmeldeversuche. Warten Sie einige Minuten und versuchen Sie es erneut.',

    // профиль: логин
    'username_is_others_email' => 'Dieser Benutzername stimmt mit der E-Mail-Adresse eines anderen Benutzers überein. Wählen Sie einen anderen.',

    // подтверждение почты: срок ссылки
    'verify_email_expired' => 'Der Bestätigungslink ist abgelaufen. Geben Sie Ihre E-Mail-Adresse ein, und wir senden Ihnen einen neuen.',

    // смена почты с подтверждением
    'email_taken' => 'Diese E-Mail-Adresse wird bereits von einem anderen Konto verwendet.',
    'email_change_sent' => 'Profil gespeichert. Wir haben eine E-Mail an :email gesendet — die Adresse wird geändert, sobald Sie den Link darin öffnen.',
    'email_change_pending' => 'Wartet auf Bestätigung: :email. Bis der Link in der E-Mail geöffnet wird, bleibt die bisherige Adresse.',
    'email_change_cancel' => 'Änderung der E-Mail-Adresse abbrechen',
    'email_change_cancelled' => 'Die Änderung der E-Mail-Adresse wurde abgebrochen.',
    'email_change_done' => 'Ihre E-Mail-Adresse wurde in :email geändert.',
    'email_change_expired' => 'Der Link zur Änderung der E-Mail-Adresse ist abgelaufen. Geben Sie die neue Adresse erneut im Profil ein.',
    'email_change_invalid' => 'Der Link zur Änderung der E-Mail-Adresse ist ungültig: Er wurde bereits verwendet, durch einen neueren ersetzt oder gehört zu einem anderen Konto.',
    'email_change_rate_limited' => 'Zu viele Anfragen zur Änderung der E-Mail-Adresse. Bitte versuchen Sie es später erneut.',
    'email_change_subject' => 'Bestätigen Sie Ihre neue E-Mail-Adresse',
    'email_change_notice_subject' => 'Änderung der E-Mail-Adresse Ihres Kontos angefordert',
    'email_greeting' => 'Hallo, :username!',
    'email_verify_text' => 'Bitte bestätigen Sie Ihre E-Mail-Adresse, indem Sie auf den folgenden Link klicken:',
    'email_verify_ignore' => 'Wenn Sie sich nicht auf unserer Website registriert haben, ignorieren Sie bitte diese E-Mail.',
    'email_reset_text' => 'Um Ihr Passwort zurückzusetzen, klicken Sie bitte auf den folgenden Link:',
    'email_reset_ttl' => 'Der Link ist 1 Stunde lang gültig.',
    'email_reset_ignore' => 'Wenn Sie keine Zurücksetzung des Passworts angefordert haben, ignorieren Sie bitte diese E-Mail.',
    'email_change_confirm_text' => 'In Ihrem Profil auf unserer Website wurde eine neue E-Mail-Adresse angegeben: :email. Damit sie die bisherige ersetzt, klicken Sie auf den folgenden Link:',
    'email_change_confirm_ignore' => 'Der Link ist einen Tag gültig und muss in dem Browser geöffnet werden, in dem Sie angemeldet sind. Wenn Sie die Adresse nicht geändert haben, ignorieren Sie diese E-Mail einfach.',
    'email_change_notice_text' => 'In Ihrem Profil wurde die Änderung der E-Mail-Adresse auf :email angefordert. An die neue Adresse wurde ein Bestätigungslink gesendet; bis er geöffnet wird, bleibt diese Adresse die Adresse Ihres Kontos.',
    'email_change_notice_action' => 'Wenn Sie das nicht waren, melden Sie sich an, brechen Sie die Änderung im Profil ab und ändern Sie Ihr Passwort:',

    // письма о событиях безопасности
    'security_subject_password_changed' => 'Passwort Ihres Kontos geändert',
    'security_text_password_changed' => 'Das Passwort Ihres Kontos wurde im Profil geändert.',
    'security_subject_password_reset' => 'Passwort Ihres Kontos zurückgesetzt',
    'security_text_password_reset' => 'Das Passwort Ihres Kontos wurde über den Link zur Wiederherstellung neu gesetzt.',
    'security_subject_two_factor_enabled' => 'Anmeldebestätigung aktiviert',
    'security_text_two_factor_enabled' => 'Für Ihr Konto wurde die Anmeldebestätigung mit einem Code aus der App aktiviert.',
    'security_subject_two_factor_disabled' => 'Anmeldebestätigung deaktiviert',
    'security_text_two_factor_disabled' => 'Für Ihr Konto wurde die Anmeldebestätigung mit einem Code aus der App deaktiviert. Zur Anmeldung genügt jetzt das Passwort.',
    'security_subject_backup_codes' => 'Neue Backup-Codes erstellt',
    'security_text_backup_codes' => 'Für Ihr Konto wurden neue Backup-Codes zur Anmeldebestätigung erstellt. Die bisherigen gelten nicht mehr.',
    'security_subject_social_linked' => 'Soziales Netzwerk verknüpft',
    'security_text_social_linked' => 'Die Anmeldung über :provider wurde mit Ihrem Konto verknüpft. Sie kann jetzt zur Anmeldung genutzt werden.',
    'security_subject_social_unlinked' => 'Soziales Netzwerk getrennt',
    'security_text_social_unlinked' => 'Die Anmeldung über :provider wurde von Ihrem Konto getrennt.',
    'security_subject_email_changed' => 'E-Mail Ihres Kontos geändert',
    'security_text_email_changed' => 'Die E-Mail-Adresse Ihres Kontos wurde in :email geändert. Nachrichten der Website gehen jetzt an die neue Adresse.',
    'security_when' => 'Wann: :time',
    'security_ip' => 'IP-Adresse: :ip',
    'security_not_you' => 'Wenn Sie das nicht waren, ändern Sie Ihr Passwort über diesen Link:',

    // страница «Безопасность»: журнал входов
    'security_title' => 'Sicherheit',
    'security_log_title' => 'Letzte Anmeldungen',
    'security_log_hint' => 'Wann, von wo und wie auf Ihr Konto zugegriffen wurde. Sehen Sie eine unbekannte Anmeldung, ändern Sie Ihr Passwort.',
    'security_log_empty' => 'Noch keine Einträge.',
    'security_col_date' => 'Datum',
    'security_col_event' => 'Ereignis',
    'security_col_method' => 'Methode',
    'security_col_ip' => 'IP-Adresse',
    'security_col_device' => 'Gerät',
    'security_device_unknown' => 'unbekanntes Gerät',
    'security_event_login' => 'Anmeldung',
    'security_event_login_failed' => 'Falsches Passwort',
    'security_event_two_factor_failed' => 'Falscher Bestätigungscode',
    'security_event_impersonate' => 'Anmeldung durch Administrator',
    'security_event_password_changed' => 'Passwortänderung',
    'security_method_password' => 'Passwort',
    'security_method_two_factor' => 'Passwort und Bestätigungscode',
    'security_method_social' => 'über :provider',
    'security_method_verify_email' => 'Link zur E-Mail-Bestätigung',
    'security_method_reset_password' => 'Link zur Passwortwiederherstellung',
    'security_method_profile' => 'im Profil',
    'security_method_manager' => 'aus dem Verwaltungsbereich der Website',

    // выйти на всех устройствах
    'security_subject_logout_everywhere' => 'Auf allen Geräten abgemeldet',
    'security_text_logout_everywhere' => 'Die Sitzungen Ihres Kontos wurden auf allen Geräten beendet, außer auf dem, von dem aus dies geschah.',
    'security_event_logout_everywhere' => 'Abmeldung auf allen Geräten',
    'security_logout_title' => 'Auf allen Geräten abmelden',
    'security_logout_hint' => 'Beendet alle Sitzungen Ihres Kontos außer dieser: Auf anderen Geräten ist eine neue Anmeldung nötig. Eine Passwortänderung bewirkt dasselbe.',
    'security_logout_submit' => 'Auf allen Geräten abmelden',
    'security_logout_done' => 'Die Sitzungen auf allen anderen Geräten wurden beendet.',
    'sessions_revoked' => 'Sie wurden abgemeldet: Die Sitzungen auf allen Geräten wurden beendet. Bitte melden Sie sich erneut an.',

    // QR-код при подключении второго фактора
    'two_factor_step_qr' => 'Fügen Sie das Konto hinzu: Scannen Sie den QR-Code mit der App. Am Telefon können Sie stattdessen auf den Link tippen, und ohne Scanner den Schlüssel von Hand eingeben.',
    'two_factor_qr_alt' => 'QR-Code für die Authenticator-App',

    // обязательный второй фактор для групп
    'two_factor_required' => 'Für Ihr Konto ist die Bestätigung der Anmeldung Pflicht. Aktivieren Sie sie, um die Website weiter zu nutzen.',
    'two_factor_required_cannot_disable' => 'Für Ihr Konto ist die Bestätigung der Anmeldung Pflicht und kann nicht ausgeschaltet werden.',
];
