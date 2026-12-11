<?php
/**
 * Template Name: Artacast & Auth Shell
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$slug = isset( $GLOBALS['aq_artacast_view'] ) ? (string) $GLOBALS['aq_artacast_view'] : 'artacast';
?><!doctype html>
<html lang="en" class="dark">
<head>
  <meta charset="<?php bloginfo( 'charset' ); ?>">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?php echo esc_html( get_the_title() . ' — ArtaQuest' ); ?></title>
  <?php wp_head(); ?>
</head>
<body class="aq-body" data-aq-view="<?php echo esc_attr( $slug ); ?>">
  <header class="aq-topbar" role="banner">
    <div class="aq-topbar-inner">
      <a class="aq-logo" href="<?php echo esc_url( home_url( '/artacast/' ) ); ?>" aria-label="ArtaQuest Home">
        <span class="aq-purple-dot" aria-hidden="true"></span>
        <span class="aq-logo-text">ARTAQUEST</span>
      </a>
      <div id="aq-header-auth" class="aq-header-auth"></div>
    </div>
  </header>

  <main id="aq-main" class="aq-main" tabindex="-1"></main>

  <?php wp_footer(); ?>
</body>
</html>

