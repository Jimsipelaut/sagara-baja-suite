<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_022_Vehicles
 *
 * Master kendaraan + referensi driver/kendaraan di surat jalan (0.17.3,
 * Fase C laporan pengujian user 6 Des 2026):
 *   sb_vehicles (baru)                 — kendaraan milik kantor:
 *     name      nama kendaraan (mis. "Truk Engkel")
 *     type      jenis kendaraan (mis. "Truk", "Pickup") — boleh kosong
 *     plate_no  NOMOR PLAT, wajib, unik (disimpan huruf besar, spasi
 *               tunggal) — inilah yang dipilih di form surat jalan
 *     is_active 1 = aktif, 0 = nonaktif
 *   sb_delivery_notes.vehicle_id        — referensi ke sb_vehicles
 *   sb_delivery_notes.driver_employee_id — referensi ke sb_employees
 *
 * Surat jalan tetap menyimpan snapshot teks vehicle_no / driver_name
 * (diisi dari master saat pembuatan) agar cetakan dan riwayat lama
 * tetap terbaca walau master berubah. Referensi baru dipakai form
 * (pemilih dari master) dan penjaga hapus.
 *
 * Idempoten (pola Migration_019/020): tabel dibuat IF NOT EXISTS;
 * setiap kolom hanya ditambah bila belum ada; down() hanya melepas
 * kolom yang ada dan menghapus tabel kendaraan.
 */
class Migration_022_Vehicles {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<string,string> Kolom baru di sb_delivery_notes => definisi SQL. */
	private const NOTE_COLUMNS = [
		'vehicle_id'         => 'BIGINT UNSIGNED NULL AFTER `driver_name`',
		'driver_employee_id' => 'BIGINT UNSIGNED NULL AFTER `vehicle_id`',
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		$charset = $this->wpdb->get_charset_collate();
		$p       = $this->prefix;

		$this->wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$p}vehicles` (
				`id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				`name`       VARCHAR(150)    NOT NULL,
				`type`       VARCHAR(100)    DEFAULT NULL,
				`plate_no`   VARCHAR(20)     NOT NULL,
				`is_active`  TINYINT(1)      NOT NULL DEFAULT 1,
				`created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
				`updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (`id`),
				UNIQUE KEY `uq_vehicles_plate` (`plate_no`)
			) {$charset};"
		);

		foreach ( self::NOTE_COLUMNS as $column => $definition ) {
			$table = $p . 'delivery_notes';
			if ( $this->has_column( $table, $column ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}"
			);
		}
	}

	public function down(): void {
		foreach ( array_reverse( array_keys( self::NOTE_COLUMNS ) ) as $column ) {
			$table = $this->prefix . 'delivery_notes';
			if ( ! $this->has_column( $table, $column ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` DROP COLUMN `{$column}`"
			);
		}
		$this->wpdb->query( "DROP TABLE IF EXISTS `{$this->prefix}vehicles`" );
	}

	private function has_column( string $table, string $column ): bool {
		$has = $this->wpdb->get_var(
			$this->wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column )
		);
		return ! empty( $has );
	}
}
