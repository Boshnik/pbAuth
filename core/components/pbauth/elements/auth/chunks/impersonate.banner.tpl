{* Плашка режима «менеджер под пользователем».

   Данные - Support\Impersonation::status() в переменной $impersonation:
   страницы pbAuth передают её сами, макет сайта - своей функцией (см.
   docs/guide.ru.md, «Плашка на сайте»). Режим не действует - ничего не
   выводится.

   Стили встроены: чанк подключается в чужой макет и не должен зависеть от
   его CSS. Закреплена у нижнего края - шапку не перекрывает. Кнопка - обычная
   форма POST с csrf: после возврата браузер уходит в менеджер. *}
{if $impersonation.active?}
    <div class="pbauth-impersonate" role="status" style="position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:2147483000;box-sizing:border-box;max-width:calc(100% - 32px);display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:8px 16px;margin:0;padding:10px 16px;border-radius:8px;background:#b42318;color:#fff;font:14px/1.4 system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.25)">
        <span>{lang('auth.impersonate_banner', ['username' => $impersonation.username, 'id' => $impersonation.id])|escape}</span>
        <form action="{$impersonation.action|escape}" method="post" style="margin:0">
            <input type="hidden" name="_token" value="{csrf_token}">
            <button type="submit" style="margin:0;padding:6px 12px;border:1px solid #fff;border-radius:6px;background:#fff;color:#b42318;font:inherit;font-weight:600;cursor:pointer">{lang 'auth.impersonate_stop'}</button>
        </form>
    </div>
{/if}
