{extends 'file:auth/templates/auth.tpl'}

{block 'content'}
    <div class="row mx-auto my-5">
        <div class="col-12 col-md-3">
            <ul class="list-group list-group-flush">
                <li class="list-group-item{if $form == 'form.profile'} fw-bold{/if}">
                    <a href="{route 'pageProfile'}" class="nav-link text-dark">{lang 'auth.profile_title'}</a>
                </li>
                <li class="list-group-item{if $form == 'form.changePassword'} fw-bold{/if}">
                    <a href="{route 'pageChangePassword'}" class="nav-link text-dark">{lang 'auth.change_password_title'}</a>
                </li>
                {if $two_factor_available}
                    <li class="list-group-item{if $form == 'form.twoFactor'} fw-bold{/if}">
                        <a href="{route 'pageTwoFactorSettings'}" class="nav-link text-dark">{lang 'auth.two_factor_link'}</a>
                    </li>
                {/if}
                {if $security_available}
                    <li class="list-group-item{if $form == 'form.security'} fw-bold{/if}">
                        <a href="{route 'pageSecurity'}" class="nav-link text-dark">{lang 'auth.security_title'}</a>
                    </li>
                {/if}
                <li class="list-group-item">
                    <form action="{route 'logout'}" method="post" class="m-0">
                        <input type="hidden" name="_token" value="{csrf_token}">
                        <button type="submit" class="nav-link text-danger btn btn-link p-0 border-0">{lang 'auth.logout'}</button>
                    </form>
                </li>
            </ul>
        </div>
        <div class="col-12 col-md-5 mx-5">
            {set $chunkPath = 'file:auth/chunks/' ~ $form}
            {include $chunkPath}
        </div>
    </div>
{/block}