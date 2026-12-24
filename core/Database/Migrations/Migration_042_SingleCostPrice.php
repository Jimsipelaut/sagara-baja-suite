<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_042_SingleCostPrice
 *
 * 0.17.90 (keputusan user 25 Des 2026, sesudah UAT: harga jual
 * Rp15.000 ditolak "di bawah modal Rp42.143" padahal modal master
 * sudah dibetulkan Ramdan jadi Rp10.000): SATU harga modal per
 * barang. Sebelumnya ada dua angka — cost_price (modal master
 * Ramdan) dan avg_cost (HPP rata-rata penerimaan) — dan yang
 * dipakai menolak penjualan/menjurnal HPP adalah avg_cost, jadi
 * membetulkan modal master tidak mengubah apa pun.
 *
 * Penyatuan data lama:
 * - cost_price > 0 (modal yang Ramdan isi): modal itu yang berlaku,
 *   avg_cost disamakan ke cost_price.
 * - cost_price = 0 tapi ada avg_cost/harga beli terakhir: angka itu
 *   menjadi modalnya (cost_price = bulatnya, avg_cost disamakan).
 * - Keduanya kosong: tetap tanpa dasar biaya.
 *
 * Migrasi TIDAK menjurnal selisih valuasi lama (tidak ada pelaku/
 * tanggal transaksi yang sah saat aktivasi); selisih berikutnya
 * dijurnal saat Ramdan mengubah modal (ProductRepository::update:
 * audit product_cost_change + jurnal 1104 vs 5107 sebesar
 * qty stok × selisih modal) atau saat penerimaan barang
 * merata-rata modal. Idempoten: dijalankan ulang tidak mengubah
 * baris yang sudah satu modal.
 *
 * Migrasi hanya berjalan saat plugin di-AKTIFKAN — sesudah update
 * nonaktifkan lalu aktifkan lagi sekali.
 */
class Migration_042_SingleCostPrice {
	private \wpdb $wpdb;
	private string $prefix;

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'products';
		// Satu UPDATE: MySQL menilai assignment kiri-ke-kanan, jadi
		// avg_cost memakai cost_price yang baru disatukan.
		$this->wpdb->query(
			"UPDATE `{$table}` SET "
			. "cost_price = CASE WHEN cost_price > 0 THEN cost_price "
			. "ELSE ROUND(COALESCE(avg_cost, last_purchase_cost, 0)) END, "
			. "avg_cost = CASE WHEN cost_price > 0 THEN cost_price "
			. "ELSE avg_cost END"
		);
	}

	public function down(): void {
		// Penyatuan modal tidak bisa dibalik (angka lama yang kalah
		// tidak disimpan) — down() sengaja kosong.
	}
}
