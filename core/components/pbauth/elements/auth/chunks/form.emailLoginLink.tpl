{* Ссылка из письма. Три состояния: ссылка недействительна (неизвестна,
   просрочена или использована — одно сообщение), вход не состоялся по
   причине аккаунта, ссылка открыта не в том браузере — кнопка «Войти». *}
{if $link_invalid || $link_error}
    <div class="border rounded-4 p-5">
        <h3 class="text-center">{lang 'auth.form_email_login_link_title'}</h3>
        <p class="form-message text-center text-danger">{if $link_error}{$link_error|escape}{else}{lang 'auth.email_login_link_invalid'}{/if}</p>
        <p class="text-center mt-3 mb-0"><a class="text-dark" href="{route 'pageEmailLogin'}">{lang 'auth.email_login_request_new'}</a></p>
        <p class="text-center mt-2 mb-0">{lang 'auth.return_ro'} <a class="text-dark" href="{route 'pageLogin'}">{lang 'auth.log_in'}</a></p>
    </div>
{else}
    <form class="border rounded-4 p-5" action="{route 'emailLoginConfirm'}" method="post" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <input type="hidden" name="token" value="{$token|escape}">

        <h3 class="text-center">{lang 'auth.form_email_login_link_title'}</h3>
        <p class="text-center">{lang 'auth.form_email_login_link_text'}</p>

        <p class="form-message text-center d-none" pb-message></p>

        <button type="submit" class="btn btn-dark w-100">
            <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
            <span role="status">{lang 'auth.form_email_login_link_submit'}</span>
        </button>

        <p class="text-center mt-3 mb-0"><a class="text-dark" href="{route 'pageEmailLogin'}">{lang 'auth.email_login_request_new'}</a></p>
    </form>
{/if}
