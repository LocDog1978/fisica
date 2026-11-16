<?php
/**
 * Student notice board.
 *
 * @package HelloElementor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function fisica_is_avisos_page() {
	return is_singular( 'page' ) && has_shortcode(
		(string) get_post_field( 'post_content', get_queried_object_id() ),
		'fisica_avisos'
	);
}

function fisica_enqueue_avisos_assets() {
	if ( ! fisica_is_avisos_page() ) {
		return;
	}

	$directory = get_stylesheet_directory();
	$uri       = get_stylesheet_directory_uri();
	wp_enqueue_style(
		'fisica-avisos',
		$uri . '/assets/css/fisica-avisos.css',
		[ 'fisica-custom-theme' ],
		filemtime( $directory . '/assets/css/fisica-avisos.css' )
	);
}
add_action( 'wp_enqueue_scripts', 'fisica_enqueue_avisos_assets', 30 );

function shortcode_fisica_avisos() {
	$notices = [
		[
			'title'      => 'Disciplinas de graduação de código CAP',
			'image_path' => '/wp-content/uploads/2026/11/anexo_aviso_disciplinas_cap.jpg',
			'width'      => 1242,
			'height'     => 1755,
		],
	];

	ob_start();
	?>
	<section class="fisica-detail-page fisica-avisos" data-fisica-avisos aria-labelledby="fisica-avisos-title">
		<div class="fisica-detail-page__hero">
			<div class="fisica-detail-page__hero-card">
				<span class="fisica-detail-page__eyebrow">Área do Aluno</span>
				<h1 class="fisica-detail-page__title" id="fisica-avisos-title">Avisos</h1>
			</div>
		</div>
		<div class="fisica-detail-page__wrap fisica-avisos__list">
			<?php foreach ( $notices as $index => $notice ) : ?>
				<?php
				$notice_id = 'fisica-aviso-' . ( $index + 1 );
				$image_url = fisica_site_url( $notice['image_path'] );
				?>
				<article class="fisica-detail-page__panel fisica-avisos-card" aria-labelledby="<?php echo esc_attr( $notice_id ); ?>-title">
					<div class="fisica-avisos-card__header">
						<h2 id="<?php echo esc_attr( $notice_id ); ?>-title"><?php echo esc_html( $notice['title'] ); ?></h2>
					</div>
					<figure class="fisica-avisos-card__document">
						<div class="fisica-avisos-card__image-link">
							<img src="<?php echo esc_url( $image_url ); ?>" width="<?php echo (int) $notice['width']; ?>" height="<?php echo (int) $notice['height']; ?>" alt="<?php echo esc_attr( $notice['title'] ); ?>" decoding="async">
						</div>
					</figure>
				</article>
			<?php endforeach; ?>
		</div>
	</section>
	<?php
	return (string) ob_get_clean();
}
add_shortcode( 'fisica_avisos', 'shortcode_fisica_avisos' );

function fisica_hide_avisos_default_title( $show_title ) {
	return ! is_admin() && fisica_is_avisos_page() ? false : $show_title;
}
add_filter( 'hello_elementor_page_title', 'fisica_hide_avisos_default_title', 20 );
