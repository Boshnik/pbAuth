<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{lang('auth.email_change_confirm_text', ['email' => $email])|escape}</p>
    <p><a href="{$confirmUrl|escape}">{$confirmUrl|escape}</a></p>
    <p>{lang 'auth.email_change_confirm_ignore'}</p>
</body>
</html>
