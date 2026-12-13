<?php
/**
 * Modelo das telas do app (Painel, Entrar, capa): página limpa, sem o tema.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<?php wp_head(); ?>
</head>
<body <?php body_class( 'cok-corpo' ); ?>>
<?php wp_body_open(); ?>
<div class="cok-abertura" aria-hidden="true"><img src="<?php echo esc_url( Carteiraok_Tela::marca( 'icone-192.png' ) ); ?>" width="96" height="96" alt=""><span>CarteiraOK</span></div>
<main class="cok-casca">
<?php
while ( have_posts() ) {
	the_post();
	the_content();
}
?>
</main>
<?php wp_footer(); ?>
</body>
</html>
