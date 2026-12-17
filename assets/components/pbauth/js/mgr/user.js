/**
 * Кнопки на пользователя в менеджере MODX 3 (ExtJS).
 *
 * Две штуки, каждая включается отдельно:
 *   «Авторизоваться на сайте» — открывает сайт под этим пользователем
 *                               (см. ImpersonateController, нужна сессия sudo
 *                               и метка pbAuth.mgr.impersonateToken);
 *   «Посмотреть на сайте»     — открывает публичную страницу пользователя по
 *                               шаблону из системной настройки pbauth_user_page.
 *
 * Обе появляются в контекстном меню грида пользователей (MODx.grid.User) и на
 * странице пользователя рядом с «Сохранить». Кнопка на странице цепляется к
 * кнопке сохранения (у неё стабильный id 'modx-abtn-save') и попадает в ту же
 * панель.
 */
Ext.onReady(function () {
    if (typeof MODx === 'undefined' || typeof Ext === 'undefined') {
        return;
    }

    var cfg = (window.pbAuth && pbAuth.mgr) || {};
    var lang = cfg.lang || {};
    var impersonate = !!cfg.impersonate;
    var securityPanel = !!cfg.securityPanel;
    var template = cfg.userPage || '';

    if (!impersonate && !securityPanel && !template) {
        return;
    }

    // Адрес сайта со слэшем на конце: сайт может жить в подкаталоге, и
    // путь от корня домена тогда ведёт мимо него.
    var siteUrl = function () {
        return ((MODx.config && MODx.config.site_url) || '/').replace(/\/*$/, '/');
    };

    // Метку выдаёт страница менеджера; без неё адрес отвечает 403, чтобы
    // вход под пользователем нельзя было подсунуть менеджеру ссылкой.
    var openImpersonate = function (id) {
        if (id && cfg.impersonateToken) {
            window.open(siteUrl() + 'impersonate/' + encodeURIComponent(id) + '?token=' + encodeURIComponent(cfg.impersonateToken), '_blank');
        }
    };

    /**
     * Собирает адрес страницы пользователя из шаблона вида `users/{id}`.
     * Абсолютный адрес в настройке оставляем как есть — сайт может быть и на
     * другом домене.
     */
    var userPageUrl = function (id, username) {
        if (!id || !template) {
            return '';
        }

        var url = template
            .replace(/\{id\}/g, id)
            .replace(/\{username\}/g, encodeURIComponent(username || ''));

        if (/^https?:\/\//i.test(url)) {
            return url;
        }

        // siteUrl() добавляет слэш через `\/*$`, а не `\/+$`: адрес сайта без
        // слэша на конце иначе склеился бы с путём в «example.comusers/1».
        return siteUrl() + url.replace(/^\/+/, '');
    };

    var openUserPage = function (id, username) {
        var url = userPageUrl(id, username);
        if (url) {
            window.open(url, '_blank');
        }
    };

    // --- Грид пользователей: пункты в контекстном меню ------------------
    if (MODx.grid && MODx.grid.User) {
        var origGetMenu = MODx.grid.User.prototype.getMenu;

        Ext.override(MODx.grid.User, {
            getMenu: function () {
                var menu = origGetMenu ? origGetMenu.apply(this, arguments) : (this.menu || []);
                if (!Ext.isArray(menu)) {
                    menu = this.menu || [];
                }

                var grid = this;
                var record = function () {
                    return (grid.menu && grid.menu.record)
                        || (grid.getSelectionModel && grid.getSelectionModel().getSelected());
                };
                var field = function (rec, name) {
                    if (!rec) {
                        return null;
                    }
                    return rec[name] !== undefined ? rec[name] : (rec.data && rec.data[name]);
                };

                menu.push('-');

                if (template) {
                    menu.push({
                        text: lang.view || 'View on the site',
                        handler: function () {
                            var rec = record();
                            openUserPage(field(rec, 'id'), field(rec, 'username'));
                        }
                    });
                }

                if (impersonate) {
                    menu.push({
                        text: lang.impersonate || 'Log in as user',
                        handler: function () {
                            openImpersonate(field(record(), 'id'));
                        }
                    });
                }

                return menu;
            }
        });
    }

    // --- Страница пользователя: кнопки рядом с «Сохранить» -------------
    // Кнопки действий живут на странице (MODx.page.UpdateUser), а не на панели.
    // Только на странице редактирования — там есть ?id=.
    var userId = MODx.request ? MODx.request.id : null;
    if (!userId) {
        return;
    }

    var addPageButtons = function () {
        var saveBtn = Ext.getCmp('modx-abtn-save');
        if (!saveBtn || !saveBtn.ownerCt) {
            return false;
        }

        var toolbar = saveBtn.ownerCt;
        if (toolbar._pbAuthButtons) {
            return true;
        }
        toolbar._pbAuthButtons = true;

        if (template) {
            toolbar.add({
                xtype: 'button',
                text: lang.view || 'View on the site',
                handler: function () { openUserPage(userId, cfg.username); }
            });
        }

        if (impersonate) {
            toolbar.add({
                xtype: 'button',
                text: lang.impersonate || 'Log in as user',
                cls: 'primary-button',
                handler: function () { openImpersonate(userId); }
            });
        }

        toolbar.doLayout();
        return true;
    };

    // --- Вкладка «Безопасность (pbAuth)» на странице пользователя --------
    var esc = function (v) {
        return Ext.util.Format.htmlEncode(v === null || v === undefined ? '' : String(v));
    };

    var mgrApiUrl = function (path) {
        return siteUrl() + 'mgr/pba/user/' + encodeURIComponent(userId) + '/' + path + '?ctx=mgr';
    };

    var mgrRequest = function (method, path, params, onOk, onFail) {
        var reqParams = Ext.apply({
            ctx: 'mgr',
            HTTP_MODAUTH: MODx.siteId || ''
        }, params || {});

        Ext.Ajax.request({
            url: mgrApiUrl(path),
            method: method,
            headers: {
                'modAuth': MODx.siteId || '',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            },
            params: reqParams,
            success: function (resp) {
                var data = {};
                try {
                    data = Ext.decode(resp.responseText || '{}') || {};
                } catch (e) {
                    data = {};
                }
                if (data && data.success) {
                    if (onOk) {
                        onOk(data);
                    }
                } else if (onFail) {
                    onFail((data && data.message) || lang.security_error || 'Error');
                }
            },
            failure: function (resp) {
                var msg = lang.security_error || 'Error';
                try {
                    var data = Ext.decode(resp.responseText || '{}');
                    if (data && data.message) {
                        msg = data.message;
                    }
                } catch (e) {
                }
                if (onFail) {
                    onFail(msg);
                }
            }
        });
    };

    var renderSecurityHtml = function (d) {
        var html = [];
        var tf = d.two_factor || {};
        var passkeys = d.passkeys || [];
        var social = d.social || [];
        var trusted = d.trusted_devices || [];
        var log = d.login_log || [];

        if (d.password_leaked) {
            html.push(
                '<div style="padding:10px 12px;margin-bottom:14px;background:#fff3cd;border:1px solid #ffecb5;border-radius:3px;color:#664d03;">'
                + esc(lang.security_password_leaked || 'Current password was found in a breach.')
                + '</div>'
            );
        }

        // 2FA
        html.push('<div style="margin-bottom:18px;">');
        html.push('<h3 style="margin:0 0 8px 0;">' + esc(lang.security_2fa_title || '2FA') + '</h3>');
        html.push('<p style="margin:0 0 8px 0;"><strong>'
            + esc(tf.enabled ? (lang.security_2fa_on || 'Enabled') : (lang.security_2fa_off || 'Disabled'))
            + '</strong>'
            + (tf.enabled ? ' &mdash; ' + esc(lang.security_2fa_backup_left || 'Backup codes left: ') + esc(tf.backup_codes_left || 0) : '')
            + '</p>');
        if (tf.enabled) {
            html.push('<button type="button" class="x-btn-text pbauth-mgr-action" data-pba-action="reset-2fa" style="padding:5px 12px;cursor:pointer;">'
                + esc(lang.security_2fa_reset || 'Reset 2FA') + '</button>');
        }
        html.push('</div>');

        // Sessions & trusted devices
        html.push('<div style="margin-bottom:18px;">');
        html.push('<h3 style="margin:0 0 8px 0;">' + esc(lang.security_sessions_title || 'Sessions') + '</h3>');
        html.push('<p style="margin:0 0 8px 0;">' + esc(lang.security_trusted_count || 'Trusted devices: ') + '<strong>' + esc(trusted.length) + '</strong></p>');
        html.push('<button type="button" class="x-btn-text pbauth-mgr-action" data-pba-action="logout-everywhere" style="padding:5px 12px;cursor:pointer;margin-right:8px;">'
            + esc(lang.security_logout_everywhere || 'Sign out everywhere') + '</button>');
        if (trusted.length > 0) {
            html.push('<button type="button" class="x-btn-text pbauth-mgr-action" data-pba-action="forget-trusted" style="padding:5px 12px;cursor:pointer;">'
                + esc(lang.security_trusted_forget || 'Forget trusted devices') + '</button>');
        }
        html.push('</div>');

        // Passkeys
        html.push('<div style="margin-bottom:18px;">');
        html.push('<h3 style="margin:0 0 8px 0;">' + esc(lang.security_passkeys_title || 'Passkeys') + '</h3>');
        if (!passkeys.length) {
            html.push('<p style="color:#666;margin:0;">' + esc(lang.security_passkeys_empty || 'None') + '</p>');
        } else {
            html.push('<table style="width:100%;border-collapse:collapse;"><tbody>');
            Ext.each(passkeys, function (item) {
                html.push('<tr style="border-bottom:1px solid #eee;">'
                    + '<td style="padding:6px 4px;">' + esc(item.name || ('#' + item.id)) + '</td>'
                    + '<td style="padding:6px 4px;color:#666;">' + esc(item.added || '') + (item.used ? ' / ' + esc(item.used) : '') + '</td>'
                    + '<td style="padding:6px 4px;text-align:right;">'
                    + '<button type="button" class="pbauth-mgr-action" data-pba-action="delete-passkey" data-pba-id="' + esc(item.id) + '" style="padding:3px 10px;cursor:pointer;">'
                    + esc(lang.security_passkey_delete || 'Delete') + '</button></td></tr>');
            });
            html.push('</tbody></table>');
        }
        html.push('</div>');

        // Social accounts
        html.push('<div style="margin-bottom:18px;">');
        html.push('<h3 style="margin:0 0 8px 0;">' + esc(lang.security_social_title || 'Social') + '</h3>');
        if (!social.length) {
            html.push('<p style="color:#666;margin:0;">' + esc(lang.security_social_empty || 'None') + '</p>');
        } else {
            html.push('<table style="width:100%;border-collapse:collapse;"><tbody>');
            Ext.each(social, function (item) {
                var info = [item.nickname, item.email].filter(Boolean).join(' · ');
                html.push('<tr style="border-bottom:1px solid #eee;">'
                    + '<td style="padding:6px 4px;"><strong>' + esc(item.provider) + '</strong></td>'
                    + '<td style="padding:6px 4px;color:#666;">' + esc(info) + '</td>'
                    + '<td style="padding:6px 4px;text-align:right;">'
                    + '<button type="button" class="pbauth-mgr-action" data-pba-action="unlink-social" data-pba-provider="' + esc(item.provider) + '" style="padding:3px 10px;cursor:pointer;">'
                    + esc(lang.security_social_unlink || 'Unlink') + '</button></td></tr>');
            });
            html.push('</tbody></table>');
        }
        html.push('</div>');

        // Recent login log
        html.push('<div>');
        html.push('<h3 style="margin:0 0 8px 0;">' + esc(lang.security_log_title || 'Login log') + '</h3>');
        if (!log.length) {
            html.push('<p style="color:#666;margin:0;">' + esc(lang.security_log_empty || 'Empty') + '</p>');
        } else {
            html.push('<table style="width:100%;border-collapse:collapse;font-size:12px;">'
                + '<thead><tr style="border-bottom:1px solid #ccc;text-align:left;">'
                + '<th style="padding:5px 4px;">' + esc(lang.security_col_date || 'Date') + '</th>'
                + '<th style="padding:5px 4px;">' + esc(lang.security_col_event || 'Event') + '</th>'
                + '<th style="padding:5px 4px;">' + esc(lang.security_col_method || 'Method') + '</th>'
                + '<th style="padding:5px 4px;">' + esc(lang.security_col_ip || 'IP') + '</th>'
                + '<th style="padding:5px 4px;">' + esc(lang.security_col_device || 'Device') + '</th>'
                + '</tr></thead><tbody>');
            Ext.each(log, function (row) {
                var rowStyle = row.failed ? 'background:#fff5f5;border-bottom:1px solid #eee;' : 'border-bottom:1px solid #eee;';
                html.push('<tr style="' + rowStyle + '">'
                    + '<td style="padding:5px 4px;white-space:nowrap;">' + esc(row.date) + '</td>'
                    + '<td style="padding:5px 4px;">' + esc(row.event) + '</td>'
                    + '<td style="padding:5px 4px;">' + esc(row.method) + '</td>'
                    + '<td style="padding:5px 4px;white-space:nowrap;">' + esc(row.ip) + '</td>'
                    + '<td style="padding:5px 4px;">' + esc(row.device) + '</td>'
                    + '</tr>');
            });
            html.push('</tbody></table>');
        }
        html.push('</div>');

        return html.join('');
    };

    var addSecurityTab = function () {
        if (!securityPanel) {
            return true;
        }
        var tabs = Ext.getCmp('modx-user-tabs');
        if (!tabs) {
            return false;
        }
        if (tabs._pbAuthSecurityTab) {
            return true;
        }
        tabs._pbAuthSecurityTab = true;

        var loaded = false;
        var bodyPanel = new Ext.Panel({
            border: false,
            bodyStyle: 'padding: 15px;',
            html: '<p style="color:#666;">' + esc(lang.security_loading || 'Loading…') + '</p>'
        });

        var reload = function () {
            bodyPanel.update('<p style="color:#666;">' + esc(lang.security_loading || 'Loading…') + '</p>');
            mgrRequest('GET', 'security', {}, function (resp) {
                bodyPanel.update(renderSecurityHtml(resp.data || {}));
            }, function (msg) {
                bodyPanel.update('<p style="color:#b00020;">' + esc(msg) + '</p>');
            });
        };

        var runConfirmed = function (question, path, params) {
            Ext.Msg.confirm(lang.security_tab || 'Security (pbAuth)', question, function (btn) {
                if (btn !== 'yes') {
                    return;
                }
                mgrRequest('POST', path, params, function (resp) {
                    if (MODx.msg && MODx.msg.status && resp.message) {
                        MODx.msg.status({ title: lang.security_tab || 'pbAuth', message: esc(resp.message) });
                    }
                    reload();
                }, function (msg) {
                    Ext.Msg.alert(lang.security_tab || 'pbAuth', esc(msg));
                });
            });
        };

        bodyPanel.on('afterrender', function () {
            bodyPanel.body.on('click', function (e, target) {
                var btn = Ext.fly(target).findParent('button.pbauth-mgr-action', 5, true);
                if (!btn) {
                    return;
                }
                var action = btn.getAttribute('data-pba-action');
                if (action === 'reset-2fa') {
                    runConfirmed(lang.security_2fa_reset_confirm || 'Reset 2FA?', 'two-factor/reset', {});
                } else if (action === 'logout-everywhere') {
                    runConfirmed(lang.security_logout_confirm || 'Sign out everywhere?', 'logout-everywhere', {});
                } else if (action === 'forget-trusted') {
                    runConfirmed(lang.security_trusted_forget_confirm || 'Forget trusted devices?', 'trusted-devices/forget', {});
                } else if (action === 'delete-passkey') {
                    runConfirmed(
                        lang.security_passkey_delete_confirm || 'Delete passkey?',
                        'passkeys/delete',
                        { key_id: btn.getAttribute('data-pba-id') }
                    );
                } else if (action === 'unlink-social') {
                    runConfirmed(
                        lang.security_social_unlink_confirm || 'Unlink social account?',
                        'social/unlink',
                        { provider: btn.getAttribute('data-pba-provider') }
                    );
                }
            });
        });

        var tab = tabs.add({
            id: 'pbauth-user-security-tab',
            title: lang.security_tab || 'Security (pbAuth)',
            layout: 'fit',
            tbar: [{
                text: lang.security_refresh || 'Refresh',
                handler: reload
            }],
            items: [bodyPanel],
            listeners: {
                activate: function () {
                    if (!loaded) {
                        loaded = true;
                        reload();
                    }
                }
            }
        });
        if (tab && tabs.doLayout) {
            tabs.doLayout();
        }
        return true;
    };

    // Страница дорисовывается уже после onReady — недолго пробуем повторно.
    var tries = 0;
    var timer = setInterval(function () {
        var buttonsDone = (!impersonate && !template) || addPageButtons();
        var tabDone = addSecurityTab();
        if ((buttonsDone && tabDone) || ++tries > 20) {
            clearInterval(timer);
        }
    }, 300);
});
