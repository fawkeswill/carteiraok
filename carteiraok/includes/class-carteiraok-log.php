<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registro simples de eventos (30 dias). Nunca gravar valores de chaves, senhas ou dados de cartão.
 */
class Carteiraok_Log {

	public static function info( $mensagem ) {
		self::gravar( 'info', $mensagem );
	}

	public static function aviso( $mensagem ) {
		self::gravar( 'aviso', $mensagem );
	}

	public static function erro( $mensagem ) {
		self::gravar( 'erro', $mensagem );
	}

	private static function gravar( $nivel, $mensagem ) {
		global $wpdb;
		$tabela = Carteiraok_DB::tabela( 'log' );
		$wpdb->insert( $tabela, array(
			'nivel'     => $nivel,
			'mensagem'  => (string) $mensagem,
			'criado_em' => Carteiraok_Util::agora(),
		) );
		if ( wp_rand( 1, 50 ) === 1 ) {
			$wpdb->query( $wpdb->prepare(
				"DELETE FROM {$tabela} WHERE criado_em < %s", // phpcs:ignore
				gmdate( 'Y-m-d H:i:s', strtotime( Carteiraok_Util::agora() ) - 30 * DAY_IN_SECONDS )
			) );
		}
	}

	public static function recentes( $limite = 100 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'log' ) . ' ORDER BY id DESC LIMIT %d',
			$limite
		) );
	}
}
