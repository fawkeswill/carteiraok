<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Logos dos bancos: lista pronta (public/bancos/, ver LEIA.txt), reconhecimento pelo apelido
 * e logo própria enviada pelo cliente (uploads/carteiraok-logos/<carteira>/, 128x128 PNG).
 * Coluna meios.instituicao guarda o banco escolhido ('bradesco', 'outro'...); meios.logo o arquivo próprio.
 */
class Carteiraok_Logos {

	/** Arquivo => nome. A ordem é a da tela. ISPB no LEIA.txt. */
	const BANCOS = array(
		'nubank'      => 'Nubank',
		'itau'        => 'Itaú',
		'bradesco'    => 'Bradesco',
		'bb'          => 'Banco do Brasil',
		'caixa'       => 'Caixa',
		'santander'   => 'Santander',
		'inter'       => 'Inter',
		'c6'          => 'C6 Bank',
		'mercadopago' => 'Mercado Pago',
		'pagbank'     => 'PagBank',
		'picpay'      => 'PicPay',
		'sicoob'      => 'Sicoob',
		'sicredi'     => 'Sicredi',
		'btg'         => 'BTG',
		'xp'          => 'XP',
		'bnb'         => 'Banco do Nordeste',
		'banrisul'    => 'Banrisul',
		'safra'       => 'Safra',
		'original'    => 'Original',
		'neon'        => 'Neon',
	);

	const PASTA = 'carteiraok-logos';

	public static function url_banco( $arq ) {
		return CARTEIRAOK_URL . 'public/bancos/' . $arq . '.png';
	}

	/** Banco do meio: o escolhido na lista; se não escolheu, tenta pelo apelido. Dinheiro e "outro" não têm. */
	public static function banco( $m ) {
		if ( 'dinheiro' === $m->tipo ) {
			return '';
		}
		$i = isset( $m->instituicao ) ? (string) $m->instituicao : '';
		if ( isset( self::BANCOS[ $i ] ) ) {
			return $i;
		}
		if ( 'outro' === $i ) {
			return '';
		}
		return self::pelo_apelido( (string) $m->apelido );
	}

	public static function pelo_apelido( $apelido ) {
		$t = ' ' . preg_replace( '/[^a-z0-9]+/', ' ', strtolower( remove_accents( $apelido ) ) ) . ' ';
		$regras = array(
			'mercadopago' => '/ mercado ?pago | mp /',
			'pagbank'     => '/ pag ?bank | pag ?seguro /',
			'bb'          => '/ banco do brasil | bb | ourocard /',
			'bnb'         => '/ banco do nordeste | bnb | nordeste /',
			'bradesco'    => '/ bradesco | next /',
			'itau'        => '/ itau | iti /',
			'caixa'       => '/ caixa | cef /',
			'inter'       => '/ inter /',
			'nubank'      => '/ nubank | nu /',
			'santander'   => '/ santander /',
			'c6'          => '/ c6 /',
			'sicoob'      => '/ sicoob /',
			'sicredi'     => '/ sicredi /',
			'btg'         => '/ btg /',
			'picpay'      => '/ pic ?pay /',
			'original'    => '/ original /',
			'safra'       => '/ safra /',
			'banrisul'    => '/ banrisul /',
			'neon'        => '/ neon /',
			'xp'          => '/ xp /',
		);
		foreach ( $regras as $arq => $re ) {
			if ( preg_match( $re, $t ) ) {
				return $arq;
			}
		}
		return '';
	}

	/** Endereço da logo do meio (própria primeiro, depois a da lista) ou ''. */
	public static function url( $m ) {
		if ( ! empty( $m->logo ) ) {
			$up = wp_upload_dir();
			return $up['baseurl'] . '/' . self::PASTA . '/' . $m->logo;
		}
		$b = self::banco( $m );
		return $b ? self::url_banco( $b ) : '';
	}

	/**
	 * Recebe a imagem do formulário, confere que é imagem de verdade e grava 128x128 PNG.
	 * Devolve o caminho relativo ("<carteira>/<nome>.png"), '' se não veio arquivo, ou WP_Error.
	 */
	public static function receber( $cid, $campo = 'logo' ) {
		if ( empty( $_FILES[ $campo ] ) || empty( $_FILES[ $campo ]['tmp_name'] ) || UPLOAD_ERR_NO_FILE === (int) $_FILES[ $campo ]['error'] ) { // phpcs:ignore
			return '';
		}
		$f = $_FILES[ $campo ]; // phpcs:ignore
		if ( UPLOAD_ERR_OK !== (int) $f['error'] || ! is_uploaded_file( $f['tmp_name'] ) ) {
			return new WP_Error( 'envio', 'Não deu para receber a imagem. Tente de novo.' );
		}
		if ( (int) $f['size'] > 2 * MB_IN_BYTES ) {
			return new WP_Error( 'grande', 'A imagem da logo pode ter até 2 MB.' );
		}
		$info = @getimagesize( $f['tmp_name'] ); // phpcs:ignore
		if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP ), true ) ) {
			return new WP_Error( 'tipo', 'A logo precisa ser uma imagem PNG, JPG ou WEBP.' );
		}
		$ed = wp_get_image_editor( $f['tmp_name'] );
		if ( is_wp_error( $ed ) ) {
			return new WP_Error( 'editor', 'Não deu para abrir essa imagem. Tente outra (PNG ou JPG).' );
		}
		$ed->resize( 128, 128, true );
		$up  = wp_upload_dir();
		$dir = $up['basedir'] . '/' . self::PASTA . '/' . (int) $cid;
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'pasta', 'Não deu para guardar a imagem agora.' );
		}
		$base = $up['basedir'] . '/' . self::PASTA;
		if ( ! file_exists( $base . '/index.php' ) ) {
			file_put_contents( $base . '/index.php', "<?php // Silêncio.\n" ); // phpcs:ignore
		}
		$nome = wp_generate_password( 16, false ) . '.png';
		$r    = $ed->save( $dir . '/' . $nome, 'image/png' );
		if ( is_wp_error( $r ) ) {
			return new WP_Error( 'salvar', 'Não deu para guardar a imagem agora.' );
		}
		return (int) $cid . '/' . $nome;
	}

	/** Apaga o arquivo de uma logo própria (caminho relativo como gravado em meios.logo). */
	public static function apagar( $rel ) {
		if ( ! $rel || ! preg_match( '#^\d+/[A-Za-z0-9]+\.png$#', $rel ) ) {
			return;
		}
		$up = wp_upload_dir();
		wp_delete_file( $up['basedir'] . '/' . self::PASTA . '/' . $rel );
	}

	/** Apaga todas as logos próprias de uma carteira (exclusão da conta). */
	public static function apagar_da_carteira( $cid ) {
		$up  = wp_upload_dir();
		$dir = $up['basedir'] . '/' . self::PASTA . '/' . (int) $cid;
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '/*.png' ) as $f ) {
			wp_delete_file( $f );
		}
		@rmdir( $dir ); // phpcs:ignore
	}
}
