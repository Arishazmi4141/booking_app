/**
 * Shared JavaScript for the customer site and the admin panel.
 * Exposes one global object: window.App
 *
 *   App.request(url, { method: 'POST', data: {...} | FormData })  → Promise<{success, message, data}>
 *   App.toast('Saved', 'success')            types: success | error | warning | info
 *   App.escape(userText)                     escape before putting text into HTML strings
 *   App.openModal('modal-id') / App.closeModal('modal-id')
 *
 * Declarative helpers (no JS needed on the page):
 *   data-dropdown            on a .dropdown wrapper (toggle = .dropdown-toggle)
 *   data-nav-toggle          the mobile menu button
 *   data-modal-open="id"     opens <div class="modal" id="id" hidden>; [data-modal-close] inside closes it
 *   data-tabs                on a .tabs wrapper; buttons have data-tab="panel-id"
 *   data-password-toggle     button inside .input-group next to a password field
 *   data-loading             on a <form>: disables the submit button and shows a spinner on submit
 *   data-dismiss="alert"     close button inside an .alert
 *   data-confirm="Message"   on a <form> or <a>: asks for confirmation first (SweetAlert2); App.confirm(msg, onYes)
 *   data-print               button that opens the browser print dialog (receipts)
 */
(function () {
    'use strict';

    var App = {};

    // ------------------------------------------------------------------ helpers
    App.escape = function (value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#039;');
    };

    App.csrfToken = function () {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    };

    /**
     * AJAX request in the project's standard format.
     * Always resolves with { success, message, data } (network errors become success:false).
     */
    App.request = function (url, options) {
        options = options || {};
        var method = (options.method || 'GET').toUpperCase();
        var headers = {
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-Token': App.csrfToken(),
            'Accept': 'application/json'
        };
        var body = null;

        if (options.data instanceof FormData) {
            body = options.data;
        } else if (options.data && method !== 'GET') {
            body = new FormData();
            Object.keys(options.data).forEach(function (key) {
                var v = options.data[key];
                if (Array.isArray(v)) {
                    v.forEach(function (item) { body.append(key + '[]', item); });
                } else if (v !== undefined && v !== null) {
                    body.append(key, v);
                }
            });
        } else if (options.data && method === 'GET') {
            var qs = new URLSearchParams(options.data).toString();
            if (qs) url += (url.indexOf('?') === -1 ? '?' : '&') + qs;
        }

        return fetch(url, { method: method, headers: headers, body: body, credentials: 'same-origin' })
            .then(function (res) {
                return res.json().catch(function () {
                    return { success: false, message: 'Unexpected server response (' + res.status + ').', data: {} };
                }).then(function (json) {
                    if (res.status === 401 && json.data && json.data.login_url) {
                        window.location.href = json.data.login_url;
                    }
                    return json;
                });
            })
            .catch(function () {
                return { success: false, message: 'Network error. Please check your connection and try again.', data: {} };
            });
    };

    // ------------------------------------------------------------------- toasts
    var toastIcons = { success: 'fa-circle-check', error: 'fa-circle-exclamation', warning: 'fa-triangle-exclamation', info: 'fa-circle-info' };

    App.toast = function (message, type, timeout) {
        type = toastIcons[type] ? type : 'info';
        var region = document.querySelector('.toast-region');
        if (!region) {
            region = document.createElement('div');
            region.className = 'toast-region';
            region.setAttribute('role', 'status');
            region.setAttribute('aria-live', 'polite');
            document.body.appendChild(region);
        }
        var el = document.createElement('div');
        el.className = 'toast toast-' + type;
        var icon = document.createElement('i');
        icon.className = 'fa-solid ' + toastIcons[type];
        icon.setAttribute('aria-hidden', 'true');
        var text = document.createElement('div');
        text.textContent = message;               // textContent → never interpreted as HTML
        el.appendChild(icon);
        el.appendChild(text);
        region.appendChild(el);
        setTimeout(function () {
            el.classList.add('is-leaving');
            setTimeout(function () { el.remove(); }, 250);
        }, timeout || 4000);
    };

    // ------------------------------------------------------------------- modals
    var lastFocus = null;

    App.openModal = function (id) {
        var modal = document.getElementById(id);
        if (!modal) return;
        lastFocus = document.activeElement;
        modal.hidden = false;
        document.body.classList.add('modal-open');
        var focusable = modal.querySelector('input, select, textarea, button:not([data-modal-close]), [href]');
        (focusable || modal.querySelector('.modal-dialog')).focus();
    };

    App.closeModal = function (id) {
        var modal = typeof id === 'string' ? document.getElementById(id) : id;
        if (!modal) return;
        modal.hidden = true;
        if (!document.querySelector('.modal:not([hidden])')) document.body.classList.remove('modal-open');
        if (lastFocus) lastFocus.focus();
    };

    // ---------------------------------------------------------------- dropdowns
    function closeDropdowns(except) {
        document.querySelectorAll('[data-dropdown].is-open').forEach(function (dd) {
            if (dd !== except) {
                dd.classList.remove('is-open');
                var t = dd.querySelector('.dropdown-toggle');
                if (t) t.setAttribute('aria-expanded', 'false');
            }
        });
    }

    // ----------------------------------------------------------- event wiring
    document.addEventListener('click', function (e) {
        // Dropdown toggle
        var toggle = e.target.closest('[data-dropdown] > .dropdown-toggle');
        if (toggle) {
            var dd = toggle.parentElement;
            var open = !dd.classList.contains('is-open');
            closeDropdowns(dd);
            dd.classList.toggle('is-open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            return;
        }
        if (!e.target.closest('[data-dropdown]')) closeDropdowns(null);

        // Mobile nav
        var navBtn = e.target.closest('[data-nav-toggle]');
        if (navBtn) {
            var isOpen = document.body.classList.toggle('nav-open');
            navBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
            navBtn.querySelector('i').className = isOpen ? 'fa-solid fa-xmark' : 'fa-solid fa-bars';
            return;
        }

        // Modals
        var opener = e.target.closest('[data-modal-open]');
        if (opener) {
            e.preventDefault();
            App.openModal(opener.getAttribute('data-modal-open'));
            return;
        }
        if (e.target.closest('[data-modal-close]') || e.target.classList.contains('modal-backdrop')) {
            App.closeModal(e.target.closest('.modal'));
            return;
        }

        // Tabs
        var tab = e.target.closest('[data-tabs] [data-tab]');
        if (tab) {
            var tabs = tab.closest('[data-tabs]');
            tabs.querySelectorAll('[data-tab]').forEach(function (t) {
                var selected = t === tab;
                t.classList.toggle('is-active', selected);
                t.setAttribute('aria-selected', selected ? 'true' : 'false');
                var panel = document.getElementById(t.getAttribute('data-tab'));
                if (panel) panel.hidden = !selected;
            });
            return;
        }

        // Show / hide password
        var pw = e.target.closest('[data-password-toggle]');
        if (pw) {
            var input = pw.parentElement.querySelector('input');
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            pw.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            pw.querySelector('i').className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
            return;
        }

        // Dismiss alert
        var dismiss = e.target.closest('[data-dismiss="alert"]');
        if (dismiss) { dismiss.closest('.alert').remove(); return; }

        // Print button (e.g. booking receipt)
        if (e.target.closest('[data-print]')) window.print();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        closeDropdowns(null);
        var openModal = document.querySelector('.modal:not([hidden])');
        if (openModal) App.closeModal(openModal);
        if (document.body.classList.contains('nav-open')) {
            var btn = document.querySelector('[data-nav-toggle]');
            if (btn) btn.click();
        }
    });

    // Prevent double submits on normal forms
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.hasAttribute('data-loading') || e.defaultPrevented) return;
        var btn = form.querySelector('[type="submit"]');
        if (btn) {
            setTimeout(function () {           // after the browser has collected the form values
                btn.classList.add('is-loading');
                btn.disabled = true;
            }, 0);
        }
    });

    // Header shadow on scroll
    var header = document.querySelector('.site-header');
    if (header) {
        var onScroll = function () { header.classList.toggle('is-scrolled', window.scrollY > 8); };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    // Close the mobile nav when the window becomes wide again
    window.addEventListener('resize', function () {
        if (window.innerWidth > 991 && document.body.classList.contains('nav-open')) {
            document.body.classList.remove('nav-open');
            var btn = document.querySelector('[data-nav-toggle]');
            if (btn) {
                btn.setAttribute('aria-expanded', 'false');
                btn.querySelector('i').className = 'fa-solid fa-bars';
            }
        }
    });

    // ------------------------------------------------------------- confirm
    // SweetAlert2 dialog when loaded (both layouts load it), otherwise the browser's confirm().
    function askConfirm(message, onYes) {
        if (window.Swal) {
            Swal.fire({
                text: message,
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Yes, continue',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#8B1E4F',
                reverseButtons: true,
                focusCancel: true
            }).then(function (r) { if (r.isConfirmed) onYes(); });
        } else if (window.confirm(message)) {
            onYes();
        }
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form.hasAttribute('data-confirm')) return;
        if (form.dataset.confirmed === '1') {        // confirmed → let the submit continue normally
            delete form.dataset.confirmed;
            return;
        }
        e.preventDefault();
        e.stopImmediatePropagation();               // block page AJAX handlers until confirmed
        askConfirm(form.getAttribute('data-confirm'), function () {
            form.dataset.confirmed = '1';
            if (form.requestSubmit) form.requestSubmit(); else form.submit();
        });
    }, true);

    document.addEventListener('click', function (e) {
        var link = e.target.closest('a[data-confirm]');
        if (!link) return;
        e.preventDefault();
        askConfirm(link.getAttribute('data-confirm'), function () { window.location.href = link.href; });
    });

    App.confirm = askConfirm;

    window.App = App;
})();
