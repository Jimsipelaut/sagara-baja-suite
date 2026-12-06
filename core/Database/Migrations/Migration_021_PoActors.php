<?php
namespace SagaraBaja\Core\Database\Migrations;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * Migration_021_PoActors
 *
 * Pelaku Purchase Order (0.17.3, peran Marketing):
 *   sb_purchase_orders.created_by   — ID user WP pembuat draft PO
 *   sb_purchase_orders.approved_by  — ID user WP penyetuju PO (0 = belum disetujui)
 *
 * Sebelum migrasi ini PO tidak menyimpan siapa pun: `created_by` yang
 * dikirim form tidak pernah tersimpan (createDraft mengabaikannya) dan
 * persetujuan hanya tercatat di audit log tanpa kolom di baris PO.
 * Kedua kolom ini yang memungkinkan cetakan PO mengisi blok tanda
 * tangan Marketing dari data — lihat PoPrintService::marketingNameForPo().
 * PO lama (sebelum 0.17.3) mendapat 0 di kedua kolom: cetakan jatuh ke
 * aturan "user Marketing yang ditunjuk", lalu ke garis kosong bila
 * belum ada user Marketing sama sekali.
 *
 * Idempoten (pola Migration_019/020): setiap kolom hanya ditambah bila
 * belum ada; down() hanya melepas kolom yang ada.
 */
class Migration_021_PoActors {
	private \wpdb $wpdb;
	private string $prefix;

	/** @var array<string,array{table:string,definition:string}> Kolom => tabel + definisi SQL. */
	private const COLUMNS = [
		'created_by' => [
			'table'      => 'purchase_orders',
			'definition' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `notes`',
		],
		'approved_by' => [
			'table'      => 'purchase_orders',
			'definition' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER `created_by`',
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
