{* modUser полей профиля не отдаёт - $modx->user->email и остальные всегда
   null, - поэтому форма читает их с профиля. *}
{set $up = $modx->user->Profile}
{set $photo = ($up->photo ?: '')|trim}
{set $avatar = $photo ?: $modx->user->getGravatar()}
<form action="{route 'updateProfile'}" method="post" class="border rounded-4 p-5" id="auth-profile" enctype="multipart/form-data" pb-form data-noclear>
    <input type="hidden" name="_token" value="{csrf_token}">
    <input type="hidden" name="honeypot" value="">
    {* Намерение, а не путь. Прежде сюда печатался текущий путь к аватару, и
       «Удалить» его обнуляло, - значит путь можно было и подменить присланным,
       а `fromArray()` писал присланное в профиль. Теперь поле отвечает на один
       вопрос: удалить ли картинку. Что поставить вместо неё, решает сервер. *}
    <input type="hidden" name="delete_photo" value="">

    <h3 class="text-center">{lang 'auth.form_profile_title'}</h3>

    {if $email_change.message.type == 'success'}
        <p class="form-message text-center text-success">{$email_change.message.text|escape}</p>
    {elseif $email_change.message}
        <p class="form-message text-center text-danger">{$email_change.message.text|escape}</p>
    {/if}

    {if $success_message}
        <p class="form-message text-center text-success" pb-message>{$success_message|escape}</p>
    {elseif $error_message}
        <p class="form-message text-center text-error text-danger" pb-message>{$error_message|escape}</p>
    {else}
        <p class="form-message text-center d-none" pb-message></p>
    {/if}

    <div class="form-group mb-3">
        <div class="d-flex flex-column align-items-center gap-2 text-dark">
            <div class="avatar d-flex align-items-center justify-content-center rounded-5 bg-secondary-subtle overflow-hidden">
                <img src="{$avatar|escape}" width="64" height="64" id="auth-photo" alt="{$modx->user->username|escape}">
            </div>
            <div class="d-flex flex-column mt-2">
                {* Кнопка поднимает отметку удаления, а не стирает путь: путь в
                   форме больше не ездит. *}
                {if $photo}
                    <button type="button" class="btn btn-sm btn-danger" onclick="document.querySelector('#auth-profile [name=delete_photo]').value = '1';document.querySelector('#auth-newphoto').style='';this.remove()">{lang 'auth.delete_photo'}</button>
                {/if}
                <input type="file" name="newphoto" class="form-control" id="auth-newphoto"{if $photo} style="display:none"{/if}>
                <span class="invalid-feedback" data-error="newphoto">{$errors.newphoto|escape}</span>
            </div>
        </div>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="username">{lang 'auth.field_username'}</label>
        <input type="text" name="username" id="username" class="form-control{if $errors.username} is-invalid{/if}" value="{($old_input.username ?: $modx->user->username)|escape}" required>
        <span class="invalid-feedback" data-error="username">{$errors.username|escape}</span>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="fullname">{lang 'auth.field_fullname'}</label>
        <input type="text" name="fullname" id="fullname" class="form-control{if $errors.fullname} is-invalid{/if}" value="{($old_input.fullname ?: $up->fullname)|escape}">
        <span class="invalid-feedback" data-error="fullname">{$errors.fullname|escape}</span>
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="email">{lang 'auth.field_email'}</label>
        <input type="email" name="email" id="email" class="form-control{if $errors.email} is-invalid{/if}" value="{($old_input.email ?: $up->email)|escape}" required>
        <span class="invalid-feedback" data-error="email">{$errors.email|escape}</span>
        {* Новая почта не применяется сразу: она ждёт перехода по ссылке из
           письма. Пока ждёт, в поле остаётся прежняя. *}
        {if $email_change.pending}
            <small class="form-text text-muted d-block mt-1">{lang('auth.email_change_pending', ['email' => $email_change.pending.email])|escape}</small>
        {/if}
    </div>

    <div class="form-group mb-3">
        <label class="mb-2" for="phone">{lang 'auth.field_phone'}</label>
        <input type="text" name="phone" id="phone" class="form-control{if $errors.phone} is-invalid{/if}" value="{($old_input.phone ?: $up->phone)|escape}">
        <span class="invalid-feedback" data-error="phone">{$errors.phone|escape}</span>
    </div>

    <button type="submit" class="btn btn-dark w-100">
        <span class="spinner spinner-border spinner-border-sm" pb-spinner style="display:none" aria-hidden="true"></span>
        <span role="status">{lang 'auth.form_profile_submit'}</span>
    </button>
</form>

{if $email_change.pending}
    {* Отдельной формой: внутри основной кнопка отправила бы и все поля
       профиля. *}
    <form action="{route 'cancelEmailChange'}" method="post" class="mt-3 text-center" pb-form>
        <input type="hidden" name="_token" value="{csrf_token}">
        <button type="submit" class="btn btn-link">{lang 'auth.email_change_cancel'}</button>
    </form>
{/if}

{include 'file:auth/chunks/social.accounts.tpl'}
