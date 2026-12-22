<?php
/**
 * Templat cadangan Sagara Baja Compro v2.
 * Halaman depan memakai front-page.php; halaman aplikasi memakai
 * kanvas plugin. Ini hanya untuk halaman publik biasa.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<main class="plain">
<?php
if ( have_posts() ) {
	while ( have_posts() ) {
		the_post();
		?>
		<article>
			<h1><?php the_title(); ?></h1>
			<div><?php the_content(); ?></div>
		</article>
		<?php
	}
}
?>
</main>
<?php wp_footer(); ?>
</body>
</html>
