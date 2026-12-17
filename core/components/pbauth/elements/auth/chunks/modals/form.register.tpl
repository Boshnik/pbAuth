<form class="border rounded-4 p-5" action="{route 'register'}" method="post" pb-form>
    <input type="hidden" name="_token" value="{csrf_token}">
    <input type="hidden" name="honeypot" value="">
    <input type="hidden" name="g-recaptcha-response" data-action="register" data-key="{'pbauth_recaptcha_public_key'|config}" value="">

    <h3 class="text-center">{lang 'auth.form_register_title'}</h3>
    <p class="text-center px-5">{lang 'auth.form_register_subtitle'}</p>

    {if $success_message}
        <p class="form-message text-center text-success" pb-message>{$success_message|escape}</p>
    {elseif $error_message}
        <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
    {else}
        <p class="form-message text-center d-none" pb-message></p>
    {/if}

    <div class="form-group mb-3">
        <label class="mb-2" for="modal_register_username">{lang 'auth.field_username'}</label>
        <input type="text" name="username" id="modal_register_username" class="form-control{if $errors.username} is-invalid{/if}" value="{$old_input.username|escape}" autocomplete="username" required>
        <span class="invalid-feedback" data-error="username">{$errors.username|escape}</span>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="modal_register_email">{lang 'auth.field_email'}</label>
        <input type="email" name="email" id="modal_register_email" class="form-control{if $errors.email} is-invalid{/if}" value="{$old_input.email|escape}" autocomplete="email" required>
        <span class="invalid-feedback" data-error="email">{$errors.email|escape}</span>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="modal_register_password">{lang 'auth.field_password'}</label>
        <input type="password" name="password" id="modal_register_password" class="form-control{if $errors.password} is-invalid{/if}" autocomplete="new-password" required>
        <span class="invalid-feedback" data-error="password">{$errors.password|escape}</span>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="modal_register_password_confirmation">{lang 'auth.field_confirm_password'}</label>
        <input type="password" name="password_confirmation" id="modal_register_password_confirmation" class="form-control" autocomplete="new-password" required>
        <span class="invalid-feedback" data-error="password_confirmation"></span>
    </div>

    <button type="submit" class="btn btn-dark w-100">
        <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
        <span role="status">{lang 'auth.form_register_submit'}</span>
    </button>

    <p class="text-center mt-3 mb-0 d-flex align-items-center justify-content-center gap-2">
        <span>{lang 'auth.login_prompt'}</span>
        <button type="button" class="text-dark btn btn-link p-0" data-bs-target="#authLogin" data-bs-toggle="modal">{lang 'auth.log_in'}</button>
    </p>

    {include 'file:auth/chunks/social.buttons.tpl'}
</form>