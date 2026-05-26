        </div><!-- End Page Content -->
    </main>
</div><!-- End Flex -->

<script>
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');
    sidebar.classList.toggle('-translate-x-full');
    overlay.classList.toggle('hidden');

    // Toggle body class for map interaction control
    const isOpen = !sidebar.classList.contains('-translate-x-full');
    document.body.classList.toggle('sidebar-open', isOpen);

    // Disable/enable Leaflet map interactions when sidebar is open on mobile
    if (window.innerWidth < 1024) {
        document.querySelectorAll('.leaflet-container').forEach(function(container) {
            const mapInstance = container._leaflet_map;
            if (!mapInstance) return;
            if (isOpen) {
                mapInstance.dragging.disable();
                mapInstance.touchZoom.disable();
                mapInstance.scrollWheelZoom.disable();
                mapInstance.doubleClickZoom.disable();
                if (mapInstance.tap) mapInstance.tap.disable();
            } else {
                mapInstance.dragging.enable();
                mapInstance.touchZoom.enable();
                mapInstance.scrollWheelZoom.enable();
                mapInstance.doubleClickZoom.enable();
                if (mapInstance.tap) mapInstance.tap.enable();
            }
        });
    }
}

// Close sidebar on window resize to desktop
window.addEventListener('resize', () => {
    if (window.innerWidth >= 1024) {
        document.getElementById('sidebar').classList.remove('-translate-x-full');
        document.getElementById('sidebarOverlay').classList.add('hidden');
        document.body.classList.remove('sidebar-open');

        // Re-enable map interactions on desktop
        document.querySelectorAll('.leaflet-container').forEach(function(container) {
            const mapInstance = container._leaflet_map;
            if (!mapInstance) return;
            mapInstance.dragging.enable();
            mapInstance.touchZoom.enable();
            mapInstance.scrollWheelZoom.enable();
            mapInstance.doubleClickZoom.enable();
            if (mapInstance.tap) mapInstance.tap.enable();
        });
    }
});

/**
 * Government-style confirmation modal.
 * Replaces browser confirm() with a clean modal dialog.
 *
 * @param {Object} opts
 * @param {string} opts.title       - Modal header title
 * @param {string} opts.message     - Body text
 * @param {string} opts.confirmText - Confirm button label (default: "Confirm")
 * @param {string} opts.cancelText  - Cancel button label  (default: "Cancel")
 * @param {string} opts.style       - Button style: "danger"|"success"|"primary"|"warning" (default: "primary")
 * @param {HTMLFormElement|null} opts.form - If provided, submits this form on confirm
 * @param {string|null} opts.href   - If provided, navigates to this URL on confirm
 * @param {Function|null} opts.onConfirm - Callback on confirm (if no form/href)
 */
function confirmAction(opts) {
    // Remove any existing modal first
    const existing = document.getElementById('govConfirmOverlay');
    if (existing) existing.remove();

    const style = opts.style || 'primary';
    const btnClass = 'gov-btn gov-btn-' + style;
    const overlay = document.createElement('div');
    overlay.className = 'gov-modal-overlay';
    overlay.id = 'govConfirmOverlay';
    overlay.innerHTML = `
        <div class="gov-modal">
            <div class="gov-modal-header">
                <h3 class="gov-modal-title">${opts.title || 'Confirm Action'}</h3>
                <button class="gov-modal-close" onclick="closeGovModal()" aria-label="Close">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="gov-modal-body">${opts.message || 'Are you sure you want to proceed?'}</div>
            <div class="gov-modal-footer">
                <button class="gov-btn gov-btn-cancel" onclick="closeGovModal()">${opts.cancelText || 'Cancel'}</button>
                <button class="${btnClass}" id="govConfirmBtn">${opts.confirmText || 'Confirm'}</button>
            </div>
        </div>
    `;
    document.body.appendChild(overlay);

    // Close on overlay click
    overlay.addEventListener('click', function(e) {
        if (e.target === overlay) closeGovModal();
    });

    // Close on Escape
    const escHandler = function(e) {
        if (e.key === 'Escape') closeGovModal();
    };
    document.addEventListener('keydown', escHandler);
    overlay._escHandler = escHandler;

    // Confirm action
    document.getElementById('govConfirmBtn').addEventListener('click', function() {
        closeGovModal();
        if (opts.form) {
            // Inject the submit button's name so the backend handler matches
            // (form.submit() does NOT include the triggering button's name/value)
            if (opts.submitName) {
                let inp = opts.form.querySelector('input[name="' + opts.submitName + '"]');
                if (!inp) {
                    inp = document.createElement('input');
                    inp.type = 'hidden';
                    inp.name = opts.submitName;
                    opts.form.appendChild(inp);
                }
                inp.value = opts.submitValue || '1';
            }
            // Set confirmed flag to bypass onsubmit re-trigger
            opts.form._govConfirmed = true;
            opts.form.submit();
        } else if (opts.href) {
            window.location.href = opts.href;
        } else if (opts.onConfirm) {
            opts.onConfirm();
        }
    });

    // Focus confirm button
    setTimeout(() => document.getElementById('govConfirmBtn')?.focus(), 50);
}

function closeGovModal() {
    const overlay = document.getElementById('govConfirmOverlay');
    if (overlay) {
        if (overlay._escHandler) document.removeEventListener('keydown', overlay._escHandler);
        overlay.remove();
    }
}
// ─── Real-time Clock ───
(function() {
    const clockEl = document.getElementById('realTimeClock');
    if (!clockEl) return;
    function updateClock() {
        const now = new Date();
        const months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];
        const month = months[now.getMonth()];
        const day = String(now.getDate()).padStart(2, '0');
        const year = now.getFullYear();
        let hours = now.getHours();
        const ampm = hours >= 12 ? 'PM' : 'AM';
        hours = hours % 12 || 12;
        const minutes = String(now.getMinutes()).padStart(2, '0');
        const seconds = String(now.getSeconds()).padStart(2, '0');
        clockEl.textContent = `${month} ${day}, ${year} · ${hours}:${minutes}:${seconds} ${ampm}`;
    }
    updateClock();
    setInterval(updateClock, 1000);
})();

// ─── Connectivity Monitor — Auto-Save & Auto-Logout ───
(function() {
    const APP_URL_BASE = document.querySelector('meta[name="app-url"]')?.content || '';
    const HEARTBEAT_URL = APP_URL_BASE + '/api/heartbeat.php';
    const LOGOUT_URL = APP_URL_BASE + '/auth/logout.php';
    const TIMEOUT_SECONDS = 30;
    const HEARTBEAT_INTERVAL = 15000; // 15 seconds
    const STORAGE_KEY = 'st_autosave_forms';

    let disconnected = false;
    let countdownTimer = null;
    let secondsLeft = TIMEOUT_SECONDS;
    let overlayEl = null;

    // ── Auto-save: serialize all visible forms ──
    function autoSaveForms() {
        const formData = {};
        document.querySelectorAll('form').forEach((form, fi) => {
            const inputs = {};
            form.querySelectorAll('input, textarea, select').forEach(el => {
                if (el.type === 'hidden' || el.type === 'file' || el.type === 'password' || !el.name) return;
                if (el.type === 'checkbox' || el.type === 'radio') {
                    inputs[el.name] = el.checked;
                } else {
                    inputs[el.name] = el.value;
                }
            });
            if (Object.keys(inputs).length > 0) {
                formData['form_' + fi] = inputs;
            }
        });
        if (Object.keys(formData).length > 0) {
            try { localStorage.setItem(STORAGE_KEY, JSON.stringify(formData)); } catch(e) {}
        }
    }

    // ── Restore saved form data ──
    function restoreForms() {
        try {
            const saved = localStorage.getItem(STORAGE_KEY);
            if (!saved) return;
            const formData = JSON.parse(saved);
            document.querySelectorAll('form').forEach((form, fi) => {
                const inputs = formData['form_' + fi];
                if (!inputs) return;
                Object.keys(inputs).forEach(name => {
                    const el = form.querySelector(`[name="${name}"]`);
                    if (!el || el.type === 'hidden' || el.type === 'file' || el.type === 'password') return;
                    if (el.type === 'checkbox' || el.type === 'radio') {
                        el.checked = inputs[name];
                    } else {
                        el.value = inputs[name];
                    }
                });
            });
            localStorage.removeItem(STORAGE_KEY);
        } catch(e) {}
    }

    // ── Overlay UI ──
    function showDisconnectOverlay() {
        if (overlayEl) return;
        overlayEl = document.createElement('div');
        overlayEl.id = 'st-disconnect-overlay';
        overlayEl.style.cssText = 'position:fixed;inset:0;z-index:99999;background:rgba(15,23,42,0.85);display:flex;align-items:center;justify-content:center;backdrop-filter:blur(6px);animation:fadeIn 0.2s ease;';
        overlayEl.innerHTML = `
            <div style="background:#fff;border-radius:16px;padding:32px 36px;max-width:420px;width:90%;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,0.3);font-family:'Inter',sans-serif;">
                <div style="width:56px;height:56px;margin:0 auto 16px;background:#fef2f2;border-radius:50%;display:flex;align-items:center;justify-content:center;">
                    <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#ef4444" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="1" y1="1" x2="23" y2="23"/><path d="M16.72 11.06A10.94 10.94 0 0 1 19 12.55"/><path d="M5 12.55a10.94 10.94 0 0 1 5.17-2.39"/><path d="M10.71 5.05A16 16 0 0 1 22.56 9"/><path d="M1.42 9a15.91 15.91 0 0 1 4.7-2.88"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
                </div>
                <h3 style="font-size:18px;font-weight:700;color:#111827;margin-bottom:6px;">Connection Lost</h3>
                <p style="font-size:13px;color:#6b7280;margin-bottom:16px;line-height:1.5;">
                    Your internet connection was interrupted.<br>
                    Your work has been saved automatically.
                </p>
                <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:12px;margin-bottom:16px;">
                    <p style="font-size:13px;color:#dc2626;font-weight:600;">
                        Auto sign-out in <span id="st-countdown">${TIMEOUT_SECONDS}</span> seconds
                    </p>
                    <div style="margin-top:8px;height:4px;background:#fee2e2;border-radius:4px;overflow:hidden;">
                        <div id="st-countdown-bar" style="height:100%;background:#ef4444;border-radius:4px;transition:width 1s linear;width:100%;"></div>
                    </div>
                </div>
                <p style="font-size:11px;color:#9ca3af;">Reconnect to cancel the sign-out.</p>
            </div>`;
        document.body.appendChild(overlayEl);
    }

    function hideDisconnectOverlay() {
        if (overlayEl) {
            overlayEl.remove();
            overlayEl = null;
        }
    }

    // ── Countdown logic ──
    function startCountdown() {
        secondsLeft = TIMEOUT_SECONDS;
        const el = document.getElementById('st-countdown');
        const bar = document.getElementById('st-countdown-bar');
        countdownTimer = setInterval(() => {
            secondsLeft--;
            if (el) el.textContent = secondsLeft;
            if (bar) bar.style.width = ((secondsLeft / TIMEOUT_SECONDS) * 100) + '%';
            if (secondsLeft <= 0) {
                clearInterval(countdownTimer);
                window.location.href = LOGOUT_URL || '/';
            }
        }, 1000);
    }

    function stopCountdown() {
        if (countdownTimer) { clearInterval(countdownTimer); countdownTimer = null; }
    }

    // ── Heartbeat check ──
    function heartbeat() {
        if (disconnected) return;
        fetch(HEARTBEAT_URL, { method: 'GET', cache: 'no-store' })
            .then(r => { if (!r.ok) throw new Error('not ok'); })
            .catch(() => { if (!disconnected) handleDisconnect(); });
    }

    // ── Disconnect handler ──
    function handleDisconnect() {
        if (disconnected) return;
        disconnected = true;
        autoSaveForms();
        showDisconnectOverlay();
        startCountdown();
    }

    // ── Reconnect handler ──
    function handleReconnect() {
        if (!disconnected) return;
        // Verify with heartbeat before dismissing
        fetch(HEARTBEAT_URL, { method: 'GET', cache: 'no-store' })
            .then(r => { if (!r.ok) throw new Error(); return r.json(); })
            .then(() => {
                disconnected = false;
                stopCountdown();
                hideDisconnectOverlay();
                restoreForms();
            })
            .catch(() => { /* still offline, keep overlay */ });
    }

    // ── Event listeners ──
    window.addEventListener('offline', handleDisconnect);
    window.addEventListener('online', handleReconnect);

    // Periodic heartbeat
    setInterval(heartbeat, HEARTBEAT_INTERVAL);

    // Restore forms on page load (if user was reconnected after save)
    restoreForms();
})();
</script>
</body>
</html>
