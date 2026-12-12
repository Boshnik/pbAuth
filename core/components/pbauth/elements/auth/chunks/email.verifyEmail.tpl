<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{lang 'auth.email_verify_text'}</p>
    <p><a href="{$verifyUrl|escape}">{$verifyUrl|escape}</a></p>
    <p>{lang 'auth.email_verify_ignore'}</p>
</body>
</html>
