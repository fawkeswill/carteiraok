<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Quanto o robô do WhatsApp pergunta (0.54.0). Cada pessoa escolhe em Minha conta › Avisos:
 *  - tudo (padrão): pergunta o grupo quando o lançamento fica "sem grupo", confirma data estranha e pede explicação
 *    quando não entende a mensagem;
 *  - essencial: só confirma data estranha e pede explicação quando não entende;
 *  - nada: não pergunta nada além do que falta para gravar (o valor, por exemplo).
 * Aprender com o que a pessoa corrige ou explica de livre vontade vale em qualquer nível.
 */
class Carteiraok_Robo {

	const META = 'carteiraok_robo_perguntas';

	const NIVEIS = array(
		'tudo'      => 'Pergunta o que não souber (recomendado no começo)',
		'essencial' => 'Só o essencial: data esquisita e mensagem que não entendi',
		'nada'      => 'Não pergunta nada extra (eu corrijo no painel)',
	);

	/** Que perguntas cada nível faz. */
	const QUAIS = array(
		'tudo'      => array( 'grupo', 'data', 'duvida' ),
		'essencial' => array( 'data', 'duvida' ),
		'nada'      => array(),
	);

	public static function nivel( $uid ) {
		$n = (string) get_user_meta( (int) $uid, self::META, true );
		return isset( self::NIVEIS[ $n ] ) ? $n : 'tudo';
	}

	public static function definir( $uid, $nivel ) {
		update_user_meta( (int) $uid, self::META, isset( self::NIVEIS[ $nivel ] ) ? $nivel : 'tudo' );
	}

	/** O robô pode fazer esta pergunta (grupo | data | duvida) para esta pessoa? */
	public static function pergunta_ok( $uid, $tipo ) {
		return in_array( $tipo, self::QUAIS[ self::nivel( $uid ) ], true );
	}
}
