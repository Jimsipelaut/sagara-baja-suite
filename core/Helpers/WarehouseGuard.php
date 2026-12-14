<?php
namespace SagaraBaja\Core\Helpers;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Penjaga gudang (SEDANG Tema 5, 0.17.33): gudang fiktif/nonaktif
 * dulu diterima jalur stok/shift/PO karena pilihan form saja yang
 * menyaring is_active — POST langsung dengan warehouse_id karangan
 * atau gudang yang sudah dinonaktifkan tetap membuat saldo/mutasi/
 * shift/PO di gudang itu. Semua jalur tulis kini memeriksa baris
 * gudangnya di service lewat helper ini.
 *
 * Pengecualian pembalik: mutasi yang membatalkan dokumen lama
 * (void penjualan, retur, void retur) hanya mewajibkan gudang ADA —
 * menonaktifkan gudang tidak boleh mengunci pembatalan dokumen yang
 * terbit saat gudang masih aktif. Pemanggil memilih lewat
 * $require_active.
 */
final class WarehouseGuard {

	/**
	 * @throws \InvalidArgumentException bila gudang tidak ditemukan,
	 *         atau (bila $require_active) sudah nonaktif.
	 * @return array Baris gudang.
	 */
	public static function assertWarehouse( \wpdb $wpdb, int $warehouse_id, bool $require_active = true ): array {
		if ( $warehouse_id <= 0 ) {
			throw new \InvalidArgumentException( 'Gudang wajib dipilih.' );
		}
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, code, name, is_active FROM {$wpdb->prefix}sb_warehouses WHERE id = %d",
				$warehouse_id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			throw new \InvalidArgumentException( "Gudang ID {$warehouse_id} tidak ditemukan." );
		}
		if ( $require_active && (int) ( $row['is_active'] ?? 1 ) !== 1 ) {
			$name = trim( (string) ( $row['name'] ?? '' ) );
			throw new \InvalidArgumentException(
				'Gudang ' . ( $name !== '' ? "'{$name}' " : '' ) . "sudah nonaktif — transaksi baru tidak bisa memakai gudang ini."
			);
		}
		return $row;
	}
}
