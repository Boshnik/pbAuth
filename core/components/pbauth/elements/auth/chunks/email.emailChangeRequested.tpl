<html>
<body>
{switch $modx->config.cultureKey}
{case 'ru'}
    <p>Здравствуйте, {$username|escape}!</p>
    <p>В вашем профиле запрошена смена почты на {$email|escape}. На новый адрес ушло письмо со ссылкой; до перехода по ней почтой аккаунта остаётся этот адрес.</p>
    <p>Если это были не вы, войдите в аккаунт, отмените смену в профиле и смените пароль:</p>
    <p><a href="{$profileUrl|escape}">{$profileUrl|escape}</a></p>
{case 'de'}
    <p>Hallo, {$username|escape}!</p>
    <p>In Ihrem Profil wurde die Änderung der E-Mail-Adresse auf {$email|escape} angefordert. An die neue Adresse wurde ein Bestätigungslink gesendet; bis er geöffnet wird, bleibt diese Adresse die Adresse Ihres Kontos.</p>
    <p>Wenn Sie das nicht waren, melden Sie sich an, brechen Sie die Änderung im Profil ab und ändern Sie Ihr Passwort:</p>
    <p><a href="{$profileUrl|escape}">{$profileUrl|escape}</a></p>
{case 'uk'}
    <p>Вітаємо, {$username|escape}!</p>
    <p>У вашому профілі запитано зміну пошти на {$email|escape}. На нову адресу надіслано лист із посиланням; доки за ним не перейдуть, поштою акаунта залишається ця адреса.</p>
    <p>Якщо це були не ви, увійдіть в акаунт, скасуйте зміну в профілі та змініть пароль:</p>
    <p><a href="{$profileUrl|escape}">{$profileUrl|escape}</a></p>
{default}
    <p>Hello, {$username|escape}!</p>
    <p>A change of your account email to {$email|escape} was requested. A confirmation link was sent to the new address; until it is opened, this address remains your account email.</p>
    <p>If this was not you, sign in, cancel the change in your profile and change your password:</p>
    <p><a href="{$profileUrl|escape}">{$profileUrl|escape}</a></p>
{/switch}
</body>
</html>
