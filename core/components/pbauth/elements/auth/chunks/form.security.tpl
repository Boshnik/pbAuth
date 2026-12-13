{if $success_message}
    <p class="form-message text-success" pb-message>{$success_message|escape}</p>
{elseif $error_message}
    <p class="form-message text-error text-danger" pb-message>{$error_message|escape}</p>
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
