/**
 * pbAuth: ключи доступа (WebAuthn) в браузере, без зависимостей.
 *
 * Разметка (шаблоны form.security и form.login):
 *
 * - `[data-passkey-register]` — форма добавления ключа. `data-options` —
 *   адрес параметров (там же сервер сверяет пароль или код), `action` —
 *   куда отправить ответ браузера. Спрятана, пока не ясно, что браузер умеет
 *   ключи; не умеет — показывается `[data-passkey-unsupported]`;
 * - `[data-passkey-delete]` — форма удаления, `data-confirm` — вопрос;
 * - `[data-passkey-login]` — кнопка входа, `data-options` и `data-submit`.
 *   Адрес возврата берётся из поля `redirect` её формы или из `?redirect=`.
 *
 * Тексты отказов — в `data-msg-*` на самом элементе или на ближайшем
 * `[data-passkeys]`: cancelled (человек закрыл диалог или вышло время),
 * exists (ключ на этом устройстве уже добавлен), failed (прочее).
 *
 * Запросы — JSON с заголовком X-CSRF-TOKEN. Отказ по устаревшему токену
 * (403 со свежим `csrf_token`) повторяется один раз, как у pbFetch.
 */
(function () {
    'use strict';

    if (window.pbAuthPasskeys) {
        return;
    }
    window.pbAuthPasskeys = true;

    var supported = !!(window.PublicKeyCredential && navigator.credentials
        && typeof navigator.credentials.create === 'function'
        && typeof navigator.credentials.get === 'function');
    var conditionalController = null;
    var conditionalButton = null;

    function toBuffer(value) {
        var base64 = String(value || '').replace(/-/g, '+').replace(/_/g, '/');
        while (base64.length % 4) {
            base64 += '=';
        }
        var binary = atob(base64);
        var bytes = new Uint8Array(binary.length);
        for (var i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return bytes.buffer;
    }

    function toBase64url(buffer) {
        if (!buffer) {
            return '';
        }
        var bytes = new Uint8Array(buffer);
        var binary = '';
        for (var i = 0; i < bytes.length; i++) {
            binary += String.fromCharCode(bytes[i]);
        }
        return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }

    function creationOptions(options) {
        options.challenge = toBuffer(options.challenge);
        options.user.id = toBuffer(options.user.id);
        options.excludeCredentials = (options.excludeCredentials || []).map(function (item) {
            return Object.assign({}, item, { id: toBuffer(item.id) });
        });
        return options;
    }

    function requestOptions(options) {
        options.challenge = toBuffer(options.challenge);
        return options;
    }

    function token(form) {
        var input = form && form.querySelector('input[name="_token"]');
        if (input && input.value) {
            return input.value;
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    function refreshToken(value) {
        document.querySelectorAll('input[name="_token"]').forEach(function (input) {
            input.value = value;
        });
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) {
            meta.content = value;
        }
    }

    async function post(url, payload, form, retried) {
        var headers = {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': token(form)
        };
        if (window.pbFetch && pbFetch.context_key) {
            headers['X-CONTEXT-KEY'] = pbFetch.context_key;
        }

        var response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: JSON.stringify(payload || {})
        });
        var data = {};
        try {
            data = await response.json();
        } catch (e) {
            data = {};
        }

        if (response.status === 403 && !retried && typeof data.csrf_token === 'string' && data.csrf_token !== '') {
            refreshToken(data.csrf_token);
            return post(url, payload, form, true);
        }

        return { ok: response.ok && data.success !== false, data: data };
    }

    function text(el, name) {
        var holder = el.closest('[data-msg-' + name + ']');
        return holder ? holder.getAttribute('data-msg-' + name) : '';
    }

    function messageBox(el) {
        var form = el.closest('form');
        return (form && form.querySelector('[pb-message]'))
            || (el.closest('[data-passkeys]') && el.closest('[data-passkeys]').querySelector('[pb-message]'));
    }

    function say(el, message, ok) {
        var box = messageBox(el);
        if (!box || !message) {
            if (message && !ok) {
                window.alert(message);
            }
            return;
        }
        box.textContent = message;
        box.classList.remove('d-none', 'text-success', 'text-danger', 'text-error');
        box.classList.add(ok ? 'text-success' : 'text-danger');
    }

    function fieldErrors(form, errors) {
        form.querySelectorAll('.is-invalid').forEach(function (input) {
            input.classList.remove('is-invalid');
        });
        form.querySelectorAll('[data-error]').forEach(function (span) {
            span.textContent = '';
        });
        Object.keys(errors || {}).forEach(function (name) {
            var input = form.querySelector('[name="' + name + '"]');
            var span = form.querySelector('[data-error="' + name + '"]');
            if (input) {
                input.classList.add('is-invalid');
            }
            if (span) {
                span.textContent = Array.isArray(errors[name]) ? errors[name][0] : errors[name];
            }
        });
    }

    function busy(el, on) {
        var button = el.matches('button') ? el : el.querySelector('[type="submit"]');
        if (button) {
            button.disabled = on;
            var spinner = button.querySelector('[pb-spinner]');
            if (spinner) {
                spinner.style.display = on ? '' : 'none';
            }
        }
    }

    /**
     * Отказ браузера: NotAllowedError — диалог закрыт или время вышло,
     * InvalidStateError при добавлении — ключ уже есть на этом устройстве.
     */
    function browserError(el, error, creating) {
        var name = error && error.name;
        if (creating && name === 'InvalidStateError') {
            return text(el, 'exists') || text(el, 'failed');
        }
        if (name === 'NotAllowedError' || name === 'AbortError') {
            return text(el, 'cancelled') || text(el, 'failed');
        }
        return text(el, 'failed');
    }

    function go(url) {
        if (url) {
            window.location.href = url;
        } else {
            window.location.reload();
        }
    }

    async function register(form) {
        var options = await post(form.getAttribute('data-options'), {
            password: form.elements.password ? form.elements.password.value : '',
            code: form.elements.code ? form.elements.code.value : ''
        }, form);
        fieldErrors(form, options.data.errors);
        if (!options.ok || !options.data.publicKey) {
            say(form, options.data.message || text(form, 'failed'), false);
            return;
        }

        var credential;
        try {
            credential = await navigator.credentials.create({ publicKey: creationOptions(options.data.publicKey) });
        } catch (error) {
            say(form, browserError(form, error, true), false);
            return;
        }

        var response = credential.response;
        var result = await post(form.getAttribute('action'), {
            name: form.elements.name ? form.elements.name.value : '',
            id: toBase64url(credential.rawId),
            clientDataJSON: toBase64url(response.clientDataJSON),
            attestationObject: toBase64url(response.attestationObject),
            transports: typeof response.getTransports === 'function' ? response.getTransports() : []
        }, form);

        say(form, result.data.message || (result.ok ? '' : text(form, 'failed')), result.ok);
        if (result.ok) {
            setTimeout(function () { go(result.data.redirect); }, 700);
        }
    }

    async function rename(form) {
        var promptText = form.getAttribute('data-prompt') || '';
        var current = form.getAttribute('data-current') || '';
        var next = window.prompt(promptText, current);
        if (next === null) {
            return;
        }
        next = next.trim();
        if (!next || next === current) {
            return;
        }

        var result = await post(form.getAttribute('action'), {
            id: form.elements.id ? form.elements.id.value : '',
            name: next
        }, form);

        say(form, result.data.message || text(form, 'failed'), result.ok);
        if (result.ok) {
            go(result.data.redirect);
        }
    }

    async function remove(form) {
        var question = form.getAttribute('data-confirm');
        if (question && !window.confirm(question)) {
            return;
        }

        var result = await post(form.getAttribute('action'), {
            id: form.elements.id ? form.elements.id.value : ''
        }, form);

        say(form, result.data.message || text(form, 'failed'), result.ok);
        if (result.ok) {
            go(result.data.redirect);
        }
    }

    function redirectTarget(button) {
        var form = button.closest('form');
        var field = form && form.querySelector('input[name="redirect"]');
        if (field && field.value) {
            return field.value;
        }
        return new URLSearchParams(window.location.search).get('redirect') || '';
    }

    function abortConditional() {
        if (conditionalController) {
            try {
                conditionalController.abort();
            } catch (e) {
            }
            conditionalController = null;
            conditionalButton = null;
        }
    }

    async function submitAssertion(button, credential) {
        var form = button.closest('form');
        var response = credential.response;
        var result = await post(button.getAttribute('data-submit'), {
            id: toBase64url(credential.rawId),
            clientDataJSON: toBase64url(response.clientDataJSON),
            authenticatorData: toBase64url(response.authenticatorData),
            signature: toBase64url(response.signature),
            userHandle: toBase64url(response.userHandle),
            redirect: redirectTarget(button)
        }, form);

        if (result.ok) {
            go(result.data.redirect || '/');
            return;
        }
        say(button, result.data.message || text(button, 'failed'), false);
    }

    async function startConditional(button) {
        if (!supported || !button || conditionalButton === button) {
            return;
        }
        if (typeof PublicKeyCredential.isConditionalMediationAvailable !== 'function') {
            return;
        }

        var form = button.closest('form');
        if (!form || !form.querySelector('input[autocomplete~="webauthn"]')) {
            return;
        }

        var available = false;
        try {
            available = await PublicKeyCredential.isConditionalMediationAvailable();
        } catch (e) {
            available = false;
        }
        if (!available) {
            return;
        }

        abortConditional();
        var controller = typeof AbortController === 'function' ? new AbortController() : null;
        conditionalController = controller;
        conditionalButton = button;

        var options;
        try {
            options = await post(button.getAttribute('data-options'), {}, form);
        } catch (e) {
            if (conditionalButton === button) {
                conditionalController = null;
                conditionalButton = null;
            }
            return;
        }

        if (!options.ok || !options.data.publicKey || conditionalButton !== button) {
            if (conditionalButton === button) {
                conditionalController = null;
                conditionalButton = null;
            }
            return;
        }

        var getOpts = {
            publicKey: requestOptions(options.data.publicKey),
            mediation: 'conditional'
        };
        if (controller) {
            getOpts.signal = controller.signal;
        }

        try {
            var credential = await navigator.credentials.get(getOpts);
            if (credential) {
                await submitAssertion(button, credential);
            }
        } catch (error) {
            // AbortError / NotAllowedError при отмене автоподстановки — штатное завершение.
        } finally {
            if (conditionalButton === button) {
                conditionalController = null;
                conditionalButton = null;
            }
        }
    }

    async function login(button) {
        abortConditional();

        var form = button.closest('form');
        var options = await post(button.getAttribute('data-options'), {}, form);
        if (!options.ok || !options.data.publicKey) {
            say(button, options.data.message || text(button, 'failed'), false);
            return;
        }

        var credential;
        try {
            credential = await navigator.credentials.get({ publicKey: requestOptions(options.data.publicKey) });
        } catch (error) {
            say(button, browserError(button, error, false), false);
            return;
        }

        await submitAssertion(button, credential);
    }

    async function guarded(el, job) {
        if (el.getAttribute('aria-busy') === 'true') {
            return;
        }
        el.setAttribute('aria-busy', 'true');
        busy(el, true);
        try {
            await job(el);
        } catch (error) {
            say(el, text(el, 'failed'), false);
        } finally {
            el.removeAttribute('aria-busy');
            busy(el, false);
        }
    }

    function reveal() {
        document.querySelectorAll('[data-passkey-register], [data-passkey-login]').forEach(function (el) {
            el.hidden = !supported;
        });
        document.querySelectorAll('[data-passkey-unsupported]').forEach(function (el) {
            el.hidden = supported;
        });
        if (supported) {
            var autoBtn = document.querySelector('[data-passkey-login][data-passkey-conditional]');
            if (autoBtn) {
                startConditional(autoBtn);
            }
        }
    }

    // Для модальной формы входа запускаем Conditional UI лениво (при первом
    // фокусе в поле логина), чтобы не тратить запросы и лимит IP на обычных страницах.
    document.addEventListener('focusin', function (event) {
        if (!supported || !event.target || !event.target.matches('input[autocomplete~="webauthn"]')) {
            return;
        }
        var form = event.target.closest('form');
        var button = form && form.querySelector('[data-passkey-login]');
        if (button) {
            startConditional(button);
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target.closest('[data-passkey-register], [data-passkey-rename], [data-passkey-delete]');
        if (!form) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        if (form.hasAttribute('data-passkey-register')) {
            if (supported) {
                guarded(form, register);
            }
        } else if (form.hasAttribute('data-passkey-rename')) {
            guarded(form, rename);
        } else {
            guarded(form, remove);
        }
    }, true);

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-passkey-login]');
        if (!button || !supported) {
            return;
        }
        event.preventDefault();
        guarded(button, login);
    });

    // Окно входа в шапке могут вставить и после загрузки: кнопку, которая
    // появилась позже, открывает тот же вызов.
    window.pbAuthPasskeysReveal = reveal;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', reveal);
    } else {
        reveal();
    }
})();
