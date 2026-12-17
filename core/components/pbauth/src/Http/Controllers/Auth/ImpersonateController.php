<?php

namespace Boshnik\PbAuth\Http\Controllers\Auth;

use Boshnik\PageBlocks\Http\Request;
use Boshnik\PbAuth\Events\Dispatcher;
use Boshnik\PbAuth\Support\AccountAccess;
use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\Impersonation;
use Boshnik\PbAuth\Support\ImpersonateToken;
use Boshnik\PbAuth\Support\LoginLog;
use Boshnik\PbAuth\Support\SingleSession;

/**
 * «Авторизоваться на сайте» из менеджера MODX.
 *
 * Менеджер и фронт делят одну PHP-сессию, поэтому авторизацией служит сама
 * сессия: в ней должен быть токен mgr-контекста, принадлежащий пользователю с
 * флагом sudo. Этого мало: адрес открывается GET-ом, и без метки его сделала
 * бы за менеджера любая картинка на сайте. Метку кладёт в сессию страница
 * менеджера (OnManagerPageBeforeRender) и подставляет в ссылку кнопка; здесь
 * она сверяется (ImpersonateToken).
 */
class ImpersonateController extends AuthController
{
    public function impersonate(int $id, Request $request)
    {
        if (!Config::get('impersonate_enabled', true)) {
            abort(404);
        }

        if (!ImpersonateToken::verify($request->get('token'))) {
            abort(403, lang('auth.impersonate_denied'));
        }

        $mgrUserId = (int)($_SESSION['modx.user.contextTokens']['mgr'] ?? 0);
        if (!$mgrUserId) {
            abort(403, lang('auth.impersonate_no_manager'));
        }

        $manager = $this->modx->getObject($this->userClassKey, $mgrUserId);
        if (!$manager || !$manager->get('sudo') || AccountAccess::check($manager) !== null) {
            abort(403, lang('auth.impersonate_denied'));
        }

        $target = $this->modx->getObject($this->userClassKey, $id);
        if (!$target) {
            abort(404, lang('auth.impersonate_not_found'));
        }

        // Заблокированные и неактивированные аккаунты не открываем: под ними и
        // сам пользователь войти не может.
        if ($this->loginDenial($target) !== null) {
            abort(403, lang('auth.impersonate_blocked'));
        }

        // Помечаем до входа: иначе claim() перепишет закреплённую сессию на
        // менеджерскую и настоящего пользователя выкинет. authenticate() снял
        // бы пометку, как при обычном входе, — здесь её сохраняем.
        SingleSession::exempt();
        Impersonation::start((int)$manager->get('id'), (int)$target->get('id'));
        $this->keepSessionExempt = true;

        $this->authenticate($target);

        // В журнал менеджера: кто, под кем и когда — иначе действия на сайте от
        // имени пользователя потом не отличить от его собственных.
        $this->modx->logManagerAction('pbauth_impersonate', $this->userClassKey, $target->get('id'), $manager->get('id'));
        // И в журнал самого пользователя: на странице «Безопасность» он увидит,
        // что в аккаунт входил администратор, а не кто-то с его паролем.
        $this->recordLogin($target, (string)(int)$manager->get('id'), LoginLog::IMPERSONATE);

        Dispatcher::fire(Dispatcher::AFTER_IMPERSONATE, [
            'user' => $target,
            'manager' => $manager,
        ]);

        return redirect($this->redirectTo('impersonate'));
    }

    /**
     * «Вернуться в админку» с плашки на сайте: сессия сайта под пользователем
     * закрывается, контекст `mgr` остаётся, и браузер уходит на страницу этого
     * пользователя в менеджере. Прежнюю сессию менеджера на сайте (если он был
     * вошедшим как он сам) не восстанавливаем.
     */
    public function stop()
    {
        $record = Impersonation::record();
        $user = $this->modx->user;

        if ($record === null || !Impersonation::active($this->modx) || (int)$user->get('id') !== $record['user']) {
            abort(403, lang('auth.impersonate_inactive'));
        }

        SingleSession::endSiteSession($user, $this->modx);
        Impersonation::forget();

        $this->modx->logManagerAction('pbauth_impersonate_stop', $this->userClassKey, $record['user'], $record['manager']);

        Dispatcher::fire(Dispatcher::IMPERSONATE_STOPPED, [
            'user' => $user,
            'manager' => $this->modx->getObject($this->userClassKey, $record['manager']),
        ]);

        return response()->success('', $this->stopRedirect($record['user']));
    }

    /**
     * `redirects.impersonate_stop` (`{id}` — id пользователя) или страница
     * пользователя в менеджере.
     */
    protected function stopRedirect(int $userId): string
    {
        $target = (string)Config::get('redirects.impersonate_stop', '');

        if ($target === '') {
            $target = rtrim((string)$this->modx->getOption('manager_url', null, MODX_MANAGER_URL), '/')
                . '/?a=security/user/update&id={id}';
        }

        return str_replace('{id}', (string)$userId, $target);
    }
}
