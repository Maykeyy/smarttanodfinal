/**
 * SmartTanod — Centralized Input Validation Library
 * 
 * Apply validation via data-validate attributes on form inputs:
 *   data-validate="name"        → Letters, spaces, periods, hyphens, apostrophes only
 *   data-validate="phone"       → Philippine format: 09XXXXXXXXX (11 digits)
 *   data-validate="email"       → Standard email
 *   data-validate="number-only" → Numbers only
 *   data-validate="date"        → Valid date (handled by type="date")
 *   data-validate="min-length"  → Minimum length (set data-min="N")
 *   data-validate="password"    → Minimum 6 characters
 * 
 * Usage: Add data-validate="type" to any input/textarea element.
 * The library auto-initializes on DOMContentLoaded.
 */
(function () {
    'use strict';

    const PATTERNS = {
        name:  /^[A-Za-zÀ-ÿÑñ\s.\-']+$/,
        phone: /^09\d{9}$/,
        email: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
        'number-only': /^\d+$/
    };

    const MESSAGES = {
        name:           'Only letters, spaces, periods, and hyphens are allowed.',
        phone:          'Enter a valid PH number: 09XXXXXXXXX (11 digits).',
        email:          'Enter a valid email address.',
        'number-only':  'Only numbers are allowed.',
        date:           'Enter a valid date.',
        'min-length':   'Minimum {min} characters required.',
        password:       'Password must be at least 6 characters.',
        required:       'This field is required.'
    };

    const RESTRICT_KEYS = {
        name: /[^A-Za-zÀ-ÿÑñ\s.\-']/g,
        phone: /[^0-9]/g,
        'number-only': /[^0-9]/g
    };

    /* ── Feedback UI ─────────────────────────────────────────────── */

    function showError(input, message) {
        clearFeedback(input);
        input.style.borderColor = '#ef4444';
        input.style.boxShadow = '0 0 0 2px rgba(239,68,68,0.15)';
        const hint = document.createElement('p');
        hint.className = 'st-validation-hint';
        hint.style.cssText = 'color:#ef4444;font-size:11px;margin-top:3px;display:flex;align-items:center;gap:4px;';
        hint.innerHTML = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>' + message;
        input.parentNode.appendChild(hint);
    }

    function showSuccess(input) {
        clearFeedback(input);
        input.style.borderColor = '#22c55e';
        input.style.boxShadow = '0 0 0 2px rgba(34,197,94,0.12)';
    }

    function clearFeedback(input) {
        input.style.borderColor = '';
        input.style.boxShadow = '';
        const existing = input.parentNode.querySelector('.st-validation-hint');
        if (existing) existing.remove();
    }

    /* ── Validation Logic ────────────────────────────────────────── */

    function validateField(input) {
        const type = input.getAttribute('data-validate');
        const value = input.value.trim();

        // Required check
        if (input.hasAttribute('required') && value === '') {
            showError(input, MESSAGES.required);
            return false;
        }

        // Don't validate empty optional fields
        if (value === '' && !input.hasAttribute('required')) {
            clearFeedback(input);
            return true;
        }

        switch (type) {
            case 'name':
            case 'phone':
            case 'email':
            case 'number-only': {
                const pattern = PATTERNS[type];
                if (!pattern.test(value)) {
                    showError(input, MESSAGES[type]);
                    return false;
                }
                // Phone length check
                if (type === 'phone' && value.length !== 11) {
                    showError(input, MESSAGES.phone);
                    return false;
                }
                break;
            }
            case 'password': {
                if (value.length < 6) {
                    showError(input, MESSAGES.password);
                    return false;
                }
                break;
            }
            case 'min-length': {
                const min = parseInt(input.getAttribute('data-min') || '1', 10);
                if (value.length < min) {
                    showError(input, MESSAGES['min-length'].replace('{min}', min));
                    return false;
                }
                break;
            }
            case 'date': {
                if (isNaN(Date.parse(value))) {
                    showError(input, MESSAGES.date);
                    return false;
                }
                break;
            }
        }

        showSuccess(input);
        return true;
    }

    /* ── Keystroke Restriction ───────────────────────────────────── */

    function restrictInput(input) {
        const type = input.getAttribute('data-validate');
        const restrictPattern = RESTRICT_KEYS[type];
        if (!restrictPattern) return;

        input.addEventListener('input', function () {
            const pos = this.selectionStart;
            const cleaned = this.value.replace(restrictPattern, '');
            if (cleaned !== this.value) {
                this.value = cleaned;
                this.setSelectionRange(pos - 1, pos - 1);
            }
        });

        // For phone, enforce max length
        if (type === 'phone') {
            input.setAttribute('maxlength', '11');
        }
    }

    /* ── Form Submit Guard ───────────────────────────────────────── */

    function guardForm(form) {
        form.addEventListener('submit', function (e) {
            // Skip if confirmed via gov modal
            if (form._govConfirmed) return;

            const fields = form.querySelectorAll('[data-validate]');
            let allValid = true;

            fields.forEach(function (field) {
                if (!validateField(field)) {
                    allValid = false;
                }
            });

            if (!allValid) {
                e.preventDefault();
                e.stopPropagation();
                // Scroll to first error
                const firstError = form.querySelector('.st-validation-hint');
                if (firstError) {
                    firstError.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
            }
        });
    }

    /* ── Auto-Initialization ─────────────────────────────────────── */

    function init() {
        const fields = document.querySelectorAll('[data-validate]');
        fields.forEach(function (field) {
            // Real-time validation on blur
            field.addEventListener('blur', function () {
                validateField(this);
            });

            // Clear error on focus
            field.addEventListener('focus', function () {
                clearFeedback(this);
            });

            // Keystroke restriction
            restrictInput(field);
        });

        // Guard all forms containing validated fields
        const forms = new Set();
        fields.forEach(function (field) {
            const form = field.closest('form');
            if (form && !forms.has(form)) {
                forms.add(form);
                guardForm(form);
            }
        });
    }

    // Initialize on DOM ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Expose for dynamic content (modals, AJAX-loaded forms)
    window.STValidation = {
        validate: validateField,
        init: init,
        showError: showError,
        showSuccess: showSuccess,
        clearFeedback: clearFeedback
    };
})();
