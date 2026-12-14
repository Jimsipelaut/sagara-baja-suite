<?php
namespace SagaraBaja\Tests\Core;

require_once __DIR__ . '/../../tests/bootstrap.php';

use SagaraBaja\Core\Database\IdempotencyRegistry;
use SagaraBaja\Core\Plugin;

/**
 * AuditRendahBatchCTest — Batch C kelompok RENDAH audit menyeluruh
 * Naufal (0.17.40): retensi kunci idempotensi. Klaim selesai
 * (result_id > 0) lebih tua dari 90 hari dibersihkan cron harian;
 * klaim belum selesai (NULL/0) dan klaim selesai yang masih muda
 * tidak pernah disentuh. Audit log tidak ikut dibersihkan —
 * retensinya kebijakan Owner (tercatat di PROGRESS).
 */
class AuditRendahBatchCTest {

	public function run(): void {
		$this->test_prune_hanya_klaim_selesai_lama();
		$this->test_hook_cron_terdaftar_di_plugin();
	}

	private function test_prune_hanya_klaim_selesai_lama(): void {
		global $wpdb;
		$wpdb = new \MockWPDB();
		$GLOBALS['wpdb'] = $wpdb;
		$old   = gmdate( 'Y-m-d H:i:s', time() - 100 * 86400 );
		$young = gmdate( 'Y-m-d H:i:s', time() - 10 * 86400 );
		$wpdb->tables['wp_sb_idempotency_keys'] = [
			1 => [ 'id' => 1, 'scope' => 'po', 'idem_key' => 'lama-selesai', 'result_id' => 42, 'created_at' => $old ],
			2 => [ 'id' => 2, 'scope' => 'po', 'idem_key' => 'muda-selesai', 'result_id' => 43, 'created_at' => $young ],
			3 => [ 'id' => 3, 'scope' => 'po', 'idem_key' => 'lama-null', 'result_id' => null, 'created_at' => $old ],
			4 => [ 'id' => 4, 'scope' => 'po', 'idem_key' => 'lama-sentinel', 'result_id' => 0, 'created_at' => $old ],
		];
		$deleted = ( new IdempotencyRegistry( $wpdb ) )->pruneCompletedOlderThan( 90 );
		assert( $deleted === 1, 'Hanya 1 klaim selesai lama yang boleh terhapus.' );
		$keys = array_column( $wpdb->tables['wp_sb_idempotency_keys'], 'idem_key' );
		assert( ! in_array( 'lama-selesai', $keys, true ), 'Klaim selesai lama harus terhapus.' );
		assert( in_array( 'muda-selesai', $keys, true ), 'Klaim selesai muda tidak boleh terhapus.' );
		assert( in_array( 'lama-null', $keys, true ), 'Klaim belum selesai (NULL) tidak boleh terhapus.' );
		assert( in_array( 'lama-sentinel', $keys, true ), 'Klaim sentinel 0 tidak boleh terhapus.' );
		echo "  [PASS] test_prune_hanya_klaim_selesai_lama\n";
	}

	private function test_hook_cron_terdaftar_di_plugin(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/core/Plugin.php' );
		assert( str_contains( $source, "PRUNE_IDEMPOTENCY_HOOK = 'sb_prune_idempotency_keys'" ), 'Hook cron retensi harus terdaftar.' );
		assert( str_contains( $source, 'wp_schedule_event' ), 'Jadwal harian retensi harus dipasang.' );
		assert( str_contains( $source, 'wp_clear_scheduled_hook' ), 'Jadwal retensi harus dibersihkan saat deaktivasi.' );
		assert( Plugin::PRUNE_IDEMPOTENCY_HOOK === 'sb_prune_idempotency_keys', 'Konstanta hook cron salah.' );
		echo "  [PASS] test_hook_cron_terdaftar_di_plugin\n";
	}
}
