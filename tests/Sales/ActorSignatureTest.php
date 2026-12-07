<?php
namespace SagaraBaja\Tests\Sales;

use SagaraBaja\Core\Helpers\ActorName;
use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
use SagaraBaja\Modules\Sales\Services\PdfInvoiceService;
use SagaraBaja\Modules\Sales\Services\ShiftService;

if ( ! defined( 'ABSPATH' ) && ! defined( 'SB_TEST_SUITE' ) ) {
	exit;
}

/**
 * ActorSignatureTest — pengujian resolver nama tanda tangan pelaku
 * transaksi (0.17.8): nama yang tercetak adalah nama pelaku saat
 * transaksi dilakukan (dari shift / cashier_user_id / created_by
 * yang tersimpan di dokumen), bukan siapa yang mencetak.
 *
 * Aturan resolusi: karyawan tertaut ke akun pelaku → nama karyawan;
 * akun belum tertaut → jabatan saja (mis. "Kasir"), bukan
 * display_name WordPress; tanpa pelaku → null (garis kosong).
 */
class ActorSignatureTest {

	public function run(): void {
		global $wpdb;
		$wpdb->reset();
		// Registry user mock bersih seperti FaseBTest: tes lain tidak
		// boleh membocorkan peran/display_name ke tes ini.
		$GLOBALS['_mock_users'] = [];

		$this->test_for_user_id_linked_and_unlinked();
		$this->test_for_user_id_without_wpdb_returns_fallback();
		$this->test_role_label_for_user();
		$this->test_label_for_role();
		$this->test_cashier_name_shift_linked();
		$this->test_cashier_name_shift_unlinked();
		$this->test_cashier_name_fallback_to_sale_cashier();
		$this->test_cashier_name_no_cashier();
		$this->test_issuer_linked();
		$this->test_issuer_unlinked_shows_role_label();
		$this->test_issuer_without_creator_or_role();
		$this->test_two_sales_keep_own_cashier();

		$GLOBALS['_mock_users'] = [];
	}

	private function link_employee( int $user_id, string $name, string $position = 'Kasir' ): void {
		global $wpdb;
		( new EmployeeRepository( $wpdb ) )->create( [
			'name' => $name, 'position' => $position, 'user_id' => $user_id,
		] );
	}

	private function register_user( int $user_id, array $roles, string $display_name = '' ): void {
		$GLOBALS['_mock_users'][ $user_id ] = [
			'display_name' => $display_name !== '' ? $display_name : 'User #' . $user_id,
			'roles'        => $roles,
		];
	}

	// ── ActorName::forUserId ───────────────────────────────────────────────

	private function test_for_user_id_linked_and_unlinked(): void {
		global $wpdb;
		$this->link_employee( 11, 'Putri Novy Yani' );

		$name = ActorName::forUserId( 11, 'Kasir', $wpdb );
		assert( $name === 'Putri Novy Yani', "Akun tertaut harus mengembalikan nama karyawan. Dapat: {$name}." );

		$unlinked = ActorName::forUserId( 12, 'Kasir', $wpdb );
		assert( $unlinked === 'Kasir', "Akun belum tertaut harus mengembalikan label jabatan. Dapat: {$unlinked}." );

		assert( ActorName::forUserId( 0, 'Kasir', $wpdb ) === null, 'user_id 0 harus null.' );
		assert( ActorName::forUserId( -3, 'Kasir', $wpdb ) === null, 'user_id negatif harus null.' );
		echo "  [PASS] test_for_user_id_linked_and_unlinked\n";
	}

	private function test_for_user_id_without_wpdb_returns_fallback(): void {
		$saved = $GLOBALS['wpdb'] ?? null;
		try {
			unset( $GLOBALS['wpdb'] );
			$name = ActorName::forUserId( 11, 'Kasir', null );
			assert( $name === 'Kasir', "Tanpa wpdb, lookup dilewati dan label dikembalikan. Dapat: {$name}." );
			assert( ActorName::forUserId( 0, 'Kasir', null ) === null, 'user_id 0 tetap null walau tanpa wpdb.' );
		} finally {
			if ( $saved !== null ) {
				$GLOBALS['wpdb'] = $saved;
			}
		}
		echo "  [PASS] test_for_user_id_without_wpdb_returns_fallback\n";
	}

	// ── ActorName::roleLabelForUser / labelForRole ─────────────────────────

	private function test_role_label_for_user(): void {
		$this->register_user( 12, [ 'sb_cashier' ] );
		$this->register_user( 13, [ 'sb_cashier', 'sb_admin' ] );
		$this->register_user( 14, [ 'sb_marketing' ] );

		assert( ActorName::roleLabelForUser( 12 ) === 'Kasir', 'Pemegang sb_cashier harus berlabel Kasir.' );
		// Multi-peran: urutan definisi Roles yang menang (Admin di
		// atas Kasir), bukan urutan peran di akun.
		assert( ActorName::roleLabelForUser( 13 ) === 'Admin', 'Pemegang Admin+Kasir harus berlabel Admin.' );
		assert( ActorName::roleLabelForUser( 14 ) === 'Marketing', 'Pemegang sb_marketing harus berlabel Marketing.' );
		// Akun tanpa peran (tidak terdaftar di registry mock) → null.
		assert( ActorName::roleLabelForUser( 99 ) === null, 'Akun tanpa peran harus null.' );
		assert( ActorName::roleLabelForUser( 0 ) === null, 'user_id 0 harus null.' );
		echo "  [PASS] test_role_label_for_user\n";
	}

	private function test_label_for_role(): void {
		assert( ActorName::labelForRole( 'sb_cashier', 'Kasir' ) === 'Kasir', 'Label Kasir harus dari definisi Roles.' );
		assert( ActorName::labelForRole( 'sb_owner', 'Owner' ) === 'Owner', 'Label Owner harus dari definisi Roles.' );
		assert( ActorName::labelForRole( 'sb_tidak_ada', 'Jabatan' ) === 'Jabatan', 'Peran tak dikenal harus memakai string harfiah.' );
		echo "  [PASS] test_label_for_role\n";
	}

	// ── PdfInvoiceService::cashierNameForSale ──────────────────────────────

	private function test_cashier_name_shift_linked(): void {
		global $wpdb;
		$this->link_employee( 21, 'Atep Ramdan Fauzi', 'Kenek' );
		$shift_id = ( new ShiftService( $wpdb ) )->open( 21, 1, 0, 'Shift uji tanda tangan' );

		$name = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_id, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name === 'Atep Ramdan Fauzi', "Kasir shift tertaut harus tampil nama karyawan. Dapat: {$name}." );
		echo "  [PASS] test_cashier_name_shift_linked\n";
	}

	private function test_cashier_name_shift_unlinked(): void {
		global $wpdb;
		$shift_id = ( new ShiftService( $wpdb ) )->open( 22, 1, 0, 'Shift uji tanda tangan' );

		$name = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_id, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name === 'Kasir', "Kasir shift belum tertaut harus tampil 'Kasir', bukan display_name. Dapat: {$name}." );
		echo "  [PASS] test_cashier_name_shift_unlinked\n";
	}

	private function test_cashier_name_fallback_to_sale_cashier(): void {
		global $wpdb;
		$this->link_employee( 23, 'Lutvan Maulidan', 'Kenek' );

		$linked = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => 0, 'cashier_user_id' => 23 ],
			$wpdb
		);
		assert( $linked === 'Lutvan Maulidan', "Tanpa shift, kasir dokumen tertaut harus tampil nama karyawan. Dapat: {$linked}." );

		$unlinked = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => 0, 'cashier_user_id' => 24 ],
			$wpdb
		);
		assert( $unlinked === 'Kasir', "Tanpa shift, kasir dokumen belum tertaut harus tampil 'Kasir'. Dapat: {$unlinked}." );
		echo "  [PASS] test_cashier_name_fallback_to_sale_cashier\n";
	}

	private function test_cashier_name_no_cashier(): void {
		global $wpdb;
		$name = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => 0, 'cashier_user_id' => 0 ],
			$wpdb
		);
		assert( $name === null, 'Tanpa shift & kasir, nama harus null.' );
		echo "  [PASS] test_cashier_name_no_cashier\n";
	}

	// ── ActorName::issuerNameForDeliveryNote ───────────────────────────────

	private function test_issuer_linked(): void {
		global $wpdb;
		$this->register_user( 31, [ 'sb_cashier' ] );
		$this->link_employee( 31, 'Didan Sulamarela', 'Driver' );

		$name = ActorName::issuerNameForDeliveryNote( [ 'created_by' => 31 ], $wpdb );
		assert( $name === 'Didan Sulamarela', "Penerbit tertaut harus tampil nama karyawan. Dapat: {$name}." );
		echo "  [PASS] test_issuer_linked\n";
	}

	private function test_issuer_unlinked_shows_role_label(): void {
		global $wpdb;
		$this->register_user( 32, [ 'sb_admin' ] );
		$this->register_user( 33, [ 'sb_cashier' ] );

		$admin = ActorName::issuerNameForDeliveryNote( [ 'created_by' => 32 ], $wpdb );
		assert( $admin === 'Admin', "Penerbit Admin belum tertaut harus tampil 'Admin'. Dapat: {$admin}." );

		$kasir = ActorName::issuerNameForDeliveryNote( [ 'created_by' => 33 ], $wpdb );
		assert( $kasir === 'Kasir', "Penerbit Kasir belum tertaut harus tampil 'Kasir'. Dapat: {$kasir}." );
		echo "  [PASS] test_issuer_unlinked_shows_role_label\n";
	}

	private function test_issuer_without_creator_or_role(): void {
		global $wpdb;
		assert( ActorName::issuerNameForDeliveryNote( [ 'created_by' => 0 ], $wpdb ) === null, 'created_by 0 harus null.' );
		assert( ActorName::issuerNameForDeliveryNote( [], $wpdb ) === null, 'Tanpa created_by harus null.' );
		// Akun ada di get_userdata mock tapi tanpa peran → null.
		assert( ActorName::issuerNameForDeliveryNote( [ 'created_by' => 99 ], $wpdb ) === null, 'Penerbit tanpa peran harus null.' );
		echo "  [PASS] test_issuer_without_creator_or_role\n";
	}

	// ── Anti-tabrakan: nama tersimpan per dokumen ──────────────────────────

	private function test_two_sales_keep_own_cashier(): void {
		global $wpdb;
		$this->link_employee( 41, 'Fahad Fadilah', 'Driver' );
		$this->link_employee( 42, 'Zainul Muttaqin', 'Karyawan' );
		$shifts = new ShiftService( $wpdb );
		$shift_a = $shifts->open( 41, 1, 0, 'Shift A' );
		$shift_b = $shifts->open( 42, 1, 0, 'Shift B' );

		$name_a = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_a, 'cashier_user_id' => 1 ],
			$wpdb
		);
		$name_b = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_b, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name_a === 'Fahad Fadilah', "Penjualan A harus memakai kasir shift A. Dapat: {$name_a}." );
		assert( $name_b === 'Zainul Muttaqin', "Penjualan B harus memakai kasir shift B. Dapat: {$name_b}." );

		// Resolver tidak membaca sesi pengguna saat ini (mock: current
		// user selalu ID 1 / Owner Sagara) — memanggil ulang untuk
		// penjualan A setelah menyelesaikan B tetap mengembalikan
		// nama kasir A, bukan nama pengguna yang sedang login.
		$name_a_again = PdfInvoiceService::cashierNameForSale(
			[ 'shift_id' => $shift_a, 'cashier_user_id' => 1 ],
			$wpdb
		);
		assert( $name_a_again === 'Fahad Fadilah', "Panggilan ulang untuk penjualan A harus tetap nama kasir A. Dapat: {$name_a_again}." );
		assert( $name_a_again !== 'Owner Sagara', 'Nama cetakan bukan nama pengguna yang sedang login.' );
		echo "  [PASS] test_two_sales_keep_own_cashier\n";
	}
}
