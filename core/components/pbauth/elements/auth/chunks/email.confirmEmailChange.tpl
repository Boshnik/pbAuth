<html>
<body>
{switch $modx->config.cultureKey}
{case 'ru'}
    <p>Здравствуйте, {$username|escape}!</p>
    <p>В профиле на нашем сайте указан новый адрес почты: {$email|escape}. Чтобы он заменил прежний, перейдите по ссылке:</p>
    <p><a href="{$confirmUrl|escape}">{$confirmUrl|escape}</a></p>
    <p>Ссылка действует сутки и открывается в браузере, где вы вошли в аккаунт. Если адрес меняли не вы, просто проигнорируйте это письмо.</p>
{case 'de'}
    <p>Hallo, {$username|escape}!</p>
    <p>In Ihrem Profil auf unserer Website wurde eine neue E-Mail-Adresse angegeben: {$email|escape}. Damit sie die bisherige ersetzt, klicken Sie auf den folgenden Link:</p>
    <p><a href="{$confirmUrl|escape}">{$confirmUrl|escape}</a></p>
    <p>Der Link ist einen Tag gültig und muss in dem Browser geöffnet werden, in dem Sie angemeldet sind. Wenn Sie die Adresse nicht geändert haben, ignorieren Sie diese E-Mail einfach.</p>
{case 'uk'}
    <p>Вітаємо, {$username|escape}!</p>
    <p>У профілі на нашому сайті вказано нову адресу пошти: {$email|escape}. Щоб вона замінила попередню, перейдіть за посиланням:</p>
    <p><a href="{$confirmUrl|escape}">{$confirmUrl|escape}</a></p>
    <p>Посилання діє добу і відкривається в браузері, де ви увійшли в акаунт. Якщо адресу змінювали не ви, просто проігноруйте цей лист.</p>
{default}
    <p>Hello, {$username|escape}!</p>
    <p>A new email address was entered in your profile on our website: {$email|escape}. To replace your current address with it, follow the link:</p>
    <p><a href="{$confirmUrl|escape}">{$confirmUrl|escape}</a></p>
    <p>The link is valid for one day and must be opened in the browser where you are signed in. If you did not change the address, simply ignore this email.</p>
{/switch}
</body>
</html>
