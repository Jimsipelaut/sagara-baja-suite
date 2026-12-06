<?php
namespace {
	// Stub get_users() untuk OrgChart::load() — di luar WP, kembalikan
	// pemilik palsu dari $GLOBALS['_mock_owner_users'] hanya bila
	// perannya sb_owner. Didefinisikan di namespace global karena
	// OrgChart memanggilnya tanpa qualifier (fallback namespace).
	if ( ! function_exists( 'get_users' ) ) {
		function get_users( $args = [] ) {
			if ( ( $args['role'] ?? '' ) === 'sb_owner' ) {
				return $GLOBALS['_mock_owner_users'] ?? [];
			}
			return [];
		}
	}
}

namespace SagaraBaja\Tests\Hr {

	use SagaraBaja\Modules\Hr\Frontend\HrFrontend;
	use SagaraBaja\Modules\Hr\Repositories\EmployeeRepository;
	use SagaraBaja\Modules\Hr\Services\OrgChart;

	/**
	 * OrgChartTest — bagan struktur organisasi (0.17.4, Fase D).
	 *
	 * Yang diuji: build() mengelompokkan per jabatan (jabatan kosong →
	 * "Tanpa Jabatan", nama kosong dilewati, pemilik dirapikan/unikan/
	 * diurutkan, anggota diurutkan); load() membaca pemilik sb_owner lewat
	 * get_users + hanya karyawan AKTIF dari master; render() menampilkan
	 * kartu Owner & Admin di puncak + kelompok jabatan, tanpa foto, dengan
	 * catatan batas (belum ada data atasan); tab "Struktur Organisasi" di
	 * /karyawan/ hanya untuk pemegang sb_view_employees dan menampilkan
	 * bagan, tanpa cap itu bagan tidak tampil.
	 */
	class OrgChartTest {

		public function run(): void {
			$this->test_build_groups_by_position();
			$this->test_build_empty();
			$this->test_load_from_wp();
			$this->test_render_owner_and_groups();
			$this->test_render_empty();
			$this->test_frontend_tab();
		}

		private function resetState(): void {
			global $wpdb;
			$wpdb->reset();
			$GLOBALS['_mock_caps']        = [];
			$GLOBALS['_mock_logged_in']   = false;
			$GLOBALS['_mock_owner_users'] = [];
			$GLOBALS['_mock_posts']       = [];
			$GLOBALS['_mock_post_seq']    = 100;
			$GLOBALS['_mock_options']     = [];
			$GLOBALS['_mock_filters']     = [];
			unset( $_GET['month'], $_GET['s'] );
		}

		public function test_build_groups_by_position(): void {
			$chart = OrgChart::build(
				[
					[ 'name' => 'Budi Santoso', 'position' => 'Kasir' ],
					[ 'name' => 'Sari Wulandari', 'position' => 'Petugas Gudang' ],
					[ 'name' => 'Andi Wijaya', 'position' => 'Kasir' ],
					[ 'name' => 'Tono', 'position' => '' ],
					[ 'name' => '  ', 'position' => 'Kasir' ],
				],
				[ 'Ramdan', '  ', 'Ramdan' ]
			);

			assert( $chart['owner'] === [ 'Ramdan' ], 'Pemilik harus dirapikan + unik: hanya Ramdan.' );
			$positions = array_column( $chart['groups'], 'position' );
			assert( $positions === [ 'Kasir', 'Petugas Gudang', 'Tanpa Jabatan' ], 'Kelompok harus per jabatan, terurut abjad, jabatan kosong jadi Tanpa Jabatan.' );
			assert( $chart['groups'][0]['members'] === [ 'Andi Wijaya', 'Budi Santoso' ], 'Anggota Kasir harus terurut nama.' );
			assert( $chart['groups'][2]['members'] === [ 'Tono' ], 'Tono tanpa jabatan harus masuk Tanpa Jabatan; nama kosong dilewati.' );
			echo "  [PASS] test_build_groups_by_position\n";
		}

		public function test_build_empty(): void {
			$chart = OrgChart::build( [], [] );
			assert( $chart['owner'] === [] && $chart['groups'] === [], 'Tanpa data, bagan harus kosong.' );
			echo "  [PASS] test_build_empty\n";
		}

		public function test_load_from_wp(): void {
			$this->resetState();
			$GLOBALS['_mock_owner_users'] = [ (object) [ 'display_name' => 'Ramdan' ] ];

			$repo = new EmployeeRepository();
			$repo->create( [ 'name' => 'Budi Santoso', 'position' => 'Kasir', 'base_salary' => 3000000 ] );
			$repo->create( [ 'name' => 'Dedi Driver', 'position' => 'Driver', 'base_salary' => 3000000 ] );
			$gone = $repo->create( [ 'name' => 'Siti Keluar', 'position' => 'Kasir', 'base_salary' => 3000000 ] );
			$repo->deactivate( $gone );

			$chart = OrgChart::load();
			assert( $chart['owner'] === [ 'Ramdan' ], 'load() harus membaca pemilik sb_owner dari get_users.' );
			$names = [];
			foreach ( $chart['groups'] as $group ) {
				$names = array_merge( $names, $group['members'] );
			}
			assert( in_array( 'Budi Santoso', $names, true ) && in_array( 'Dedi Driver', $names, true ), 'load() harus memuat karyawan aktif.' );
			assert( ! in_array( 'Siti Keluar', $names, true ), 'Karyawan nonaktif TIDAK boleh masuk bagan.' );
			echo "  [PASS] test_load_from_wp\n";
		}

		public function test_render_owner_and_groups(): void {
			$html = OrgChart::render( OrgChart::build(
				[
					[ 'name' => 'Budi Santoso', 'position' => 'Kasir' ],
					[ 'name' => 'Dedi Driver', 'position' => 'Driver' ],
				],
				[ 'Ramdan' ]
			) );

			assert( str_contains( $html, 'Ramdan' ), 'Render harus menampilkan nama pemilik.' );
			assert( str_contains( $html, 'Owner &amp; Admin' ), 'Kartu puncak harus berlabel Owner & Admin.' );
			assert( str_contains( $html, 'Kasir' ) && str_contains( $html, 'Driver' ), 'Render harus menampilkan kelompok jabatan.' );
			assert( str_contains( $html, 'Budi Santoso' ) && str_contains( $html, 'Dedi Driver' ), 'Render harus menampilkan nama karyawan.' );
			assert( ! str_contains( $html, '<img' ), 'Bagan TIDAK boleh memakai foto (data foto tidak konsisten).' );
			assert( str_contains( $html, 'atasan' ), 'Render harus jujur mencatat batas: belum ada data atasan.' );
			// Pola bagan HR Employees: jabatan di atas, nama di bawah.
			$role_pos = strpos( $html, 'Owner &amp; Admin' );
			$name_pos = strpos( $html, 'Ramdan' );
			assert( $role_pos !== false && $name_pos !== false && $role_pos < $name_pos, 'Label jabatan harus di atas nama pemilik.' );
			echo "  [PASS] test_render_owner_and_groups\n";
		}

		public function test_render_empty(): void {
			$html = OrgChart::render( OrgChart::build( [], [] ) );
			assert( str_contains( $html, 'Belum diatur' ), 'Tanpa pemilik, kartu puncak harus bertuliskan Belum diatur.' );
			assert( str_contains( $html, 'Belum ada karyawan aktif' ), 'Tanpa karyawan, harus ada pesan kosong.' );
			echo "  [PASS] test_render_empty\n";
		}

		public function test_frontend_tab(): void {
			$this->resetState();
			$GLOBALS['_mock_logged_in']   = true;
			$GLOBALS['_mock_caps']        = array_fill_keys( [ 'sb_view_employees' ], true );
			$GLOBALS['_mock_owner_users'] = [ (object) [ 'display_name' => 'Ramdan' ] ];

			$repo = new EmployeeRepository();
			$repo->create( [ 'name' => 'Budi Santoso', 'position' => 'Kasir', 'base_salary' => 3000000 ] );

			$params = [ 'view' => '', 'employee_id' => 0, 'tab' => 'data', 'section' => 'struktur', 'month' => '', 's' => '' ];
			$html   = HrFrontend::render_fragment( $params );
			assert( str_contains( $html, 'Struktur Organisasi' ), 'Tab Struktur Organisasi harus tampil untuk pemegang sb_view_employees.' );
			assert( str_contains( $html, 'sb-orgchart' ), 'Seksi struktur harus merender bagan.' );
			assert( str_contains( $html, 'Ramdan' ) && str_contains( $html, 'Budi Santoso' ), 'Bagan harus menampilkan Ramdan di puncak + karyawan di bawahnya.' );

			// Tanpa cap lihat karyawan, tab + bagan tidak tampil.
			$GLOBALS['_mock_caps'] = array_fill_keys( [ 'sb_record_attendance' ], true );
			$html                  = HrFrontend::render_fragment( $params );
			assert( ! str_contains( $html, 'sb-orgchart' ), 'Tanpa sb_view_employees bagan TIDAK boleh tampil.' );
			assert( ! str_contains( $html, 'Struktur Organisasi' ), 'Tanpa sb_view_employees tab struktur TIDAK boleh tampil.' );
			echo "  [PASS] test_frontend_tab\n";
		}
	}
}
