<div class="border rounded-4 p-5">
    <h3 class="text-center">{lang 'auth.form_email_login_code_title'}</h3>
    <p class="text-center">{lang('auth.form_email_login_code_sent', ['email' => $email, 'minutes' => $minutes])|escape}</p>

    {* Тот же запрос, те же пределы: письмо уходит заново, прежняя ссылка и
       прежний код гаснут. *}
    <form class="text-center mt-3 mb-0 small" action="{route 'emailLoginRequest'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <input type="hidden" name="honeypot" value="">
        <input type="hidden" name="email" value="{$email|escape}">
        {if $redirect}
            <input type="hidden" name="redirect" value="{$redirect|escape}">
        {/if}
        <p class="form-message text-center d-none" pb-message></p>
        {lang 'auth.email_login_resend_prompt'}
        <button type="submit" class="btn btn-link text-dark p-0 align-baseline small">{lang 'auth.email_login_resend_submit'}</button>
    </form>

    <p class="text-center mt-3 mb-0">{lang 'auth.return_ro'} <a class="text-dark" href="{route 'pageLogin'}">{lang 'auth.log_in'}</a></p>
</div>
