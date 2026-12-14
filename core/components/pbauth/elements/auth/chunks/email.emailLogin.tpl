<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{lang 'auth.email_login_text'}</p>
    <p><a href="{$link|escape}">{$link|escape}</a></p>
    <p>{lang 'auth.email_login_code_label'}: <strong>{$code|escape}</strong></p>
    <p>{lang('auth.email_login_ttl', ['minutes' => $minutes])|escape}</p>
    <p>{lang 'auth.email_login_ignore'}</p>
</body>
</html>
