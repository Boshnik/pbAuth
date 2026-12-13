<!doctype html>
<html lang="en">
<head>
    <title>{$title|escape} | {'site_name'|config}</title>
    <meta charset="{'modx_charset'|config}">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="description" content="">
    <base href="{'site_url'|config}"/>

    {*bootstrap*}
    <link href="//cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <script async src="//cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

    {*ReCAPTCHA*}
    {set $captcha_public_key = 'pbauth_recaptcha_public_key'|config}
    {if $captcha_public_key}
        <script src="https://www.google.com/recaptcha/api.js?render={$captcha_public_key|escape}"></script>
    {/if}
</head>
<body>

{include 'file:auth/chunks/impersonate.banner'}

<section class="section-auth">
    <div class="container">
        {block 'content'}
            <div class="row">
                <div class="col-12 col-md-5 mx-auto my-5">
                    {set $chunkPath = 'file:auth/chunks/' ~ $form}
                    {include $chunkPath}
                </div>
            </div>
        {/block}
    </div>
</section>

</body>
</html>