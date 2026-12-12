<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{lang 'auth.email_reset_text'}</p>
    <p><a href="{$link|escape}">{$link|escape}</a></p>
    <p>{lang 'auth.email_reset_ttl'}</p>
    <p>{lang 'auth.email_reset_ignore'}</p>
</body>
</html>
