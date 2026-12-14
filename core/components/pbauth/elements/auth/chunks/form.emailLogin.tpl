<form class="border rounded-4 p-5" action="{route 'emailLoginRequest'}" method="post" pb-form>
    <input type="hidden" name="_token" value="{csrf_token}">
    <input type="hidden" name="honeypot" value="">
    {if $redirect}
        <input type="hidden" name="redirect" value="{$redirect|escape}">
    {/if}

    <h3 class="text-center">{lang 'auth.form_email_login_title'}</h3>
    <p class="text-center">{lang 'auth.form_email_login_subtitle'}</p>

    {if $success_message}
        <p class="form-message text-center text-success" pb-message>{$success_message|escape}</p>
    {elseif $error_message}
        <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
    {else}
        <p class="form-message text-center d-none" pb-message></p>
    {/if}

    <div class="form-group mb-3">
        <label class="mb-2" for="email">{lang 'auth.field_email'}</label>
        <input type="email" name="email" id="email" class="form-control{if $errors.email} is-invalid{/if}" value="{$old_input.email|escape}" placeholder="email@example.com" autocomplete="email" required>
        <span class="invalid-feedback" data-error="email">{$errors.email|escape}</span>
    </div>

    <button type="submit" class="btn btn-dark w-100">
        <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
        <span role="status">{lang 'auth.form_email_login_submit'}</span>
    </button>

    <p class="text-center mt-3 mb-0">{lang 'auth.return_ro'} <a class="text-dark" href="{route 'pageLogin'}">{lang 'auth.log_in'}</a></p>
</form>
