<?php get_header(); ?>

<div id="wrapper" class="wrapper">
	<main id="main" tabindex="-1">
		<?php
		if ( file_exists( get_template_directory() . '/templates/single/' . get_post_type() . '/index.php' ) ) {
			get_template_part( 'templates/single/' . get_post_type() . '/index' );
		} else {
			while ( have_posts() ) :
				the_post();
				the_content();
			endwhile;
		}
		?>
	</main>
</div>

<?php
get_footer();
