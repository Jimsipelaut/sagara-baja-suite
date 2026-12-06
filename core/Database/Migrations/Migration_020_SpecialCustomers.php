<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_020_SpecialCustomers
 *
 * Pelanggan khusus berdiskon (0.17.2, Fase B):
 *   sb_customers.is_special            — 1 = pelanggan khusus, 0 = biasa
 *   sb_customers.discount_pct          — persentase diskon otomatis pelanggan
 *                                         khusus (0–100, boleh desimal);
 *                                         pelanggan biasa selalu 0
 *   sb_sales.special_discount_amount   — komponen diskon pelanggan khusus
 *                                         yang diterapkan pada penjualan
 *                                         (bagian dari discount_amount)
 *
 * Diskon khusus diterapkan otomatis oleh SaleService::createDraft di atas
 * diskon kasir; clamp C-14 tetap berlaku (total tidak pernah negatif).
 * Pelanggan baru dari daftar cepat POS selalu biasa (is_special = 0).
 *
 * Idempoten (pola Migration_019): setiap kolom hanya ditambah bila
 * belum ada; down() hanya melepas kolom yang ada.
 */
class Migration_020_SpecialCustomers {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<string,array{table:string,definition:string}> Kolom => tabel + definisi SQL. */
	private const COLUMNS = [
		'is_special' => [
			'table'      => 'customers',
			'definition' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_active`",
		],
		'discount_pct' => [
			'table'      => 'customers',
			'definition' => "DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER `is_special`",
		],
		'special_discount_amount' => [
			'table'      => 'sales',
			'definition' => "BIGINT NOT NULL DEFAULT 0 AFTER `discount_amount`",
		],
	];

	public function __construct( \wpdb $wpdb, string $prefix ) {
		$this->wpdb   = $wpdb;
		$this->prefix = $prefix;
	}

	public function up(): void {
		foreach ( self::COLUMNS as $column => $spec ) {
			$table = $this->prefix . $spec['table'];
			if ( $this->has_column( $table, $column ) ) {
				continue;
			}
			$this->wpdb->query(
				"ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$spec['definition']}"
			);
		}
	}

	public function down(): void {
		foreach ( array_reverse( array_keys( self::COLUMNS ) ) as $column ) {
			$table = $this->prefix . self::COLUMNS[ $column ]['table'];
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
