/* ------------------------------------------------------------------
   Digital Tuition Payment and QR Exam Permit System
   Shared JavaScript
   ------------------------------------------------------------------ */

document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    setCurrentYear();
    initPasswordToggles();
    initAdminSidebar();
    initAutoDismissAlerts();
    initConfirmModal();
});

function setCurrentYear() {
    var yearElement = document.getElementById('current-year');

    if (yearElement) {
        yearElement.textContent = new Date().getFullYear();
    }
}

/* ------------------------------------------------------------------
   Responsive admin sidebar
   ------------------------------------------------------------------ */
function initAdminSidebar() {
    var body = document.body;
    var toggle = document.querySelector('[data-sidebar-toggle]');
    var closeTargets = document.querySelectorAll('[data-sidebar-close]');

    if (!toggle && closeTargets.length === 0) {
        return;
    }

    function setOpen(open) {
        body.classList.toggle('admin-sidebar-open', open);

        if (toggle) {
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    if (toggle) {
        toggle.addEventListener('click', function () {
            setOpen(!body.classList.contains('admin-sidebar-open'));
        });
    }

    closeTargets.forEach(function (target) {
        target.addEventListener('click', function () {
            setOpen(false);
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') {
            setOpen(false);
        }
    });

    window.addEventListener('resize', function () {
        if (window.innerWidth >= 992) {
            setOpen(false);
        }
    });

    var navLinks = document.querySelectorAll('.admin-nav-link');
    navLinks.forEach(function (link) {
        link.addEventListener('click', function () {
            if (window.innerWidth < 992) {
                setOpen(false);
            }
        });
    });
}

/* ------------------------------------------------------------------
   Gently dismiss success/info flashes so the page stays tidy.
   Danger and warning messages stay until the user closes them.
   ------------------------------------------------------------------ */
function initAutoDismissAlerts() {
    var alerts = document.querySelectorAll('.app-alert.alert-success, .app-alert.alert-info');

    alerts.forEach(function (alert) {
        window.setTimeout(function () {
            if (!alert.isConnected || !window.bootstrap) {
                return;
            }

            var instance = window.bootstrap.Alert.getOrCreateInstance(alert);
            instance.close();
        }, 7000);
    });
}

/* ------------------------------------------------------------------
   Add a show/hide toggle button to every password input.
   Works with Bootstrap validation by using an input-group with has-validation.
   ------------------------------------------------------------------ */
function initPasswordToggles() {
    var inputs = document.querySelectorAll('input[type="password"]');

    for (var i = 0; i < inputs.length; i++) {
        var input = inputs[i];

        if (input.dataset.passwordToggleReady === 'true' || input.hidden) {
            continue;
        }

        input.dataset.passwordToggleReady = 'true';

        var wrapper = document.createElement('div');
        wrapper.className = 'input-group has-validation password-toggle-group';

        var parent = input.parentNode;
        parent.insertBefore(wrapper, input);
        wrapper.appendChild(input);

        // Move validation feedback inside the group so Bootstrap shows it correctly.
        var next = wrapper.nextSibling;
        while (next) {
            var sibling = next;
            next = next.nextSibling;

            if (sibling.nodeType === 1 && sibling.classList.contains('invalid-feedback')) {
                wrapper.appendChild(sibling);
                break;
            }

            // Stop at the next element node that is not feedback.
            if (sibling.nodeType === 1) {
                break;
            }
        }

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary password-toggle-btn';
        button.setAttribute('aria-label', 'Show password');
        button.setAttribute('aria-pressed', 'false');
        button.setAttribute('title', 'Show password');
        button.innerHTML = eyeIcon(false);
        wrapper.appendChild(button);

        button.addEventListener('click', (function (field, btn) {
            return function () {
                var show = field.type === 'password';
                field.type = show ? 'text' : 'password';
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('title', show ? 'Hide password' : 'Show password');
                btn.innerHTML = eyeIcon(show);
            };
        })(input, button));
    }
}

function eyeIcon(visible) {
    if (visible) {
        // Eye-slash icon.
        return '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
            + '<path d="M13.359 11.238C15.06 9.72 16 8 16 8s-3-5.5-8-5.5a7.028 7.028 0 0 0-2.79.588l.77.771A5.944 5.944 0 0 1 8 3.5c2.12 0 3.879 1.168 5.168 2.457A13.134 13.134 0 0 1 14.828 8c-.058.087-.122.183-.195.288-.335.48-.83 1.12-1.465 1.755-.165.165-.337.328-.517.486l.708.709z"/>'
            + '<path d="M11.297 9.176a3.5 3.5 0 0 0-4.474-4.474l.823.823a2.5 2.5 0 0 1 2.829 2.829l.822.822zm-2.943 1.299.822.822a3.5 3.5 0 0 1-4.474-4.474l.823.823a2.5 2.5 0 0 0 2.829 2.829z"/>'
            + '<path d="M3.35 5.47c-.18.16-.353.322-.518.487A13.134 13.134 0 0 0 1.172 8l.195.288c.335.48.83 1.12 1.465 1.755C4.121 11.332 5.881 12.5 8 12.5c.716 0 1.39-.133 2.02-.36l.77.772A7.029 7.029 0 0 1 8 13.5C3 13.5 0 8 0 8s.939-1.721 2.641-3.238l.708.709zm10.296 8.884-12-12 .708-.708 12 12-.708.708z"/>'
            + '</svg>';
    }

    // Eye icon.
    return '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false">'
        + '<path d="M16 8s-3-5.5-8-5.5S0 8 0 8s3 5.5 8 5.5S16 8 16 8zM1.173 8a13.133 13.133 0 0 1 1.66-2.043C4.12 4.668 5.88 3.5 8 3.5c2.12 0 3.879 1.168 5.168 2.457A13.133 13.133 0 0 1 14.828 8c-.058.087-.122.183-.195.288-.335.48-.83 1.12-1.465 1.755C11.879 11.332 10.119 12.5 8 12.5c-2.12 0-3.879-1.168-5.168-2.457A13.134 13.134 0 0 1 1.172 8z"/>'
        + '<path d="M8 5.5a2.5 2.5 0 1 0 0 5 2.5 2.5 0 0 0 0-5zM4.5 8a3.5 3.5 0 1 1 7 0 3.5 3.5 0 0 1-7 0z"/>'
        + '</svg>';
}

/* ------------------------------------------------------------------
   Replace native confirm() dialogs with a centered Bootstrap modal.
   Elements with data-confirm="..." are intercepted.
   ------------------------------------------------------------------ */
function initConfirmModal() {
    var modalEl = document.getElementById('appConfirmModal');
    if (!modalEl || !window.bootstrap) {
        return;
    }

    var msgEl = document.getElementById('appConfirmModalMessage');
    var titleEl = document.getElementById('appConfirmModalTitle');
    var okBtn = document.getElementById('appConfirmModalOk');
    var cancelBtn = document.getElementById('appConfirmModalCancel');
    var modal = window.bootstrap.Modal.getOrCreateInstance(modalEl, {
        backdrop: 'static',
        keyboard: true
    });
    var pending = null;

    function openConfirm(opts) {
        msgEl.textContent = opts.message || 'Are you sure you want to continue?';
        titleEl.textContent = opts.title || 'Confirm Action';
        okBtn.textContent = opts.okLabel || 'Confirm';
        okBtn.className = 'btn ' + (opts.variant || 'btn-primary');
        okBtn.disabled = false;
        cancelBtn.disabled = false;
        pending = opts;
        modal.show();
        window.setTimeout(function () {
            if (okBtn && !okBtn.disabled) {
                okBtn.focus();
            }
        }, 150);
    }

    okBtn.addEventListener('click', function () {
        if (!pending) {
            return;
        }
        okBtn.disabled = true;
        cancelBtn.disabled = true;
        var action = pending;
        pending = null;
        modal.hide();
        if (typeof action.onConfirm === 'function') {
            action.onConfirm();
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        okBtn.disabled = false;
        cancelBtn.disabled = false;
        pending = null;
    });

    window.addEventListener('pageshow', function () {
        var locked = document.querySelectorAll('[data-submitting="1"]');
        locked.forEach(function (el) { delete el.dataset.submitting; });
        var confirmed = document.querySelectorAll('[data-confirmed="1"]');
        confirmed.forEach(function (el) { delete el.dataset.confirmed; });
    });

    document.addEventListener('click', function (event) {
        var trigger = event.target.closest('[data-confirm]');
        if (!trigger) {
            return;
        }
        if (trigger.dataset.confirmed === '1') {
            delete trigger.dataset.confirmed;
            return;
        }

        var isSubmit = (trigger.tagName === 'BUTTON' && (!trigger.type || trigger.type === 'submit'))
            || (trigger.tagName === 'INPUT' && (trigger.type === 'submit' || trigger.type === 'image'));
        var isLink = trigger.tagName === 'A';
        if (!isSubmit && !isLink) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        var message = trigger.getAttribute('data-confirm') || 'Are you sure you want to continue?';
        var title = trigger.getAttribute('data-confirm-title') || 'Confirm Action';
        var okLabel = trigger.getAttribute('data-confirm-ok') || 'Confirm';
        var variant = trigger.getAttribute('data-confirm-variant');
        if (!variant) {
            if (trigger.classList.contains('btn-danger') || trigger.classList.contains('btn-outline-danger')) {
                variant = 'btn-danger';
            } else if (trigger.classList.contains('btn-warning')) {
                variant = 'btn-warning';
            } else {
                variant = 'btn-primary';
            }
        }

        openConfirm({
            message: message,
            title: title,
            okLabel: okLabel,
            variant: variant,
            onConfirm: function () {
                if (isLink && trigger.href) {
                    window.location.href = trigger.href;
                    return;
                }

                var form = trigger.form || trigger.closest('form');
                if (form) {
                    if (form.dataset.submitting === '1') {
                        return;
                    }
                    form.dataset.submitting = '1';
                    trigger.dataset.confirmed = '1';
                    if (typeof form.requestSubmit === 'function' && trigger.matches('button, input[type="submit"], input[type="image"]')) {
                        form.requestSubmit(trigger);
                    } else if (typeof form.requestSubmit === 'function') {
                        form.requestSubmit();
                    } else {
                        if (trigger.name) {
                            var hidden = document.createElement('input');
                            hidden.type = 'hidden';
                            hidden.name = trigger.name;
                            hidden.value = trigger.value;
                            form.appendChild(hidden);
                        }
                        form.submit();
                    }
                    return;
                }

                trigger.dataset.confirmed = '1';
                trigger.click();
            }
        });
    }, true);

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || !form.hasAttribute('data-confirm')) {
            return;
        }
        if (form.dataset.confirmed === '1') {
            delete form.dataset.confirmed;
            return;
        }
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        var message = form.getAttribute('data-confirm') || 'Are you sure you want to continue?';
        var title = form.getAttribute('data-confirm-title') || 'Confirm Action';
        var okLabel = form.getAttribute('data-confirm-ok') || 'Confirm';
        var variant = form.getAttribute('data-confirm-variant') || 'btn-primary';

        openConfirm({
            message: message,
            title: title,
            okLabel: okLabel,
            variant: variant,
            onConfirm: function () {
                if (form.dataset.submitting === '1') {
                    return;
                }
                form.dataset.submitting = '1';
                form.dataset.confirmed = '1';
                if (typeof form.requestSubmit === 'function') {
                    form.requestSubmit();
                } else {
                    form.submit();
                }
            }
        });
    }, true);
}