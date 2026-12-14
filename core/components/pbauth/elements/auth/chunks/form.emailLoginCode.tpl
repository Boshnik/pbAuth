<div class="border rounded-4 p-5">
    <h3 class="text-center">{lang 'auth.form_email_login_code_title'}</h3>
    <p class="text-center">{lang('auth.form_email_login_code_sent', ['email' => $email, 'minutes' => $minutes])|escape}</p>

    {* Код принимается только в этом браузере: запрос запомнила его сессия. *}
    <form action="{route 'emailLoginCode'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">

        <p class="text-center small">{lang 'auth.form_email_login_code_hint'}</p>

        {if $success_message}
            <p class="form-message text-center text-success" pb-message>{$success_message|escape}</p>
        {elseif $error_message}
            <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
        {else}
            <p class="form-message text-center d-none" pb-message></p>
        {/if}

        <div class="form-group mb-3">
            <label class="mb-2" for="code">{lang 'auth.field_email_code'}</label>
            <input type="text" name="code" id="code" class="form-control text-center{if $errors.code} is-invalid{/if}"
                   inputmode="numeric" autocomplete="one-time-code" autofocus
                   placeholder="000000" maxlength="16" required>
            <span class="invalid-feedback" data-error="code">{$errors.code|escape}</span>
        </div>

        <button type="submit" class="btn btn-dark w-100">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.form_email_login_code_submit'}</span>
        </button>
    </form>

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
