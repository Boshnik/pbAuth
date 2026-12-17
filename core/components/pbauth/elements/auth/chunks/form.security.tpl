{if $success_message}
    <p class="form-message text-success" pb-message>{$success_message|escape}</p>
{elseif $error_message}
    <p class="form-message text-error text-danger" pb-message>{$error_message|escape}</p>
{/if}

{if $password_leaked}
    {* Пароль этого входа нашёлся в утечках (Support\PasswordLeak). *}
    <div class="alert alert-warning border-warning rounded-4 p-4 mb-4" role="alert">
        <h5 class="alert-heading">{lang 'auth.password_leak_warning_title'}</h5>
        <p>{lang 'auth.password_leak_warning_text'}</p>
        <a class="btn btn-warning" href="{route 'pageChangePassword'}">{lang 'auth.password_leak_warning_link'}</a>
    </div>
{/if}

{if $log_enabled}
    <div class="border rounded-4 p-4 mb-4">
        <h4>{lang 'auth.security_log_title'}</h4>
        <p class="small text-muted">{lang 'auth.security_log_hint'}</p>
        {if $entries}
            {* Всё ниже, кроме подписей, - из базы, а устройство и вовсе
               прислал клиент: печать только экранированная. *}
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">{lang 'auth.security_col_date'}</th>
                            <th scope="col">{lang 'auth.security_col_event'}</th>
                            <th scope="col">{lang 'auth.security_col_method'}</th>
                            <th scope="col">{lang 'auth.security_col_ip'}</th>
                            <th scope="col">{lang 'auth.security_col_device'}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $entries as $entry}
                            <tr{if $entry.failed} class="text-danger"{/if}>
                                <td class="text-nowrap">{$entry.date|escape}</td>
                                <td>{$entry.event|escape}</td>
                                <td>{$entry.method|escape}</td>
                                <td class="font-monospace small">{$entry.ip|escape}</td>
                                <td>{$entry.device|escape}</td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
        {else}
            <p class="mb-0">{lang 'auth.security_log_empty'}</p>
        {/if}
    </div>
{/if}

{if $trust_enabled}
    <div class="border rounded-4 p-4 mb-4">
        <h4>{lang 'auth.security_trusted_title'}</h4>
        <p class="small text-muted">{lang 'auth.security_trusted_hint'}</p>
        {if $trusted_devices}
            <p class="mb-2">{lang('auth.security_trusted_count', ['count' => $trusted_count])|escape}</p>
            {* Устройство - разбор User-Agent, присланного клиентом: печать
               только экранированная. *}
            <div class="table-responsive mb-3">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">{lang 'auth.security_col_device'}</th>
                            <th scope="col">{lang 'auth.security_trusted_col_added'}</th>
                            <th scope="col">{lang 'auth.security_trusted_col_used'}</th>
                            <th scope="col"></th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $trusted_devices as $device}
                            <tr>
                                <td>{$device.device|escape}{if $device.current} <span class="badge text-bg-light">{lang 'auth.security_trusted_current'}</span>{/if}</td>
                                <td class="text-nowrap">{$device.added|escape}</td>
                                <td class="text-nowrap">{$device.used|escape}</td>
                                <td class="text-end">
                                    {if $device.id?}
                                        <form action="{route 'removeTrustedDevice'}" method="post" pb-form class="m-0">
                                            <input type="hidden" name="_token" value="{csrf_token}">
                                            <input type="hidden" name="id" value="{$device.id|escape}">
                                            <button type="submit" class="btn btn-sm btn-outline-danger">{lang 'auth.security_trusted_remove_submit'}</button>
                                        </form>
                                    {/if}
                                </td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
            <form action="{route 'forgetTrustedDevices'}" method="post" pb-form>
                <input type="hidden" name="_token" value="{csrf_token}">
                <button type="submit" class="btn btn-outline-danger">
                    <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
                    <span role="status">{lang 'auth.security_trusted_forget_submit'}</span>
                </button>
            </form>
        {else}
            <p class="mb-0">{lang 'auth.security_trusted_empty'}</p>
        {/if}
    </div>
{/if}

{if $passkeys_enabled?}
    {* Ключи доступа. Добавляет и удаляет их passkeys.js: ответ браузера
       собирает только он. Форма добавления спрятана, пока скрипт не
       убедится, что браузер умеет ключи. Имя ключа дал человек - печать
       только экранированная. *}
    <div class="border rounded-4 p-4 mb-4" data-passkeys
         data-msg-cancelled="{lang('auth.passkeys_cancelled')|escape}"
         data-msg-exists="{lang('auth.passkeys_exists')|escape}"
         data-msg-failed="{lang('auth.passkeys_failed')|escape}">
        <h4>{lang 'auth.passkeys_title'}</h4>
        <p class="small text-muted">{lang 'auth.passkeys_hint'}</p>
        <p class="form-message d-none" pb-message></p>
        {if $passkeys}
            <div class="table-responsive mb-3">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">{lang 'auth.passkeys_col_name'}</th>
                            <th scope="col">{lang 'auth.passkeys_col_added'}</th>
                            <th scope="col">{lang 'auth.passkeys_col_used'}</th>
                            <th scope="col"></th>
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $passkeys as $passkey}
                            <tr>
                                <td>{$passkey.name|escape}{if $passkey.synced} <span class="badge text-bg-light">{lang 'auth.passkeys_synced'}</span>{/if}</td>
                                <td class="text-nowrap">{$passkey.added|escape}</td>
                                <td class="text-nowrap">{if $passkey.used}{$passkey.used|escape}{else}{lang 'auth.passkeys_never_used'}{/if}</td>
                                <td class="text-end text-nowrap">
                                    <form action="{route 'passkeyRename'}" method="post" data-passkey-rename class="d-inline"
                                          data-prompt="{lang('auth.passkeys_rename_prompt')|escape}"
                                          data-current="{$passkey.name|escape}">
                                        <input type="hidden" name="_token" value="{csrf_token}">
                                        <input type="hidden" name="id" value="{$passkey.id|escape}">
                                        <button type="submit" class="btn btn-sm btn-outline-secondary">{lang 'auth.passkeys_rename_submit'}</button>
                                    </form>
                                    <form action="{route 'passkeyDelete'}" method="post" data-passkey-delete class="d-inline"
                                          data-confirm="{lang('auth.passkeys_delete_confirm', ['name' => $passkey.name])|escape}">
                                        <input type="hidden" name="_token" value="{csrf_token}">
                                        <input type="hidden" name="id" value="{$passkey.id|escape}">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">{lang 'auth.passkeys_delete_submit'}</button>
                                    </form>
                                </td>
                            </tr>
                        {/foreach}
                    </tbody>
                </table>
            </div>
        {else}
            <p>{lang 'auth.passkeys_empty'}</p>
        {/if}
        {if $passkeys_can_add}
            <form action="{route 'passkeyRegister'}" method="post" data-passkey-register data-options="{route 'passkeyRegisterOptions'}" hidden>
                <input type="hidden" name="_token" value="{csrf_token}">
                <h5>{lang 'auth.passkeys_add_title'}</h5>
                <div class="form-group mb-3">
                    <label class="mb-2" for="passkey_name">{lang 'auth.passkeys_name_label'}</label>
                    <input type="text" name="name" id="passkey_name" class="form-control" maxlength="64" placeholder="{lang('auth.passkeys_name_placeholder')|escape}">
                    <span class="invalid-feedback" data-error="name"></span>
                </div>
                {if $passkeys_password}
                    <div class="form-group mb-3">
                        <label class="mb-2" for="passkey_password">{lang 'auth.field_current_password'}</label>
                        <input type="password" name="password" id="passkey_password" class="form-control" autocomplete="current-password">
                        <span class="invalid-feedback" data-error="password"></span>
                    </div>
                {/if}
                {if $passkeys_code}
                    <div class="form-group mb-3">
                        <label class="mb-2" for="passkey_code">{if $passkeys_password}{lang 'auth.passkeys_code_or_label'}{else}{lang 'auth.passkeys_code_label'}{/if}</label>
                        <input type="text" name="code" id="passkey_code" class="form-control" inputmode="numeric" autocomplete="one-time-code">
                        <span class="invalid-feedback" data-error="code"></span>
                    </div>
                {/if}
                {if !$passkeys_password && !$passkeys_code}
                    <p class="small text-muted">{lang('auth.passkeys_fresh_hint', ['minutes' => $passkeys_fresh_minutes])|escape}</p>
                {/if}
                <button type="submit" class="btn btn-success">
                    <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
                    <span role="status">{lang 'auth.passkeys_add_submit'}</span>
                </button>
            </form>
            <p class="small text-muted mb-0" data-passkey-unsupported hidden>{lang 'auth.passkeys_unsupported'}</p>
        {else}
            <p class="small mb-0">{lang('auth.passkeys_limit', ['limit' => $passkeys_limit])|escape}</p>
        {/if}
    </div>
    <script src="{$passkeys_script|escape}" defer></script>
{/if}

{if $logout_everywhere}
    <form class="border border-danger rounded-4 p-4 mb-4" action="{route 'logoutEverywhere'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <h5>{lang 'auth.security_logout_title'}</h5>
        <p class="small">{lang 'auth.security_logout_hint'}</p>
        <button type="submit" class="btn btn-danger">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.security_logout_submit'}</span>
        </button>
    </form>
{/if}

{if $account_deletion_enabled?}
    <form class="border border-danger rounded-4 p-4" action="{route 'deleteAccount'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <h5 class="text-danger">{lang 'auth.account_delete_title'}</h5>
        <p class="small text-muted">{lang 'auth.account_delete_hint'}</p>
        <p class="form-message d-none" pb-message></p>
        {if $account_deletion_password?}
            <div class="form-group mb-3">
                <label class="mb-2" for="delete_account_password">{lang 'auth.field_current_password'}</label>
                <input type="password" name="password" id="delete_account_password" class="form-control" autocomplete="current-password">
                <span class="invalid-feedback" data-error="password"></span>
            </div>
        {/if}
        {if $account_deletion_code?}
            <div class="form-group mb-3">
                <label class="mb-2" for="delete_account_code">{if $account_deletion_password?}{lang 'auth.passkeys_code_or_label'}{else}{lang 'auth.passkeys_code_label'}{/if}</label>
                <input type="text" name="code" id="delete_account_code" class="form-control" inputmode="numeric" autocomplete="one-time-code">
                <span class="invalid-feedback" data-error="code"></span>
            </div>
        {/if}
        {if !$account_deletion_password? && !$account_deletion_code?}
            <p class="small text-muted">{lang('auth.account_delete_fresh_hint', ['minutes' => $account_deletion_fresh_minutes])|escape}</p>
        {/if}
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="confirm" value="1" id="delete_account_confirm" required>
            <label class="form-check-label" for="delete_account_confirm">{lang 'auth.account_delete_checkbox'}</label>
            <span class="invalid-feedback" data-error="confirm"></span>
        </div>
        <button type="submit" class="btn btn-danger">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.account_delete_submit'}</span>
        </button>
    </form>
{/if}
