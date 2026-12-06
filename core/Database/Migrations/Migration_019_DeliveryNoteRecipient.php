<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_019_DeliveryNoteRecipient
 *
 * Menambah kolom penerima pengiriman ke sb_delivery_notes (0.16.1):
 *   recipient_name    — nama penerima barang di lokasi antar
 *   recipient_address — alamat pengiriman
 *   recipient_phone   — telepon penerima
 *
 * Latar (bug laporan user dari pengujian lokal): surat jalan tercetak
 * TIDAK memuat penerima & alamat pengiriman sama sekali — tabel hanya
 * punya kendaraan/driver/catatan, dan renderer cetak hanya bisa
 * menampilkan blok Pelanggan dari master pelanggan penjualan; untuk
 * penjualan umum tidak ada apa pun yang tercetak. Padahal penerima di
 * lokasi antar sering berbeda dari pembeli (mis. proyek/tukang).
 *
 * Ketiga kolom NULL-able: surat jalan lama tetap valid, dan renderer
 * memakai rantai fallback penerima tersimpan → data pelanggan →
 * "Umum". Isian penerima diisi awal dari data pelanggan saat
 * pembuatan dan dapat diubah (DeliveryNoteService::create).
 *
 * Idempoten (pola Migration_018): setiap kolom hanya ditambah bila
 * belum ada; down() hanya melepas kolom yang ada.
 */
class Migration_019_DeliveryNoteRecipient {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<string,string> Nama kolom => definisi SQL. */
	private const COLUMNS = [
		'recipient_name'    => "VARCHAR(150) DEFAULT NULL AFTER `driver_name`",
		'recipient_address' => "TEXT DEFAULT NULL AFTER `recipient_name`",
		'recipient_phone'   => "VARCHAR(50) DEFAULT NULL AFTER `recipient_address`",
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$table = $this->prefix . 'delivery_notes';

		foreach ( self::COLUMNS as $column => $definition ) {
			if ( $this->has_column( $table, $column ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}"
			);
		}
	}

	public function down(): void {
		$table = $this->prefix . 'delivery_notes';

		foreach ( array_reverse( array_keys( self::COLUMNS ) ) as $column ) {
			if ( ! $this->has_column( $table, $column ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` DROP COLUMN `{$column}`"
			);
		}
	}

	private function has_column( string $table, string $column ): bool {
		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		return ! empty( $has );
	}
}
