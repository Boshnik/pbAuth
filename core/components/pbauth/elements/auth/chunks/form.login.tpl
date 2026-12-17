<form class="border rounded-4 p-5" action="{route 'login'}" method="post" pb-form>
    <input type="hidden" name="_token" value="{csrf_token}">
    <input type="hidden" name="honeypot" value="">
    {if $redirect}
        <input type="hidden" name="redirect" value="{$redirect|escape}">
    {/if}

    <h3 class="text-center">{lang 'auth.form_login_title'}</h3>
    <p class="text-center px-5">{lang 'auth.form_login_subtitle'}</p>

    {if $kicked_message}
        <p class="form-message text-center text-warning">{$kicked_message|escape}</p>
    {/if}

    {if $success_message}
        <p class="form-message text-center text-success" pb-message>{$success_message|escape}</p>
    {elseif $error_message}
        <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
    {else}
        <p class="form-message text-center d-none" pb-message></p>
    {/if}

    <div class="form-group mb-3">
        <label class="mb-2" for="username">{lang 'auth.field_login'}</label>
        <input type="text" name="username" id="username" class="form-control{if $errors.username} is-invalid{/if}" value="{$old_input.username|escape}" autocomplete="username webauthn" required>
        <span class="invalid-feedback" data-error="username">{$errors.username|escape}</span>
    </div>

    <div class="form-group mb-3">
        <div class="d-flex align-items-center justify-content-between mb-2">
            <label for="password">{lang 'auth.field_password'}</label>
            <a class="text-dark" href="{route 'pageForgotPassword'}">{lang 'auth.forgot_password'}</a>
        </div>
        <input type="password" name="password" id="password" class="form-control{if $errors.password} is-invalid{/if}" autocomplete="current-password" required>
        <span class="invalid-feedback" data-error="password">{$errors.password|escape}</span>
    </div>

    <div class="form-group mb-3 form-check">
        <input type="checkbox" name="remember" id="remember" class="form-check-input">
        <label for="remember" class="form-check-label">{lang 'auth.remember'}</label>
    </div>

    <button type="submit" class="btn btn-dark w-100">
        <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display: none" aria-hidden="true"></span>
        <span role="status">{lang 'auth.form_login_submit'}</span>
    </button>

    {* Вход ключом доступа: кнопку показывает passkeys.js, если браузер
       умеет ключи. Логин и пароль для него не нужны. *}
    {if $passkeys_available?}
        <button type="button" class="btn btn-outline-dark w-100 mt-3" data-passkey-login hidden data-passkey-conditional
                data-options="{route 'passkeyLoginOptions'}" data-submit="{route 'passkeyLogin'}"
                data-msg-cancelled="{lang('auth.passkey_login_cancelled')|escape}"
                data-msg-failed="{lang('auth.passkey_login_failed')|escape}">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display: none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.passkey_login_button'}</span>
        </button>
        <script src="{$passkeys_script|escape}" defer></script>
    {/if}

    {* Вход из письма: ссылка есть, только когда возможность включена. *}
    {if $email_login_available}
        <p class="text-center mt-3 mb-0"><a class="text-dark" href="{route 'pageEmailLogin'}">{lang 'auth.email_login_link'}</a></p>
    {/if}

    <p class="text-center mt-3 mb-0">{lang 'auth.signup_prompt'} <a class="text-dark" href="{route 'pageRegister'}">{lang 'auth.sign_up'}</a></p>
    <p class="text-center mt-2 mb-0 small">{lang 'auth.resend_prompt'} <a class="text-dark" href="{route 'pageResendVerification'}">{lang 'auth.resend_link'}</a></p>

    {include 'file:auth/chunks/social.buttons.tpl'}
</form>