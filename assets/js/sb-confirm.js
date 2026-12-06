/**
 * SbConfirm — modal konfirmasi terpusat gaya aplikasi Sagara Baja (0.17.2).
 *
 * Menggantikan SEMUA dialog konfirmasi bawaan browser: front-end
 * (data-sb-confirm di sb-sync.js + POS) dan wp-admin (form dengan
 * atribut data-sb-confirm). Modal tampil DI TENGAH layar dengan gaya
 * aplikasi (bukan dialog default browser).
 *
 * Penggunaan:
 *   SbConfirm.show('Hapus barang ini?').then(function(ok) { ... });
 *   SbConfirm.show('Kunci periode ini?', { confirmLabel: 'Ya, Kunci' })
 *
 * Form dengan atribut data-sb-confirm ditangani otomatis lewat
 * delegated submit listener — KECUALI form data-sb-form (ditangani
 * sb-sync.js sendiri, yang juga memakai SbConfirm.show()).
 */
(function () {
    'use strict';

    var overlay = null;
    var msgEl = null;
    var confirmBtn = null;
    var cancelBtn = null;
    var pendingResolve = null;
    var lastFocused = null;

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'sb-confirm-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.innerHTML =
            '<div class="sb-confirm-dialog">' +
            '<p class="sb-confirm-message"></p>' +
            '<div class="sb-confirm-actions">' +
            '<button type="button" class="sb-confirm-btn sb-confirm-cancel">Batal</button>' +
            '<button type="button" class="sb-confirm-btn sb-confirm-ok">Ya, Lanjutkan</button>' +
            '</div>' +
            '</div>';
        document.body.appendChild(overlay);
        msgEl = overlay.querySelector('.sb-confirm-message');
        confirmBtn = overlay.querySelector('.sb-confirm-ok');
        cancelBtn = overlay.querySelector('.sb-confirm-cancel');

        confirmBtn.addEventListener('click', function () { close(true); });
        cancelBtn.addEventListener('click', function () { close(false); });
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) { close(false); }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && overlay && overlay.classList.contains('sb-confirm-open')) {
                close(false);
            }
        });
    }

    function close(result) {
        if (!overlay) { return; }
        overlay.classList.remove('sb-confirm-open');
        var resolve = pendingResolve;
        pendingResolve = null;
        if (lastFocused && lastFocused.focus) { lastFocused.focus(); }
        lastFocused = null;
        if (resolve) { resolve(result); }
    }

    function show(message, opts) {
        opts = opts || {};
        if (!overlay) { build(); }
        // Bila sudah ada modal terbuka, tolak yang lama sebagai batal.
        if (pendingResolve) { close(false); }
        msgEl.textContent = message || 'Lanjutkan tindakan ini?';
        confirmBtn.textContent = opts.confirmLabel || 'Ya, Lanjutkan';
        cancelBtn.textContent = opts.cancelLabel || 'Batal';
        lastFocused = document.activeElement;
        overlay.classList.add('sb-confirm-open');
        confirmBtn.focus();
        return new Promise(function (resolve) { pendingResolve = resolve; });
    }

    window.SbConfirm = { show: show };

    // ── Penanganan otomatis form wp-admin / halaman biasa ───────────────
    // Form dengan data-sb-confirm: tahan submit, tampilkan modal, lanjutkan
    // hanya bila pengguna menekan "Ya, Lanjutkan". Form data-sb-form
    // dilewati — sb-sync.js menanganinya sendiri (juga via SbConfirm).
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.getAttribute) { return; }
        var msg = form.getAttribute('data-sb-confirm');
        if (!msg) { return; }
        if (form.hasAttribute('data-sb-form')) { return; }
        if (form.getAttribute('data-sb-confirmed') === '1') {
            form.removeAttribute('data-sb-confirmed');
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        show(msg).then(function (ok) {
            if (!ok) { return; }
            form.setAttribute('data-sb-confirmed', '1');
            if (form.requestSubmit) {
                var btn = form.querySelector('button[type="submit"], input[type="submit"]');
                if (btn) { form.requestSubmit(btn); } else { form.requestSubmit(); }
            } else {
                form.submit();
            }
        });
    }, true);
    // ── Tombol submit dengan data-sb-confirm (pola wp-admin) ─────────────
    // Tombol yang membawa data-sb-confirm sendiri (form-nya tidak):
    // tahan klik, tampilkan modal, lanjutkan submit bila pengguna setuju.
    // Bila form-nya sendiri punya data-sb-confirm, submit listener di
    // atas yang menangani — lewati agar modal tidak muncul dua kali.
    document.addEventListener('click', function (e) {
        var btn = e.target && e.target.closest ? e.target.closest('[data-sb-confirm]') : null;
        if (!btn || btn.tagName === 'FORM') { return; }
        var form = btn.closest ? btn.closest('form') : null;
        if (!form || form.hasAttribute('data-sb-confirm')) { return; }
        e.preventDefault();
        e.stopPropagation();
        show(btn.getAttribute('data-sb-confirm')).then(function (ok) {
            if (!ok) { return; }
            if (form.requestSubmit) { form.requestSubmit(btn); } else { form.submit(); }
        });
    }, true);
})();
