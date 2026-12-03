<?php
/**
 * Template Kanvas Aplikasi Sagara Baja (0.15.1).
 *
 * Halaman-halaman front-end plugin adalah APLIKASI, bukan halaman blog:
 * template ini sengaja TIDAK memakai header, sidebar, maupun footer
 * tema, tidak menampilkan judul halaman tema, dan tidak menampilkan
 * menu daftar halaman bawaan WordPress. Yang dirender hanya:
 *
 *   - wp_head()   — agar stylesheet/skrip ter-enqueue (sb-frontend.css,
 *                   sb-sync.js) tetap termuat,
 *   - the_content() di dalam loop — shortcode plugin (AppShell + modul)
 *                   merender seluruh tampilan aplikasinya sendiri,
 *   - wp_footer() — skrip footer + hook penutup standar.
 *
 * Template dipilih otomatis oleh SagaraBaja\Core\Frontend\AppCanvas
 * (filter template_include) untuk semua halaman yang dikelola plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class( 'sb-app-page' ); ?>>
<?php
if ( function_exists( 'wp_body_open' ) ) {
	wp_body_open();
}
?>
<main class="sb-canvas">
<?php
while ( have_posts() ) :
	the_post();
	the_content();
endwhile;
?>
</main>
<?php wp_footer(); ?>
</body>
</html>
