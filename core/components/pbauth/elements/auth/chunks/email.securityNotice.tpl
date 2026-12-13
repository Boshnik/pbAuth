<html>
<body>
    <p>{lang('auth.email_greeting', ['username' => $username])|escape}</p>
    <p>{$text|escape}</p>
    <p>{lang('auth.security_when', ['time' => $time])|escape}{if $ip}<br>{lang('auth.security_ip', ['ip' => $ip])|escape}{/if}</p>
    <p>{lang 'auth.security_not_you'}</p>
    <p><a href="{$forgotUrl|escape}">{$forgotUrl|escape}</a></p>
</body>
</html>
