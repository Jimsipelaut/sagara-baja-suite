<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
    exit;
}

/**
 * PaymentMethod — satu tempat untuk label metode pembayaran penjualan.
 *
 * Keputusan user 14 Des 2026: pembayaran non-tunai cukup DICATAT
 * metodenya (tunai/transfer/QRIS/kasbon) tanpa payment gateway —
 * kasir memastikan uang masuk sendiri (cek mutasi/scan berhasil),
 * lalu mencatatnya di POS. Label di sini dipakai sama di POS,
 * daftar/detail penjualan, dan cetakan nota/invoice supaya kasir
 * dan pelanggan membaca kata yang sama di semua tempat.
 */
class PaymentMethod {
    /** Metode yang dikenal jalur penjualan. */
    public const ALL = [ 'tunai', 'transfer', 'qris', 'kasbon' ];

    /**
     * Label bahasa sehari-hari untuk satu metode.
     * Metode tak dikenal ditampilkan apa adanya (data lama).
     */
    public static function label( string $method ): string {
        return match ( $method ) {
            'tunai'    => 'Tunai',
            'transfer' => 'Transfer',
            'qris'     => 'QRIS',
            'kasbon'   => 'Kasbon / Tempo',
            default    => $method,
        };
    }

    /**
     * Ringkasan metode dari baris pembayaran satu penjualan,
     * mis. "Tunai", "Transfer", "Kasbon / Tempo", atau
     * "Tunai + Transfer" untuk pelunasan bertahap beda metode.
     * Tanpa baris pembayaran: "—" (belum ada yang tercatat).
     *
     * @param array<int, array{method?:string}> $payments
     */
    public static function summary( array $payments ): string {
        $labels = [];
        foreach ( $payments as $p ) {
            $label = self::label( (string) ( $p['method'] ?? '' ) );
            if ( $label !== '' && ! in_array( $label, $labels, true ) ) {
                $labels[] = $label;
            }
        }
        return $labels ? implode( ' + ', $labels ) : '—';
    }
}
