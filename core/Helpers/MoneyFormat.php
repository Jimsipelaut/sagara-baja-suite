<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * MoneyFormat — satu tempat untuk semua format angka Indonesia.
 *
 * Uang selalu integer Rupiah dan ditampilkan "Rp 13.000.000".
 * Kuantitas desimal ditampilkan "1.250,50" (koma = desimal).
 *
 * Aturan parse (dipakai SAMA di PHP dan JS) supaya nilai yang diketik
 * kasir selalu kembali jadi angka polos sebelum disimpan:
 * - "Rp 13.000.000" / "13.000.000" / "13000000" -> 13000000.
 * - Bila ada koma, titik adalah pemisah ribuan dan koma adalah desimal:
 *   "1.250,5" -> 1250.5 ; "2,5" -> 2.5.
 * - Tanpa koma, titik dikelompokkan 3 digit berarti ribuan ("1.250" -> 1250),
 *   selebihnya titik adalah desimal ("2.5" -> 2.5).
 * - Tanda minus di depan dipertahankan, supaya nilai negatif tetap ditolak
 *   oleh validasi service seperti sebelumnya.
 * - Uang tidak punya sen: bagian setelah koma pada parse uang dibuang
 *   ("13.000.000,50" -> 13000000).
 */
class MoneyFormat {
    /**
     * Format integer Rupiah: 13000000 -> "Rp 13.000.000".
     */
    public static function rupiah( int $amount ): string {
        return 'Rp ' . number_format( $amount, 0, ',', '.' );
    }

    /**
     * Format desimal Indonesia: 1250.5 -> "1.250,50" (2 angka desimal).
     */
    public static function decimal( float $value, int $decimals = 2 ): string {
        return number_format( $value, $decimals, ',', '.' );
    }

    /**
     * Format kuantitas NILAI AKTUAL untuk dokumen cetak (0.16.1):
     * bilangan bulat tampil tanpa desimal (5 -> "5"), pecahan tampil
     * dengan koma desimal Indonesia TANPA nol ekor (2.5 -> "2,5";
     * 2.75 -> "2,75"), ribuan memakai pemisah titik (1000 -> "1.000").
     * Berbeda dari decimal() yang memaksa 2 angka desimal — dokumen
     * cetak (invoice, surat jalan, struk) harus menunjukkan jumlah
     * persis seperti yang terjual, bukan "5.00"/"5,00".
     * Presisi dibatasi 4 angka desimal (presisi kolom qty), nol ekor
     * dibuang.
     */
    public static function qty( float $value ): string {
        $rounded = round( $value, 4 );
        if ( abs( $rounded - round( $rounded ) ) < 0.00001 ) {
            return number_format( (float) round( $rounded ), 0, ',', '.' );
        }
        $s = number_format( $rounded, 4, ',', '.' );
        $s = rtrim( rtrim( $s, '0' ), ',' );
        return $s;
    }

    /**
     * Parse nilai POST menjadi integer Rupiah.
     * Menerima angka polos, "Rp 13.000.000", "13.000.000", "" (0), null (0).
     * WAJIB dipakai semua handler yang menerima input uang, supaya nilai
     * berformat "13.000.000" tidak lolos sebagai 13 (perangkap (int)).
     */
    public static function parse_post_money( $value ): int {
        if ( $value === null || $value === '' ) {
            return 0;
        }
        $s = trim( (string) $value );
        if ( $s === '' ) {
            return 0;
        }
        $neg = str_starts_with( $s, '-' );
        // Uang tidak punya sen: buang bagian setelah koma.
        $comma = strpos( $s, ',' );
        if ( $comma !== false ) {
            $s = substr( $s, 0, $comma );
        }
        $digits = preg_replace( '/\D/', '', $s );
        if ( $digits === '' || $digits === null ) {
            return 0;
        }
        $n = (int) $digits;
        return $neg ? -$n : $n;
    }

    /**
     * Parse nilai POST menjadi float desimal (kuantitas/stok).
     * Menerima "1.250,5", "2,5", "2.5", "1.250", "1250", "" (0.0).
     */
    public static function parse_post_decimal( $value ): float {
        if ( $value === null || $value === '' ) {
            return 0.0;
        }
        $s = str_replace( ' ', '', trim( (string) $value ) );
        if ( $s === '' ) {
            return 0.0;
        }
        $neg = str_starts_with( $s, '-' );
        if ( $neg ) {
            $s = substr( $s, 1 );
        }
        if ( strpos( $s, ',' ) !== false ) {
            $s = str_replace( '.', '', $s );
            $s = str_replace( ',', '.', $s );
            $n = (float) $s;
        } elseif ( preg_match( '/^\d{1,3}(?:\.\d{3})+$/', $s ) ) {
            $n = (float) str_replace( '.', '', $s );
        } else {
            $n = (float) $s;
        }
        return $neg ? -$n : $n;
    }

    /**
     * Blok <script> bersama untuk format-live di browser.
     * Dijaga supaya hanya keluar sekali per halaman (guard window).
     * Setiap renderer yang punya input angka cukup echo method ini sekali.
     *
     * Yang disediakan di window:
     * - parseRupiah(str) -> int ; formatRupiah(n) -> "Rp 13.000.000"
     * - formatMoneyInput(el) : format saat mengetik, kursor dipertahankan
     *   berdasarkan jumlah digit sebelum kursor (mengetik dari belakang
     *   maupun di tengah angka tetap mulus; paste polos/berformat diterima).
     * - setMoneyInput(el, n) : isi input uang dengan nilai terformat
     *   (dipakai tombol uang cepat di kasir).
     * - parseDecimal(str) -> float ; formatDecimal(n) -> "1.250,5"
     *   (maks 4 desimal seperti MoneyFormat::qty — 2,755 tidak
     *   dibulatkan diam-diam jadi 2,76; formatDecimalInput menjaga
     *   koma + nol ekor yang sedang diketik, mis. "2," dan "2,50")
     * - formatDecimalInput(el) : format saat mengetik untuk kuantitas.
     *
     * Auto-binder (tanpa inline oninput): input dengan atribut
     * data-sb-money / data-sb-decimal otomatis diformat saat mengetik
     * (delegation, jadi baris yang ditambah dinamis pun ikut terformat),
     * nilai awal dari server diformat saat halaman dimuat, dan format
     * di-strip jadi angka polos saat form di-submit (fase capture, sebelum
     * FormData dibuat) — server tetap menerima angka polos.
     */
    public static function script(): string {
        return <<<'JS'
<script>
(function () {
    if (window.__sbNumberFormatLoaded) { return; }
    window.__sbNumberFormatLoaded = true;

    window.parseRupiah = function (str) {
        if (str === null || str === undefined) { return 0; }
        var s = String(str).trim();
        if (s === '') { return 0; }
        var neg = s.charAt(0) === '-';
        var digits = s.split(',')[0].replace(/\D/g, '');
        if (digits === '') { return 0; }
        var n = parseInt(digits, 10);
        return neg ? -n : n;
    };

    window.formatRupiah = function (n) {
        n = parseInt(n, 10) || 0;
        return n === 0 ? 'Rp 0' : 'Rp ' + n.toLocaleString('id-ID');
    };

    function restoreCaretByDigits(el, digitsBefore) {
        if (!el.value) { el.setSelectionRange(0, 0); return; }
        if (digitsBefore === 0) {
            var prefix = el.value.indexOf('Rp ') === 0 ? 3 : 0;
            el.setSelectionRange(prefix, prefix);
            return;
        }
        var seen = 0;
        for (var i = 0; i < el.value.length; i++) {
            var ch = el.value[i];
            if (ch >= '0' && ch <= '9') {
                seen++;
                if (seen === digitsBefore) { el.setSelectionRange(i + 1, i + 1); return; }
            }
        }
        el.setSelectionRange(el.value.length, el.value.length);
    }

    window.formatMoneyInput = function (el) {
        var raw = el.value;
        var caret = (el.selectionStart === null) ? raw.length : el.selectionStart;
        var digitsBefore = raw.slice(0, caret).replace(/\D/g, '').length;
        var num = window.parseRupiah(raw);
        el.value = num === 0 ? '' : 'Rp ' + num.toLocaleString('id-ID');
        restoreCaretByDigits(el, digitsBefore);
    };

    window.setMoneyInput = function (el, n) {
        n = parseInt(n, 10) || 0;
        el.value = n > 0 ? 'Rp ' + n.toLocaleString('id-ID') : '';
    };

    window.parseDecimal = function (str) {
        if (str === null || str === undefined) { return 0; }
        var s = String(str).replace(/\s/g, '');
        if (s === '') { return 0; }
        var neg = s.charAt(0) === '-';
        if (neg) { s = s.slice(1); }
        var n;
        if (s.indexOf(',') !== -1) {
            n = parseFloat(s.replace(/\./g, '').replace(',', '.'));
        } else if (/^\d{1,3}(?:\.\d{3})+$/.test(s)) {
            n = parseFloat(s.replace(/\./g, ''));
        } else {
            n = parseFloat(s);
        }
        if (isNaN(n)) { return 0; }
        return neg ? -n : n;
    };

    window.formatDecimal = function (n) {
        n = parseFloat(n);
        if (isNaN(n)) { return ''; }
        return n.toLocaleString('id-ID', { maximumFractionDigits: 4 });
    };

    window.formatDecimalInput = function (el) {
        var raw = String(el.value);
        if (raw.trim() === '') { el.value = ''; return; }
        var caret = (el.selectionStart === null || el.selectionStart === undefined) ? raw.length : el.selectionStart;
        var beforeCaret = raw.slice(0, caret);
        var digitsBefore = beforeCaret.replace(/\D/g, '').length;
        var commaBeforeCaret = beforeCaret.indexOf(',') !== -1
            || (beforeCaret.indexOf('.') !== -1 && !/^\d{1,3}(?:\.\d{3})+$/.test(raw.trim().replace(/^-/, '')));
        var neg = raw.trim().charAt(0) === '-';
        var body = raw.replace(/\s/g, '').replace(/^-/, '');
        var intPart;
        var fracPart = null;
        if (body.indexOf(',') !== -1) {
            // Koma desimal Indonesia: bagian pecahan dipertahankan
            // persis seperti diketik ("2," tetap "2,", "2,50" tetap
            // "2,50", "2,755" tidak dibulatkan).
            var pieces = body.split(',');
            intPart = pieces[0].replace(/\D/g, '');
            fracPart = pieces.slice(1).join('').replace(/\D/g, '');
        } else if (/^\d{1,3}(?:\.\d{3})+$/.test(body)) {
            // "1.250" = ribuan (semantik parseDecimal lama).
            intPart = body.replace(/\./g, '');
        } else if (body.indexOf('.') !== -1) {
            // Titik desimal tak-ambigu ("2.75") dinormalkan ke koma.
            var dotPieces = body.split('.');
            intPart = dotPieces[0].replace(/\D/g, '');
            fracPart = dotPieces.slice(1).join('').replace(/\D/g, '');
        } else {
            intPart = body.replace(/\D/g, '');
        }
        if (intPart === '' && (fracPart === null || fracPart === '')) {
            el.value = neg ? '-' : '';
            return;
        }
        var intText = (intPart === '' ? '0' : Number(intPart).toLocaleString('id-ID'));
        el.value = (neg ? '-' : '') + intText + (fracPart === null ? '' : ',' + fracPart);
        // Kursor: sesudah digit yang sama seperti sebelum format;
        // bila kursor tadi sesudah koma, tetap sesudah koma.
        var intDigits = intPart === '' ? 1 : intPart.replace(/^0+(?=\d)/, '').length;
        var targetDigits = Math.min(digitsBefore, el.value.replace(/\D/g, '').length);
        var seen = 0;
        var pos = el.value.length;
        for (var i = 0; i < el.value.length; i++) {
            var ch = el.value[i];
            if (ch >= '0' && ch <= '9') {
                seen++;
                if (seen === targetDigits) { pos = i + 1; break; }
            }
        }
        if (commaBeforeCaret && targetDigits <= intDigits) {
            var commaPos = el.value.indexOf(',');
            if (commaPos !== -1 && pos <= commaPos) { pos = commaPos + 1; }
        }
        if (el.setSelectionRange) { el.setSelectionRange(pos, pos); }
    };

    function formatInitialValues() {
        document.querySelectorAll('input[data-sb-money]').forEach(function (el) {
            if (el.value.trim() === '') { return; }
            var n = window.parseRupiah(el.value);
            if (n > 0) { el.value = 'Rp ' + n.toLocaleString('id-ID'); }
        });
        document.querySelectorAll('input[data-sb-decimal]').forEach(function (el) {
            if (el.value.trim() === '') { return; }
            el.value = window.formatDecimal(window.parseDecimal(el.value));
        });
    }

    document.addEventListener('input', function (e) {
        var el = e.target;
        if (!el || el.tagName !== 'INPUT') { return; }
        if (el.hasAttribute('oninput')) { return; }
        if (el.hasAttribute('data-sb-money')) { window.formatMoneyInput(el); }
        else if (el.hasAttribute('data-sb-decimal')) { window.formatDecimalInput(el); }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) { return; }
        var money = form.querySelectorAll('input[data-sb-money]');
        var dec = form.querySelectorAll('input[data-sb-decimal]');
        if (money.length === 0 && dec.length === 0) { return; }
        money.forEach(function (el) { el.value = String(window.parseRupiah(el.value)); });
        dec.forEach(function (el) { el.value = String(window.parseDecimal(el.value)); });
        setTimeout(function () {
            money.forEach(function (el) {
                var n = window.parseRupiah(el.value);
                el.value = n > 0 ? 'Rp ' + n.toLocaleString('id-ID') : 'Rp 0';
            });
            dec.forEach(function (el) {
                if (el.value.trim() !== '') { el.value = window.formatDecimal(window.parseDecimal(el.value)); }
            });
        }, 0);
    }, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', formatInitialValues);
    } else {
        formatInitialValues();
    }
})();
</script>
JS;
    }
}
