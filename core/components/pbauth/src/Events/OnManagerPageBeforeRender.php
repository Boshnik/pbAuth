<?php

namespace Boshnik\PbAuth\Events;

use Boshnik\PbAuth\Support\Config;
use Boshnik\PbAuth\Support\ImpersonateToken;

/**
 * Подключает в менеджере кнопки на пользователя: «Авторизоваться на сайте» и
 * «Посмотреть на сайте».
 *
 * Скрипт сам проверяет, что нужные классы ExtJS на странице есть, поэтому
 * загрузить его лишний раз безопасно. Но когда действие страницы известно, мы
 * всё же сужаемся до раздела пользователей, чтобы не тянуть файл впустую.
 */
class OnManagerPageBeforeRender extends Event
{
    public function run(): void
    {
        // Кнопку и вкладку безопасности видит только тот, кому контроллер
        // откроет доступ — менеджер с флагом sudo.
        $isSudo = $this->isSudo();
        $impersonate = (bool)Config::get('impersonate_enabled', true) && $isSudo;
        $securityPanel = (bool)Config::get('manager_security_panel', true) && $isSudo;
        $userPage = trim((string)$this->modx->getOption('pbauth_user_page', null, ''));

        // Все возможности выключены — грузить нечего.
        if (!$impersonate && !$securityPanel && $userPage === '') {
            return;
        }

        $action = (string)($_GET['a'] ?? '');
        if ($action !== '' && strncmp($action, 'security/user', 13) !== 0) {
            return;
        }

        $assetsUrl = $this->modx->getOption('assets_url', null, '/assets/');
        // Метка по времени файла: после деплоя браузер сам возьмёт новую версию,
        // а помнить про ручное поднятие номера не нужно.
        $file = MODX_ASSETS_PATH . 'components/pbauth/js/mgr/user.js';
        $version = is_file($file) ? filemtime($file) : 1;

        $this->modx->lexicon->load('pbauth:default');

        $lang = [
            'impersonate' => $this->modx->lexicon('pbauth_impersonate'),
            'view' => $this->modx->lexicon('pbauth_user_page_view'),
        ];

        if ($securityPanel) {
            foreach ([
                'security_tab', 'security_refresh', 'security_loading', 'security_error',
                'security_2fa_title', 'security_2fa_on', 'security_2fa_off',
                'security_2fa_backup_left', 'security_2fa_reset', 'security_2fa_reset_confirm',
                'security_password_leaked',
                'security_sessions_title', 'security_logout_everywhere', 'security_logout_confirm',
                'security_trusted_count', 'security_trusted_forget', 'security_trusted_forget_confirm',
                'security_passkeys_title', 'security_passkeys_empty',
                'security_passkey_delete', 'security_passkey_delete_confirm',
                'security_social_title', 'security_social_empty',
                'security_social_unlink', 'security_social_unlink_confirm',
                'security_log_title', 'security_log_empty',
                'security_col_date', 'security_col_event', 'security_col_method',
                'security_col_ip', 'security_col_device',
            ] as $key) {
                $lang[$key] = $this->modx->lexicon('pbauth_' . $key);
            }
        }

        $config = [
            'impersonate' => $impersonate,
            // Без метки /impersonate/{id} отвечает 403 (см. ImpersonateToken).
            'impersonateToken' => $impersonate ? ImpersonateToken::issue() : '',
            'securityPanel' => $securityPanel,
            'userPage' => $userPage,
            // На странице пользователя шаблон может содержать {username}, а из
            // ExtJS его достать неоткуда — подставляем здесь.
            'username' => $this->currentUsername(),
            'lang' => $lang,
        ];

        $this->modx->regClientStartupHTMLBlock(
            '<script>Ext.ns("pbAuth");pbAuth.mgr='
            . json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            . ';</script>'
        );

        $this->modx->regClientStartupScript(
            $assetsUrl . "components/pbauth/js/mgr/user.js?v={$version}"
        );
    }

    protected function isSudo(): bool
    {
        $user = $this->modx->user ?? null;

        return $user && !empty($user->id) && (bool)$user->get('sudo');
    }

    /**
     * Логин пользователя, страница которого открыта. Пусто — открыт список.
     */
    protected function currentUsername(): string
    {
        $id = (int)($_GET['id'] ?? 0);
        if ($id <= 0) {
            return '';
        }

        $user = $this->modx->getObject(\modUser::class, $id);

        return $user ? (string)$user->get('username') : '';
    }
}
