<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Transferência entre contas da própria pessoa (Itaú → Nubank, conta → dinheiro).
 * Fica fora de `lancamentos` de propósito, como o pagamento de fatura: nunca entra em entrou/saiu/sobrou
 * nem na Visão do ano; só tira o valor do saldo de uma conta e põe no da outra (Carteira::saldo_meio).
 *
 * Contas de donos diferentes (a conta da Fawkes → a conta do Roni) NÃO são transferência: para a pessoa
 * é retirada/pró-labore (entrada) e para a empresa é saída. Nesse caso transferir() recusa e explica.
 */
class Carteiraok_Transferencias {

	private static function t() {
		return Carteiraok_DB::tabela( 'transferencias' );
	}

	private static function meio( $carteira_id, $id ) {
		global $wpdb;
		$id = Carteiraok_Carteira::da_carteira( 'meios', $id, $carteira_id );
		return $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE id = %d', $id ) ) : null;
	}

	/** Nome do dono da conta (titular), ou '' se a conta não diz de quem é. */
	private static function dono( $carteira_id, $meio ) {
		if ( ! $meio || ! $meio->titular_id ) {
			return '';
		}
		foreach ( Carteiraok_Carteira::titulares( $carteira_id ) as $t ) {
			if ( (int) $t->id === (int) $meio->titular_id ) {
				return (string) $t->nome;
			}
		}
		return '';
	}

	/**
	 * Registra a transferência. $valor = centavos (int) ou texto ("1.500,00").
	 * @return int|WP_Error id, ou erro com mensagem para mostrar à pessoa (código 'donos' quando são de donos diferentes).
	 */
	public static function transferir( $carteira_id, $de_id, $para_id, $valor, $data, $user_id = 0, $origem = 'manual', $descricao = '' ) {
		global $wpdb;
		$de   = self::meio( $carteira_id, $de_id );
		$para = self::meio( $carteira_id, $para_id );
		if ( ! $de || ! $para ) {
			return new WP_Error( 'conta', 'Escolha a conta de onde sai e a conta para onde vai.' );
		}
		if ( (int) $de->id === (int) $para->id ) {
			return new WP_Error( 'conta', 'A conta de origem e a de destino são a mesma.' );
		}
		if ( 'cartao' === $de->tipo || 'cartao' === $para->tipo ) {
			return new WP_Error( 'conta', 'Cartão de crédito não entra em transferência. Para pagar a fatura, use "Paguei" na aba Cartões.' );
		}
		$c = is_int( $valor ) ? abs( $valor ) : abs( Carteiraok_Util::para_centavos( $valor ) );
		if ( $c <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor.' );
		}
		$d1 = self::dono( $carteira_id, $de );
		$d2 = self::dono( $carteira_id, $para );
		if ( '' !== $d1 && '' !== $d2 && (int) $de->titular_id !== (int) $para->titular_id ) {
			return new WP_Error( 'donos', 'O ' . $de->apelido . ' é de ' . $d1 . ' e o ' . $para->apelido . ' é de ' . $d2 . '. Dinheiro que muda de dono não é transferência: '
				. 'para ' . $d2 . ' é uma entrada (retirada, pró-labore ou reembolso) e para ' . $d1 . ' é uma saída. Lance como entrada no ' . $para->apelido . ' para ' . $d2 . ' e como saída no ' . $de->apelido . ' para ' . $d1 . '.' );
		}
		$dt   = DateTime::createFromFormat( '!Y-m-d', (string) $data );
		$data = $dt && $dt->format( 'Y-m-d' ) === $data ? $data : Carteiraok_Util::agora( 'Y-m-d' );
		$wpdb->insert( self::t(), array(
			'carteira_id'    => (int) $carteira_id,
			'de_id'          => (int) $de->id,
			'para_id'        => (int) $para->id,
			'data'           => $data,
			'valor_centavos' => $c,
			'descricao'      => mb_substr( sanitize_text_field( (string) $descricao ), 0, 120 ),
			'origem'         => in_array( $origem, array( 'manual', 'whatsapp', 'extrato' ), true ) ? $origem : 'manual',
			'lancado_por'    => $user_id ? (int) $user_id : null,
			'criado_em'      => Carteiraok_Util::agora(),
		) );
		return (int) $wpdb->insert_id;
	}

	/**
	 * A mesma transferência já está registrada? (o extrato do Itaú e o do Nubank trazem as duas pontas)
	 * Mesmo par de contas, mesmo valor, data até 3 dias de diferença.
	 */
	public static function ja_existe( $carteira_id, $de_id, $para_id, $valor_centavos, $data ) {
		global $wpdb;
		$ts = strtotime( (string) $data );
		if ( ! $ts ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . self::t() . ' WHERE carteira_id = %d AND de_id = %d AND para_id = %d AND valor_centavos = %d AND data BETWEEN %s AND %s LIMIT 1',
			$carteira_id,
			$de_id,
			$para_id,
			abs( (int) $valor_centavos ),
			gmdate( 'Y-m-d', $ts - 3 * DAY_IN_SECONDS ),
			gmdate( 'Y-m-d', $ts + 3 * DAY_IN_SECONDS )
		) );
	}

	public static function apagar( $carteira_id, $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::t(), array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
	}

	/** Transferências de um mês, com os apelidos das contas. */
	public static function do_mes( $carteira_id, $mes ) {
		global $wpdb;
		$m = Carteiraok_DB::tabela( 'meios' );
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT t.*, a.apelido AS de_nome, b.apelido AS para_nome FROM ' . self::t() . " t
			 LEFT JOIN {$m} a ON a.id = t.de_id LEFT JOIN {$m} b ON b.id = t.para_id
			 WHERE t.carteira_id = %d AND t.data BETWEEN %s AND %s ORDER BY t.data DESC, t.id DESC",
			$carteira_id,
			$mes,
			gmdate( 'Y-m-t', strtotime( $mes ) )
		) );
	}

	/** Quanto entrou (+) e saiu (−) da conta por transferências, depois de $desde e até $ate. */
	public static function efeito_no_saldo( $carteira_id, $meio_id, $desde, $ate ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COALESCE(SUM(CASE WHEN para_id = %d THEN valor_centavos ELSE -valor_centavos END), 0) FROM ' . self::t() . '
			 WHERE carteira_id = %d AND (de_id = %d OR para_id = %d) AND data > %s AND data <= %s',
			$meio_id,
			$carteira_id,
			$meio_id,
			$meio_id,
			$desde,
			$ate
		) );
	}

	/**
	 * Extrato: acha a outra conta pelo texto da linha ("TED para Nubank", "Pix enviado conta Inter 1234").
	 * Compara com apelido, banco e final das contas (sem cartão) da carteira, menos a do próprio extrato.
	 */
	public static function conta_pelo_texto( $carteira_id, $texto, $menos_id ) {
		$txt = ' ' . preg_replace( '/[^a-z0-9]+/', ' ', remove_accents( mb_strtolower( (string) $texto ) ) ) . ' ';
		$achou = array();
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			if ( 'cartao' === $m->tipo || (int) $m->id === (int) $menos_id ) {
				continue;
			}
			$nomes = array_filter( array( $m->apelido, $m->instituicao && 'outro' !== $m->instituicao ? $m->instituicao : '', $m->final4 ) );
			foreach ( $nomes as $n ) {
				$n = trim( preg_replace( '/[^a-z0-9]+/', ' ', remove_accents( mb_strtolower( (string) $n ) ) ) );
				if ( strlen( $n ) >= 3 && false !== strpos( $txt, ' ' . $n . ' ' ) ) {
					$achou[ (int) $m->id ] = $m;
					break;
				}
			}
		}
		return 1 === count( $achou ) ? reset( $achou ) : null; // duas ou mais possíveis: melhor não adivinhar
	}
}
