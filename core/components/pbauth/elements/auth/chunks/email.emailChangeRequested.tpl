<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{lang('auth.email_change_notice_text', ['email' => $email])|escape}</p>
    <p>{lang 'auth.email_change_notice_action'}</p>
    <p><a href="{$profileUrl|escape}">{$profileUrl|escape}</a></p>
</body>
</html>
