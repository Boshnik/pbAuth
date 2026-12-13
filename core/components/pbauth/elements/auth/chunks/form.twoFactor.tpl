{if $success_message}
    <p class="form-message text-success" pb-message>{$success_message|escape}</p>
{elseif $error_message}
    <p class="form-message text-error text-danger" pb-message>{$error_message|escape}</p>
{/if}

{if $backup_codes}
    {* Показываются ровно один раз - после включения или перевыпуска. *}
    <div class="border border-warning rounded-4 p-4 mb-4">
        <h5>{lang 'auth.two_factor_codes_title'}</h5>
        <p class="mb-3 small">{lang 'auth.two_factor_codes_warning'}</p>
        <ul class="list-unstyled font-monospace mb-0">
            {foreach $backup_codes as $code}
                <li>{$code|escape}</li>
            {/foreach}
        </ul>
    </div>
{/if}

{if $two_factor_on}

    <div class="border rounded-4 p-4 mb-4">
        <h4>{lang 'auth.two_factor_settings_title'}</h4>
        <p class="text-success mb-2">{lang 'auth.two_factor_is_on'}</p>
        <p class="small mb-0">{lang 'auth.two_factor_codes_left'}: {$backup_codes_left|escape}</p>
    </div>

    <form class="border rounded-4 p-4 mb-4" action="{route 'twoFactorBackupCodes'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <h5>{lang 'auth.two_factor_regenerate_title'}</h5>
        <p class="small">{lang 'auth.two_factor_regenerate_hint'}</p>
        {* Подтверждение - паролем или кодом. Кто завёлся соцсетью, пароля не
           знает: ему только код. *}
        <p class="small text-muted">{if $passwordless}{lang 'auth.two_factor_confirm_hint_code'}{else}{lang 'auth.two_factor_confirm_hint'}{/if}</p>
        {if !$passwordless}
        <div class="form-group mb-3">
            <label class="mb-2" for="regen_password">{lang 'auth.field_current_password'}</label>
            <input type="password" name="password" id="regen_password" class="form-control{if $errors.password} is-invalid{/if}" autocomplete="current-password">
            <span class="invalid-feedback" data-error="password">{$errors.password|escape}</span>
        </div>
        {/if}
        <div class="form-group mb-3">
            <label class="mb-2" for="regen_code">{lang 'auth.field_two_factor_code'}</label>
            <input type="text" name="code" id="regen_code" class="form-control{if $errors.code} is-invalid{/if}"
                   autocomplete="one-time-code" maxlength="12"{if $passwordless} required{/if}>
            <span class="invalid-feedback" data-error="code">{$errors.code|escape}</span>
        </div>
        <button type="submit" class="btn btn-outline-dark">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.two_factor_regenerate_submit'}</span>
        </button>
    </form>

    {if $two_factor_required}
    {* Группа обязана держать второй фактор включённым - кнопки нет, а
       контроллер откажет и на присланную форму. *}
    <p class="small text-muted mb-0">{lang 'auth.two_factor_required_cannot_disable'}</p>
    {else}
    <form class="border border-danger rounded-4 p-4" action="{route 'twoFactorDisable'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <h5>{lang 'auth.two_factor_disable_title'}</h5>
        <p class="small">{lang 'auth.two_factor_disable_hint'}</p>
        {* Подтверждение - паролем или кодом. Кто завёлся соцсетью, пароля не
           знает: ему только код. *}
        <p class="small text-muted">{if $passwordless}{lang 'auth.two_factor_confirm_hint_code'}{else}{lang 'auth.two_factor_confirm_hint'}{/if}</p>
        {if !$passwordless}
        <div class="form-group mb-3">
            <label class="mb-2" for="disable_password">{lang 'auth.field_current_password'}</label>
            <input type="password" name="password" id="disable_password" class="form-control{if $errors.password} is-invalid{/if}" autocomplete="current-password">
            <span class="invalid-feedback" data-error="password">{$errors.password|escape}</span>
        </div>
        {/if}
        <div class="form-group mb-3">
            <label class="mb-2" for="disable_code">{lang 'auth.field_two_factor_code'}</label>
            <input type="text" name="code" id="disable_code" class="form-control{if $errors.code} is-invalid{/if}"
                   autocomplete="one-time-code" maxlength="12"{if $passwordless} required{/if}>
            <span class="invalid-feedback" data-error="code">{$errors.code|escape}</span>
        </div>
        <button type="submit" class="btn btn-danger">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.two_factor_disable_submit'}</span>
        </button>
    </form>
    {/if}

{else}

    <form class="border rounded-4 p-4" action="{route 'twoFactorEnable'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">

        <h4>{lang 'auth.two_factor_settings_title'}</h4>
        {if $two_factor_required}
            <p class="text-danger" role="alert">{lang 'auth.two_factor_required'}</p>
        {/if}
        <p>{lang 'auth.two_factor_setup_intro'}</p>

        <ol class="mb-4">
            <li class="mb-3">
                {lang 'auth.two_factor_step_app'}
            </li>
            <li class="mb-3">
                {if $otpauth_qr}{lang 'auth.two_factor_step_qr'}{else}{lang 'auth.two_factor_step_secret'}{/if}
                {* QR рисуется сервером прямо в странице (Support\QrCode): никаких
                   запросов наружу и адреса-картинки с секретом. Путь - одни
                   буквы и цифры. Ссылка и ключ остаются запасным путём: на
                   телефоне ссылка открывает приложение сама, на компьютере ключ
                   вводят руками - он разбит по четыре знака. *}
                {if $otpauth_qr}
                    <div class="mt-2 mb-2">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 {$otpauth_qr.view|escape} {$otpauth_qr.view|escape}"
                             width="{$otpauth_qr.size|escape}" height="{$otpauth_qr.size|escape}" shape-rendering="crispEdges" style="max-width:100%;height:auto"
                             role="img" aria-label="{lang 'auth.two_factor_qr_alt'}" data-pbauth-totp-qr>
                            <rect width="{$otpauth_qr.view|escape}" height="{$otpauth_qr.view|escape}" fill="#fff"/>
                            <path fill="#000" d="{$otpauth_qr.path|escape}"/>
                        </svg>
                    </div>
                {/if}
                <p class="mt-2 mb-1">
                    <a href="{$otpauth_uri|escape}" data-pbauth-totp-uri="{$otpauth_uri|escape}">{lang 'auth.two_factor_open_app'}</a>
                </p>
                <p class="font-monospace border rounded p-2 mb-0 d-inline-block">{$secret_readable|escape}</p>
            </li>
            <li>
                {lang 'auth.two_factor_step_code'}
            </li>
        </ol>

        <div class="form-group mb-3">
            <label class="mb-2" for="code">{lang 'auth.field_code'}</label>
            <input type="text" name="code" id="code" class="form-control{if $errors.code} is-invalid{/if}"
                   inputmode="numeric" autocomplete="one-time-code" placeholder="000000" maxlength="6" required>
            <span class="invalid-feedback" data-error="code">{$errors.code|escape}</span>
        </div>

        <button type="submit" class="btn btn-dark">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.two_factor_enable_submit'}</span>
        </button>
    </form>

{/if}
