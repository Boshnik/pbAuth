<div class="border rounded-4 p-5">
    <h3 class="text-center">{lang 'auth.verify_email_title'}</h3>

    {if $verify_invalid}
        <p class="form-message text-center text-danger">{lang 'auth.verify_email_invalid'}</p>
        <p class="text-center mt-3 mb-0"><a class="btn btn-dark w-100" href="{route 'pageResendVerification'}">{lang 'auth.resend_link'}</a></p>
    {else}
        <p class="text-center">{lang 'auth.verify_email_confirm_subtitle'}</p>

        {if $error_message}
            <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
        {else}
            <p class="form-message text-center d-none" pb-message></p>
        {/if}

        <form action="{route 'verifyEmailConfirm'}" method="post" pb-form>
            <input type="hidden" name="_token" value="{csrf_token}">
            <input type="hidden" name="token" value="{$token|escape}">
            <button type="submit" class="btn btn-dark w-100">
                <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
                <span role="status">{lang 'auth.verify_email_confirm_submit'}</span>
            </button>
        </form>
    {/if}
</div>
