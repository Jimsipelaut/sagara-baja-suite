/**
 * SbNotify — pop-up pemberitahuan terpusat gaya aplikasi Sagara Baja (0.17.9).
 *
 * Menggantikan SEMUA alert() bawaan browser di POS: pop-up tampil
 * DI TENGAH layar dengan gaya aplikasi (bukan dialog default browser),
 * ikon centang beranimasi untuk sukses dan ikon silang untuk gagal.
 *
 * Penggunaan:
 *   SbNotify.show('Shift berhasil ditutup.', { variant: 'success', title: 'Shift Ditutup' });
 *   SbNotify.show('Transaksi berhasil diterbitkan.', {
 *       variant: 'success',
 *       title: 'Transaksi Berhasil Terbit',
 *       lines: [ 'No. Dokumen: NT-0001', 'Total: Rp 100.000' ]
 *   });
 *   SbNotify.show('Gagal membuka shift', { variant: 'error', title: 'Gagal Membuka Shift' });
 *
 * Mengembalikan Promise yang selesai saat pengguna menekan "OK"
 * (atau menutup lewat Escape / klik di luar dialog), sehingga alur
 * yang semula mengandalkan alert() yang memblokir — misalnya muat
 * ulang halaman setelah shift ditutup — bisa dirangkai dengan .then().
 *
 * Opsi printUrl (B3 lanjutan, uji staging 0.17.49): dialog menampilkan
 * tombol "Cetak Nota" yang membuka nota di tab baru dari gestur klik
 * pengguna. Cetak otomatis lewat iframe tersembunyi TIDAK dipakai lagi:
 * print() iframe memanggil pratinjau cetak modal Chrome yang memblokir
 * seluruh halaman — dialog sukses terlihat tapi OK/Enter tidak pernah
 * sampai ke halaman, dan nota tidak tampil sebagai tab.
 */
(function () {
    'use strict';

    var overlay = null;
    var iconEl = null;
    var titleEl = null;
    var msgEl = null;
    var linesEl = null;
    var okBtn = null;
    var printBtn = null;
    var printUrl = null;
    var pendingResolve = null;
    var lastFocused = null;

    var ICONS = {
        success: '<svg class="sb-notify-icon-svg" viewBox="0 0 52 52" aria-hidden="true">' +
            '<circle class="sb-notify-icon-circle" cx="26" cy="26" r="24" fill="none" />' +
            '<path class="sb-notify-icon-mark" fill="none" d="M14 27l8 8 16-16" />' +
            '</svg>',
        error: '<svg class="sb-notify-icon-svg" viewBox="0 0 52 52" aria-hidden="true">' +
            '<circle class="sb-notify-icon-circle" cx="26" cy="26" r="24" fill="none" />' +
            '<path class="sb-notify-icon-mark" fill="none" d="M17 17l18 18M35 17L17 35" />' +
            '</svg>'
    };

    function build() {
        overlay = document.createElement('div');
        overlay.className = 'sb-notify-overlay';
        overlay.setAttribute('role', 'dialog');
        overlay.setAttribute('aria-modal', 'true');
        overlay.innerHTML =
            '<div class="sb-notify-dialog">' +
            '<div class="sb-notify-icon"></div>' +
            '<h3 class="sb-notify-title"></h3>' +
            '<p class="sb-notify-message"></p>' +
            '<ul class="sb-notify-lines"></ul>' +
            '<div class="sb-notify-actions">' +
            '<button type="button" class="sb-notify-btn sb-notify-print" style="display:none;">Cetak Nota</button>' +
            '<button type="button" class="sb-notify-btn sb-notify-ok">OK</button>' +
            '</div>' +
            '</div>';
        document.body.appendChild(overlay);
        iconEl = overlay.querySelector('.sb-notify-icon');
        titleEl = overlay.querySelector('.sb-notify-title');
        msgEl = overlay.querySelector('.sb-notify-message');
        linesEl = overlay.querySelector('.sb-notify-lines');
        okBtn = overlay.querySelector('.sb-notify-ok');
        printBtn = overlay.querySelector('.sb-notify-print');

        // Delegasi di overlay: OK selalu menutup walau tombol diganti
        // ulang oleh render lain; klik latar juga menutup.
        overlay.addEventListener('click', function (e) {
            if (e.target.closest && e.target.closest('.sb-notify-print')) {
                if (printUrl) {
                    var win = window.open(printUrl, '_blank');
                    if (!win) { window.location.href = printUrl; }
                }
                if (okBtn) { okBtn.focus(); }
                return;
            }
            if (e.target === overlay || (e.target.closest && e.target.closest('.sb-notify-ok'))) {
                close();
            }
        });
        document.addEventListener('keydown', function (e) {
            if (!overlay || !overlay.classList.contains('sb-notify-open')) { return; }
            if (e.key === 'Escape') { close(); }
            // Enter menutup dialog (kecuali fokus di tombol Cetak,
            // yang Enter-nya memang untuk mencetak).
            if (e.key === 'Enter' && document.activeElement !== printBtn) {
                e.preventDefault();
                close();
            }
        });
    }

    function close() {
        if (!overlay) { return; }
        overlay.classList.remove('sb-notify-open');
        overlay.style.display = 'none';
        printUrl = null;
        var resolve = pendingResolve;
        pendingResolve = null;
        if (lastFocused && lastFocused.focus) { lastFocused.focus(); }
        lastFocused = null;
        if (resolve) { resolve(true); }
    }

    function show(message, opts) {
        opts = opts || {};
        if (!overlay) { build(); }
        // Bila sudah ada pemberitahuan terbuka, tutup yang lama dulu.
        if (pendingResolve) { close(); }
        var variant = opts.variant === 'error' ? 'error' : 'success';
        overlay.className = 'sb-notify-overlay sb-notify-' + variant;
        iconEl.innerHTML = ICONS[variant];
        titleEl.textContent = opts.title || (variant === 'error' ? 'Terjadi Kesalahan' : 'Berhasil');
        msgEl.textContent = message || '';
        msgEl.style.display = message ? '' : 'none';
        linesEl.innerHTML = '';
        var lines = opts.lines || [];
        lines.forEach(function (line) {
            var li = document.createElement('li');
            li.textContent = line;
            linesEl.appendChild(li);
        });
        linesEl.style.display = lines.length ? '' : 'none';
        okBtn.textContent = opts.okLabel || 'OK';
        printUrl = opts.printUrl || null;
        if (printBtn) {
            printBtn.textContent = opts.printLabel || 'Cetak Nota';
            printBtn.style.display = printUrl ? '' : 'none';
        }
        overlay.style.display = '';
        lastFocused = document.activeElement;
        // Mulai ulang animasi ikon setiap kali dialog dibuka.
        overlay.classList.remove('sb-notify-open');
        void overlay.offsetWidth;
        overlay.classList.add('sb-notify-open');
        setTimeout(function () { if (okBtn) { okBtn.focus(); } }, 0);
        return new Promise(function (resolve) { pendingResolve = resolve; });
    }

    window.SbNotify = { show: show };
})();
