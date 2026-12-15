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
                        </tr>
                    </thead>
                    <tbody>
                        {foreach $trusted_devices as $device}
                            <tr>
                                <td>{$device.device|escape}{if $device.current} <span class="badge text-bg-light">{lang 'auth.security_trusted_current'}</span>{/if}</td>
                                <td class="text-nowrap">{$device.added|escape}</td>
                                <td class="text-nowrap">{$device.used|escape}</td>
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

{if $logout_everywhere}
    <form class="border border-danger rounded-4 p-4" action="{route 'logoutEverywhere'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <h5>{lang 'auth.security_logout_title'}</h5>
        <p class="small">{lang 'auth.security_logout_hint'}</p>
        <button type="submit" class="btn btn-danger">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.security_logout_submit'}</span>
        </button>
    </form>
{/if}
