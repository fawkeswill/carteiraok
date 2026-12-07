<?php
/**
 * carteiraok-db-error — página que o WordPress mostra quando não consegue falar com o banco de dados
 * (no lugar de "Error establishing a database connection"). O plugin Carteiraok copia este arquivo para
 * wp-content/db-error.php; não usa o banco nem funções do WordPress. As manutenções programadas vêm de
 * wp-content/manutencao-hospedagem.json, gravado pelo plugin.
 */
$carteiraok_ate = '';
$carteiraok_arq = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : __DIR__ ) . '/manutencao-hospedagem.json';
if ( is_readable( $carteiraok_arq ) ) {
	$carteiraok_lista = json_decode( (string) file_get_contents( $carteiraok_arq ), true ); // phpcs:ignore
	foreach ( (array) $carteiraok_lista as $carteiraok_m ) {
		// Margem de 30 min antes e 1 h depois: a Hostinger nem sempre respeita o horário à risca.
		if ( isset( $carteiraok_m['inicio'], $carteiraok_m['fim'] ) && time() >= $carteiraok_m['inicio'] - 1800 && time() <= $carteiraok_m['fim'] + 3600 ) {
			$carteiraok_dt = new DateTime( '@' . (int) $carteiraok_m['fim'] );
			$carteiraok_dt->setTimezone( new DateTimeZone( 'America/Bahia' ) );
			$carteiraok_ate = preg_replace( '/h00$/', 'h', $carteiraok_dt->format( 'G\hi' ) );
			break;
		}
	}
}
if ( ! headers_sent() ) {
	header( 'HTTP/1.1 503 Service Unavailable' );
	header( 'Retry-After: 300' );
	header( 'Content-Type: text/html; charset=utf-8' );
	header( 'Cache-Control: no-store' );
}
?><!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta http-equiv="refresh" content="60">
<meta name="robots" content="noindex">
<title>Carteiraok · voltamos em instantes</title>
<style>
	body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f7f8fb; color: #0b1220; }
	main { max-width: 30rem; margin: 1.5rem; padding: 2rem 1.6rem; background: #fff; border-radius: 18px; box-shadow: 0 4px 24px rgba(11, 18, 32, .07); text-align: center; }
	.marca { font-weight: 700; font-size: 1.3rem; color: #0a3cf0; margin: 0 0 1.2rem; }
	h1 { font-size: 1.25rem; margin: 0 0 .7rem; }
	p { line-height: 1.5; color: #475467; margin: .5rem 0; }
	.nota { font-size: .85rem; color: #667085; margin-top: 1.4rem; }
</style>
</head>
<body>
<main>
	<p class="marca">Carteiraok</p>
	<h1>🔧 Voltamos em instantes</h1>
	<?php if ( '' !== $carteiraok_ate ) : ?>
		<p>A nossa hospedagem está fazendo uma <strong>manutenção programada</strong>, prevista até as <strong><?php echo htmlspecialchars( $carteiraok_ate, ENT_QUOTES, 'UTF-8' ); ?></strong> (horário de Brasília).</p>
	<?php else : ?>
		<p>O sistema está passando por uma <strong>instabilidade rápida</strong> na hospedagem.</p>
	<?php endif; ?>
	<p>Seus dados estão guardados com segurança. É só esperar uns minutos: esta página tenta de novo sozinha a cada minuto.</p>
	<p class="nota">Se demorar muito, fale com a gente pelo WhatsApp ou pelo Instagram.</p>
</main>
</body>
</html>
