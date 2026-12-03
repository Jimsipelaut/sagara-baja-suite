/*
 * Sagara Baja Suite — mesin sinkron tanpa refresh (Fase 3).
 *
 * - Form halaman depan (form[data-sb-form]) dikirim via AJAX ke
 *   admin-ajax.php dengan nama aksi yang sama seperti pasangan
 *   admin-post-nya; fragmen halaman diganti di tempat, tanpa reload.
 * - Versi data per modul diperiksa tiap ±20 detik; fragmen modul yang
 *   berubah dimuat ulang otomatis (sinkron antar-perangkat per interval
 *   polling — bukan push server).
 * - Antar-tab dalam browser yang sama: BroadcastChannel memberi tahu
 *   tab lain segera setelah ada penulisan yang berhasil.
 * - Navigasi antar-view di dalam satu modul (daftar ↔ detail ↔ form,
 *   tab, filter) juga tanpa reload (Fase 3.1): tautan ber-atribut
 *   data-sb-nav dan form GET ber-atribut data-sb-nav-form dimuat sebagai
 *   fragmen AJAX, URL diperbarui via pushState, dan ?view= tetap
 *   bekerja sebagai tautan langsung/fallback bila JS mati.
 */
(function () {
    'use strict';
    var cfg = window.SB_SYNC || {};
    var ajaxUrl = cfg.ajaxUrl || '/wp-admin/admin-ajax.php';
    var interval = parseInt(cfg.interval, 10) || 20000;
    var knownVersions = cfg.versions || {};

    var channel = null;
    try {
        if ('BroadcastChannel' in window) {
            channel = new BroadcastChannel('sb_data_sync');
        }
    } catch (e) { channel = null; }

    function fragmentEls(module) {
        return Array.prototype.slice.call(document.querySelectorAll('[data-sb-fragment="' + module + '"]'));
    }

    function pageModules() {
        var mods = {};
        Array.prototype.forEach.call(document.querySelectorAll('[data-sb-fragment]'), function (el) {
            mods[el.getAttribute('data-sb-fragment')] = true;
        });
        return Object.keys(mods);
    }

    function post(data) {
        var fd = new FormData();
        Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); });
    }

    function refreshFragment(module) {
        var els = fragmentEls(module);
        if (!els.length) { return Promise.resolve(); }
        var params = els[0].getAttribute('data-sb-params') || '{}';
        return post({ action: 'sb_fe_fragment', module: module, params: params })
            .then(function (res) {
                if (res && res.success && res.data) {
                    els.forEach(function (el) { el.innerHTML = res.data.html; });
                    if (res.data.versions) { knownVersions = res.data.versions; }
                    document.dispatchEvent(new CustomEvent('sb:fragment-updated', { detail: { module: module } }));
                }
            })
            .catch(function () { /* abaikan; siklus polling berikutnya mencoba lagi */ });
    }

    function refreshChanged(changed) {
        changed.forEach(function (module) { refreshFragment(module); });
    }

    function diffVersions(next) {
        var changed = [];
        Object.keys(next).forEach(function (m) {
            if ((knownVersions[m] || 0) !== next[m]) { changed.push(m); }
        });
        return changed;
    }

    function poll() {
        if (document.hidden) { return; }
        post({ action: 'sb_data_versions' })
            .then(function (res) {
                if (!res || !res.success || !res.data || !res.data.versions) { return; }
                var changed = diffVersions(res.data.versions).filter(function (m) {
                    return pageModules().indexOf(m) !== -1;
                });
                knownVersions = res.data.versions;
                refreshChanged(changed);
            })
            .catch(function () { /* abaikan */ });
    }

    if (channel) {
        channel.onmessage = function (ev) {
            var next = (ev.data && ev.data.versions) || null;
            if (!next) { return; }
            var changed = diffVersions(next).filter(function (m) {
                return pageModules().indexOf(m) !== -1;
            });
            knownVersions = next;
            refreshChanged(changed);
        };
    }

    function broadcast(versions) {
        if (channel && versions) {
            try { channel.postMessage({ versions: versions }); } catch (e) { /* abaikan */ }
        }
    }

    /* ---------- toast ---------- */
    var toastEl = null;
    function toast(message, ok) {
        if (!toastEl) {
            toastEl = document.createElement('div');
            toastEl.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:99999;max-width:360px;padding:12px 16px;border-radius:10px;background:#ffffff;box-shadow:0 8px 30px rgba(15,23,42,.25);font:14px/1.45 system-ui,sans-serif;color:#0f172a;border-left:5px solid #16a34a;';
            document.body.appendChild(toastEl);
        }
        toastEl.style.borderLeftColor = ok ? '#16a34a' : '#dc2626';
        toastEl.textContent = message;
        toastEl.style.display = 'block';
        window.clearTimeout(toastEl._t);
        toastEl._t = window.setTimeout(function () { toastEl.style.display = 'none'; }, 4500);
    }

    /* ---------- pengiriman form tanpa reload ---------- */
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-sb-form')) { return; }
        e.preventDefault();

        var confirmMsg = form.getAttribute('data-sb-confirm');
        if (confirmMsg && !window.confirm(confirmMsg)) { return; }

        var fragWrap = form.closest ? form.closest('[data-sb-fragment]') : null;
        var fd;
        try {
            fd = e.submitter ? new FormData(form, e.submitter) : new FormData(form);
        } catch (err) {
            fd = new FormData(form);
        }
        fd.append('sb_frag_params', fragWrap ? (fragWrap.getAttribute('data-sb-params') || '{}') : '{}');

        var buttons = form.querySelectorAll('button, input[type="submit"]');
        buttons.forEach(function (b) { b.disabled = true; });

        fetch(ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                buttons.forEach(function (b) { b.disabled = false; });
                if (!res || typeof res !== 'object') {
                    toast('Jawaban server tidak terbaca. Coba lagi.', false);
                    return;
                }
                if (!res.success) {
                    toast((res.data && res.data.message) || 'Gagal menyimpan.', false);
                    return;
                }
                var data = res.data || {};
                if (data.versions) {
                    knownVersions = data.versions;
                    broadcast(data.versions);
                }
                if (data.fragments) {
                    Object.keys(data.fragments).forEach(function (module) {
                        fragmentEls(module).forEach(function (el) {
                            el.innerHTML = data.fragments[module];
                            // Konteks fragmen bisa berpindah karena submit ini
                            // (mis. simpan PO baru -> detail PO): simpan params
                            // hasil ke pembungkus + URL agar penyegaran berkala
                            // dan tombol Back konsisten dengan view semasa.
                            if (data.frag_params) { setFragmentParams(el, data.frag_params); }
                        });
                        document.dispatchEvent(new CustomEvent('sb:fragment-updated', { detail: { module: module } }));
                    });
                    if (data.frag_params) { syncUrlToParams(data.frag_params); }
                }
                toast(data.message || 'Tersimpan.', true);
            })
            .catch(function () {
                buttons.forEach(function (b) { b.disabled = false; });
                toast('Koneksi gagal. Periksa jaringan lalu coba lagi.', false);
            });
    });

    /* ---------- navigasi antar-view tanpa reload (Fase 3.1) ---------- */
    function setFragmentParams(el, params) {
        el.setAttribute('data-sb-params', JSON.stringify(params || {}));
    }

    function paramsToQuery(params) {
        var qs = new URLSearchParams();
        Object.keys(params || {}).forEach(function (k) {
            var v = params[k];
            if (v === null || v === undefined || v === '') { return; }
            qs.append(k, v);
        });
        return qs.toString();
    }

    function syncUrlToParams(params) {
        var qs = paramsToQuery(params);
        var target = window.location.pathname + (qs ? '?' + qs : '');
        var current = window.location.pathname + window.location.search;
        try {
            if (target !== current) {
                history.pushState({ sbParams: params }, '', target);
            } else {
                history.replaceState({ sbParams: params }, '', target);
            }
        } catch (e) { /* riwayat tidak tersedia; abaikan */ }
    }

    function navigateFragment(wrap, params, url, push) {
        var module = wrap.getAttribute('data-sb-fragment');
        return post({ action: 'sb_fe_fragment', module: module, params: JSON.stringify(params || {}) })
            .then(function (res) {
                if (!res || !res.success || !res.data || typeof res.data.html !== 'string') {
                    throw new Error('fragmen tidak terbaca');
                }
                wrap.innerHTML = res.data.html;
                setFragmentParams(wrap, params);
                if (res.data.versions) { knownVersions = res.data.versions; }
                if (push && url) {
                    try { history.pushState({ sbParams: params }, '', url); } catch (e) { /* abaikan */ }
                }
                document.dispatchEvent(new CustomEvent('sb:fragment-updated', { detail: { module: module } }));
                if (wrap.scrollIntoView) { wrap.scrollIntoView({ block: 'start' }); }
            });
    }

    // Tautan di dalam fragmen yang menunjuk view lain pada halaman yang
    // sama: muat sebagai fragmen, bukan reload penuh. Tautan lintas
    // halaman (tile Dashboard, modul lain, cetak dokumen) dibiarkan
    // sebagai navigasi biasa.
    document.addEventListener('click', function (e) {
        var link = e.target.closest ? e.target.closest('a[data-sb-nav]') : null;
        if (!link) { return; }
        var wrap = link.closest ? link.closest('[data-sb-fragment]') : null;
        if (!wrap) { return; }
        var href = link.getAttribute('href') || '';
        try {
            if (new URL(href, window.location.href).pathname !== window.location.pathname) { return; }
        } catch (err) { return; }
        var params = {};
        try { params = JSON.parse(link.getAttribute('data-sb-params') || '{}'); } catch (err) { params = {}; }
        e.preventDefault();
        navigateFragment(wrap, params, href, true).catch(function () { window.location.href = href; });
    });

    // Form GET di dalam fragmen (filter status, cari, pilih bulan/gudang):
    // perlakukan sebagai navigasi fragmen dengan params dari isian form.
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.hasAttribute || !form.hasAttribute('data-sb-nav-form')) { return; }
        var wrap = form.closest ? form.closest('[data-sb-fragment]') : null;
        if (!wrap) { return; }
        e.preventDefault();
        var params = {};
        new FormData(form).forEach(function (v, k) { params[k] = v; });
        var qs = paramsToQuery(params);
        var url = window.location.pathname + (qs ? '?' + qs : '');
        navigateFragment(wrap, params, url, true).catch(function () { window.location.href = url; });
    });

    // Tombol Back/Forward: render ulang fragmen sesuai state/URL tujuan.
    window.addEventListener('popstate', function (e) {
        var wrap = document.querySelector('[data-sb-fragment]');
        if (!wrap) { return; }
        var params = (e.state && e.state.sbParams) || null;
        if (!params) {
            params = {};
            new URLSearchParams(window.location.search).forEach(function (v, k) { params[k] = v; });
        }
        navigateFragment(wrap, params, null, false).catch(function () { window.location.reload(); });
    });

    /* ---------- baris item dinamis (PO / formulir berbaris) ---------- */
    function renumberRows(tbody) {
        Array.prototype.forEach.call(tbody.querySelectorAll('tr'), function (row, i) {
            row.querySelectorAll('input, select, textarea').forEach(function (input) {
                if (input.name) {
                    input.name = input.name.replace(/\[\d+\]/, '[' + i + ']');
                }
            });
        });
    }

    document.addEventListener('click', function (e) {
        var addBtn = e.target.closest ? e.target.closest('[data-sb-add-item]') : null;
        if (addBtn) {
            var tbody = document.querySelector(addBtn.getAttribute('data-sb-add-item'));
            if (!tbody || !tbody.rows.length) { return; }
            var clone = tbody.rows[0].cloneNode(true);
            clone.querySelectorAll('input, textarea').forEach(function (input) { input.value = ''; });
            tbody.appendChild(clone);
            renumberRows(tbody);
            return;
        }
        var rmBtn = e.target.closest ? e.target.closest('[data-sb-remove-item]') : null;
        if (rmBtn) {
            var row = rmBtn.closest('tr');
            var body = row ? row.parentElement : null;
            if (row && body && body.rows.length > 1) {
                row.remove();
                renumberRows(body);
            }
        }
    });

    window.setInterval(poll, interval);
})();
