<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lançamentos: gravar (com parcelas no cartão), contas fixas e os totais das telas.
 *
 * Regras:
 * - valor_centavos é sempre positivo; o sentido vem de tipo (entrada, saida, investimento).
 * - competencia é o mês em que o valor conta no resultado. No cartão, é o mês de vencimento da fatura.
 * - Compra parcelada vira N lançamentos com o mesmo compra_id (o id da 1ª parcela), um em cada fatura.
 * - Conta fixa gera lançamentos "previsto" até 11 meses à frente; o cliente confirma quando pagar.
 */
class Carteiraok_Lancamentos {

	const TIPOS          = array( 'entrada', 'saida', 'investimento' );
	const MESES_A_FRENTE = 11;

	/** Repetição das fixas: nome => de quantos em quantos meses. */
	const FREQUENCIAS = array( 'mensal' => 1, 'bimestral' => 2, 'trimestral' => 3, 'semestral' => 6, 'anual' => 12 );

	/** Intervalo de uma conta fixa: array( unidade dia|semana|mes|ano, quantidade ). */
	public static function intervalo_da_fixa( $f ) {
		$f  = (object) $f;
		$fr = ! empty( $f->frequencia ) ? $f->frequencia : 'mensal';
		if ( 'anual' === $fr ) {
			return array( 'ano', 1 );
		}
		if ( isset( self::FREQUENCIAS[ $fr ] ) ) {
			return array( 'mes', self::FREQUENCIAS[ $fr ] );
		}
		if ( 'semanal' === $fr ) {
			return array( 'semana', 1 );
		}
		if ( 'diaria' === $fr ) {
			return array( 'dia', 1 );
		}
		if ( 'custom' === $fr ) {
			$u = in_array( $f->intervalo_unid ?? '', array( 'dia', 'semana', 'mes', 'ano' ), true ) ? $f->intervalo_unid : 'mes';
			$q = max( 1, min( array( 'dia' => 365, 'semana' => 52, 'mes' => 60, 'ano' => 10 )[ $u ], (int) ( $f->intervalo_qtd ?? 1 ) ) );
			return array( $u, $q );
		}
		return array( 'mes', 1 );
	}

	/** De quantos em quantos meses a fixa cai (null se ela anda por dias ou semanas). */
	public static function passo_meses( $f ) {
		list( $u, $q ) = self::intervalo_da_fixa( $f );
		if ( 'mes' === $u ) {
			return $q;
		}
		return 'ano' === $u ? 12 * $q : null;
	}

	/** De quantos em quantos dias a fixa cai (0 se ela anda por meses). */
	public static function passo_dias( $f ) {
		list( $u, $q ) = self::intervalo_da_fixa( $f );
		return 'dia' === $u ? $q : ( 'semana' === $u ? 7 * $q : 0 );
	}

	/** Primeira data de uma fixa: o dia dela dentro do mês de início (dia 31 em mês curto vira o último). */
	public static function primeira_data( $inicio, $dia ) {
		$mes = substr( $inicio, 0, 7 ) . '-01';
		return substr( $mes, 0, 8 ) . sprintf( '%02d', min( max( 1, (int) $dia ), (int) gmdate( 't', strtotime( $mes . ' 12:00:00' ) ) ) );
	}

	/** Uma data 'Y-m-d' mais N dias. */
	private static function mais_dias( $data, $n ) {
		$dt = DateTime::createFromFormat( '!Y-m-d', $data );
		$dt->modify( ( $n >= 0 ? '+' : '' ) . (int) $n . ' days' );
		return $dt->format( 'Y-m-d' );
	}

	private static function t( $nome ) {
		return Carteiraok_DB::tabela( $nome );
	}

	/**
	 * Grava um lançamento (ou as parcelas de uma compra).
	 *
	 * $d: tipo, data (AAAA-MM-DD), valor (texto ou centavos com valor_em_centavos), descricao, grupo_id,
	 *     titular_id, meio_id, parcelas (1..120), valor_eh_parcela (bool), parcela_inicial (para faturas
	 *     que chegam no meio do parcelamento, ex.: 3 de 10), so_esta (não cria as próximas parcelas),
	 *     negativo (estorno: grava saída com valor negativo),
	 *     intervalo_qtd + intervalo_unid (dia|semana|mes|ano; só fora do cartão: de quanto em quanto tempo
	 *     vence cada parcela; padrão 1 mês),
	 *     reembolsavel, origem, status, documento_id.
	 * Devolve array de ids ou WP_Error.
	 */
	public static function gravar( $carteira_id, array $d, $user_id = 0 ) {
		global $wpdb;
		$carteira_id = (int) $carteira_id;
		$tipo        = in_array( $d['tipo'] ?? '', self::TIPOS, true ) ? $d['tipo'] : 'saida';
		$data        = self::data_valida( $d['data'] ?? '' );
		if ( ! $data ) {
			return new WP_Error( 'data', 'Informe uma data válida.' );
		}
		$valor = ! empty( $d['valor_em_centavos'] ) ? (int) $d['valor'] : Carteiraok_Util::para_centavos( $d['valor'] ?? '' );
		$valor = abs( $valor );
		if ( $valor <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor.' );
		}
		// Estorno no cartão: gasto negativo (desconta do grupo e da fatura; não é entrada nem conta no dízimo).
		if ( ! empty( $d['negativo'] ) ) {
			$valor        = -$valor;
			$tipo         = 'saida';
			$d['so_esta'] = true;
		}
		$grupo   = Carteiraok_Carteira::da_carteira( 'grupos', $d['grupo_id'] ?? 0, $carteira_id );
		$titular = Carteiraok_Carteira::da_carteira( 'titulares', $d['titular_id'] ?? 0, $carteira_id );
		$meio_id = Carteiraok_Carteira::da_carteira( 'meios', $d['meio_id'] ?? 0, $carteira_id );
		$meio    = $meio_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meios' ) . ' WHERE id = %d', $meio_id ) ) : null;

		$parcelas = max( 1, min( 120, (int) ( $d['parcelas'] ?? 1 ) ) );
		$inicial  = max( 1, min( $parcelas, (int) ( $d['parcela_inicial'] ?? 1 ) ) );
		$cartao   = $meio && 'cartao' === $meio->tipo && $meio->dia_fechamento && $meio->dia_vencimento;
		// De quanto em quanto tempo vence cada parcela (fora do cartão; no cartão é sempre uma por fatura/mês).
		$unid = in_array( $d['intervalo_unid'] ?? '', array( 'dia', 'semana', 'mes', 'ano' ), true ) ? $d['intervalo_unid'] : 'mes';
		$qtd  = max( 1, min( array( 'dia' => 365, 'semana' => 52, 'mes' => 60, 'ano' => 10 )[ $unid ], (int) ( $d['intervalo_qtd'] ?? 1 ) ) );
		if ( ! $cartao && $parcelas > 1 && ( $parcelas - 1 ) * $qtd * array( 'dia' => 1, 'semana' => 7, 'mes' => 31, 'ano' => 366 )[ $unid ] > 366 * 50 ) {
			return new WP_Error( 'intervalo', 'As parcelas passariam de 50 anos. Diminua a quantidade ou o intervalo.' );
		}
		if ( $cartao ) {
			$primeira = ! empty( $d['competencia'] ) ? Carteiraok_Util::mes( $d['competencia'] ) : Carteiraok_Util::mes_fatura( $data, $meio->dia_fechamento, $meio->dia_vencimento );
		} else {
			$primeira = ! empty( $d['competencia'] ) ? Carteiraok_Util::mes( $d['competencia'] ) : Carteiraok_Util::mes( $data );
		}

		// Valor de cada parcela: se veio o total, divide e põe a sobra de centavos na 1ª.
		if ( $parcelas > 1 && empty( $d['valor_eh_parcela'] ) ) {
			$base  = intdiv( $valor, $parcelas );
			$sobra = $valor - $base * $parcelas;
		} else {
			$base  = $valor;
			$sobra = 0;
		}

		$agora   = Carteiraok_Util::agora();
		$status  = in_array( $d['status'] ?? '', array( 'previsto', 'confirmado' ), true ) ? $d['status'] : 'confirmado';
		$origem  = in_array( $d['origem'] ?? '', array( 'manual', 'whatsapp', 'email', 'fatura', 'extrato', 'fixa', 'importacao', 'captura', 'claude' ), true ) ? $d['origem'] : 'manual';
		$ids     = array();
		$compra  = null;
		// so_esta: grava só a parcela da fatura (com o n/N), sem criar as próximas.
		$ultima  = ! empty( $d['so_esta'] ) ? $inicial : $parcelas;
		for ( $n = $inicial; $n <= $ultima; $n++ ) {
			// No cartão todas as parcelas guardam a data da compra (a fatura é a competência). Fora do cartão (boleto,
			// carnê, empréstimo) cada parcela vence um mês depois: a data anda junto para o aviso de vencimento.
			$data_n = ( $cartao || $parcelas < 2 ) ? $data : self::data_somar( $data, ( $n - $inicial ) * $qtd, $unid );
			// Fora do cartão a competência é o mês em que a parcela vence (com intervalo em dias ou semanas, mais de uma cai no mesmo mês).
			$comp_n = ( ! $cartao && $parcelas > 1 && empty( $d['competencia'] ) ) ? Carteiraok_Util::mes( $data_n ) : Carteiraok_Util::somar_meses( $primeira, $n - $inicial );
			$linha = array(
				'carteira_id'    => $carteira_id,
				'tipo'           => $tipo,
				'data'           => $data_n,
				'competencia'    => $comp_n,
				'valor_centavos' => $base + ( $n === $inicial ? $sobra : 0 ),
				'descricao'      => mb_substr( sanitize_text_field( $d['descricao'] ?? '' ), 0, 160 ),
				'grupo_id'       => $grupo,
				'titular_id'     => $titular,
				'meio_id'        => $meio_id,
				'parcela'        => $parcelas > 1 ? $n : null,
				'parcelas'       => $parcelas > 1 ? $parcelas : null,
				'compra_id'      => $compra,
				'recorrente_id'  => ! empty( $d['recorrente_id'] ) ? (int) $d['recorrente_id'] : null,
				'reembolsavel'   => ! empty( $d['reembolsavel'] ) ? 1 : 0,
				'origem'         => $origem,
				// Parcelas futuras ficam "previsto" até a fatura daquele mês chegar (ou até serem pagas).
				'status'         => ( $parcelas > 1 && ( $n > $inicial || ( ! $cartao && $data_n > Carteiraok_Util::agora( 'Y-m-d' ) ) ) ) ? 'previsto' : $status,
				'documento_id'   => ! empty( $d['documento_id'] ) ? (int) $d['documento_id'] : null,
				'lancado_por'    => $user_id ? (int) $user_id : null,
				'criado_em'      => $agora,
				'atualizado_em'  => $agora,
			);
			$wpdb->insert( self::t( 'lancamentos' ), $linha );
			$id = (int) $wpdb->insert_id;
			if ( ! $id ) {
				return new WP_Error( 'banco', 'Não foi possível gravar agora.' );
			}
			if ( null === $compra && $parcelas > 1 ) {
				$compra = $id;
				$wpdb->update( self::t( 'lancamentos' ), array( 'compra_id' => $id ), array( 'id' => $id ) );
			}
			$ids[] = $id;
		}
		return $ids;
	}

	/** A data mais $k dias, semanas, meses ou anos (dia 31 em mês de 30 vira 30). */
	private static function data_somar( $data, $k, $unid ) {
		if ( 'dia' === $unid || 'semana' === $unid ) {
			$dt = DateTime::createFromFormat( '!Y-m-d', $data );
			$dt->modify( '+' . ( (int) $k * ( 'semana' === $unid ? 7 : 1 ) ) . ' days' );
			return $dt->format( 'Y-m-d' );
		}
		return self::data_mais_meses( $data, 'ano' === $unid ? 12 * (int) $k : (int) $k );
	}

	/** Mesma data N meses depois (dia 31 em mês de 30 vira 30). */
	private static function data_mais_meses( $data, $n ) {
		$mes = Carteiraok_Util::somar_meses( substr( $data, 0, 7 ) . '-01', $n );
		$dia = min( (int) substr( $data, 8, 2 ), (int) gmdate( 't', strtotime( $mes . ' 12:00:00' ) ) );
		return substr( $mes, 0, 8 ) . sprintf( '%02d', $dia );
	}

	private static function data_valida( $data ) {
		$dt = DateTime::createFromFormat( '!Y-m-d', (string) $data );
		return $dt && $dt->format( 'Y-m-d' ) === (string) $data ? $data : null;
	}

	/** Apaga um lançamento; com $todas_parcelas, apaga a compra inteira. */
	public static function apagar( $carteira_id, $id, $todas_parcelas = false ) {
		global $wpdb;
		$l = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'lancamentos' ) . ' WHERE id = %d AND carteira_id = %d', $id, $carteira_id ) );
		if ( ! $l ) {
			return false;
		}
		if ( $todas_parcelas && $l->compra_id ) {
			return (bool) $wpdb->delete( self::t( 'lancamentos' ), array( 'compra_id' => (int) $l->compra_id, 'carteira_id' => (int) $carteira_id ) );
		}
		return (bool) $wpdb->delete( self::t( 'lancamentos' ), array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
	}

	/**
	 * Apaga de uma vez tudo o que uma fatura (ou extrato) lançou: recebe os ids mostrados no lote do Histórico.
	 * Só apaga o que é da carteira e veio de arquivo (origem fatura ou extrato), com todas as parcelas das compras.
	 * Lançamento manual, do celular ou do WhatsApp que a conferência apenas ligou ao documento nunca é apagado.
	 * Devolve quantas linhas foram apagadas.
	 */
	public static function apagar_lote_arquivo( $carteira_id, array $ids ) {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || count( $ids ) > 2000 ) {
			return 0;
		}
		$t   = self::t( 'lancamentos' );
		$in  = implode( ',', $ids );
		$sel = $wpdb->get_results( $wpdb->prepare( "SELECT id, compra_id FROM {$t} WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND id IN ( {$in} )", $carteira_id ) ); // phpcs:ignore
		if ( ! $sel ) {
			return 0;
		}
		$compras = array();
		$soltos  = array();
		foreach ( $sel as $l ) {
			if ( $l->compra_id ) {
				$compras[] = (int) $l->compra_id;
			} else {
				$soltos[] = (int) $l->id;
			}
		}
		$wpdb->query( 'START TRANSACTION' );
		$n = 0;
		if ( $compras ) {
			$c  = implode( ',', array_unique( $compras ) );
			$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND compra_id IN ( {$c} )", $carteira_id ) ); // phpcs:ignore
		}
		if ( $soltos ) {
			$n += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND id IN ( " . implode( ',', $soltos ) . ' )', $carteira_id ) ); // phpcs:ignore
		}
		$wpdb->query( 'COMMIT' );
		return $n;
	}

	/**
	 * Troca o cartão ou a conta de tudo o que um envio de fatura/extrato lançou (ids do lote do Histórico), com todas
	 * as parcelas das compras. Mantém a fatura (competência) de cada linha: só muda o meio. Devolve quantas linhas mudou.
	 */
	public static function trocar_meio_lote( $carteira_id, array $ids, $meio_id ) {
		global $wpdb;
		$meio_id = (int) Carteiraok_Carteira::da_carteira( 'meios', $meio_id, $carteira_id );
		$ids     = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $meio_id || ! $ids || count( $ids ) > 2000 ) {
			return 0;
		}
		$t   = self::t( 'lancamentos' );
		$in  = implode( ',', $ids );
		$sel = $wpdb->get_results( $wpdb->prepare( "SELECT id, compra_id FROM {$t} WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND id IN ( {$in} )", $carteira_id ) ); // phpcs:ignore
		$compras = array();
		$soltos  = array();
		foreach ( (array) $sel as $l ) {
			if ( $l->compra_id ) {
				$compras[] = (int) $l->compra_id;
			} else {
				$soltos[] = (int) $l->id;
			}
		}
		$n   = 0;
		$agora = Carteiraok_Util::agora();
		if ( $compras ) {
			$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET meio_id = %d, atualizado_em = %s WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND compra_id IN ( " . implode( ',', array_unique( $compras ) ) . ' )', $meio_id, $agora, $carteira_id ) ); // phpcs:ignore
		}
		if ( $soltos ) {
			$n += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET meio_id = %d, atualizado_em = %s WHERE carteira_id = %d AND origem IN ( 'fatura', 'extrato' ) AND id IN ( " . implode( ',', $soltos ) . ' )', $meio_id, $agora, $carteira_id ) ); // phpcs:ignore
		}
		return $n;
	}

	public static function um( $carteira_id, $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'lancamentos' ) . ' WHERE id = %d AND carteira_id = %d', $id, $carteira_id ) );
	}

	/**
	 * Edita um lançamento. Parcela: descrição, grupo, quem e "a receber" podem valer para todas as parcelas da compra;
	 * valor muda só esta parcela; data e meio não mudam (mudariam as faturas de todas: apague e lance de novo).
	 * Sem parcela: muda tudo e recalcula o mês (no cartão, o mês da fatura).
	 */
	public static function editar( $carteira_id, $id, array $d, $todas = false ) {
		global $wpdb;
		$l = self::um( $carteira_id, $id );
		if ( ! $l ) {
			return new WP_Error( 'id', 'Lançamento não encontrado.' );
		}
		// Mudou a categoria: guarda para a mesma loja vir certa da próxima vez (fatura, frase, iPhone, Claude).
		if ( array_key_exists( 'grupo_id', $d ) && (int) $d['grupo_id'] && (int) $d['grupo_id'] !== (int) $l->grupo_id ) {
			Carteiraok_Categorias::aprender( $carteira_id, $d['descricao'] ?? $l->descricao, (int) $d['grupo_id'] );
		}
		$comum = array(
			'descricao'     => mb_substr( sanitize_text_field( $d['descricao'] ?? $l->descricao ), 0, 160 ),
			'grupo_id'      => array_key_exists( 'grupo_id', $d ) ? Carteiraok_Carteira::da_carteira( 'grupos', $d['grupo_id'], $carteira_id ) : $l->grupo_id,
			'titular_id'    => array_key_exists( 'titular_id', $d ) ? Carteiraok_Carteira::da_carteira( 'titulares', $d['titular_id'], $carteira_id ) : $l->titular_id,
			'reembolsavel'  => array_key_exists( 'reembolsavel', $d ) ? ( ! empty( $d['reembolsavel'] ) ? 1 : 0 ) : (int) $l->reembolsavel,
			'atualizado_em' => Carteiraok_Util::agora(),
		);
		$valor = isset( $d['valor'] ) && '' !== $d['valor'] ? abs( Carteiraok_Util::para_centavos( $d['valor'] ) ) : abs( (int) $l->valor_centavos );
		if ( $valor <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor.' );
		}
		if ( (int) $l->valor_centavos < 0 ) {
			$valor = -$valor; // estorno continua estorno
		}
		if ( $l->compra_id ) {
			if ( $todas ) {
				$wpdb->update( self::t( 'lancamentos' ), $comum, array( 'compra_id' => (int) $l->compra_id, 'carteira_id' => (int) $carteira_id ) );
			} else {
				$wpdb->update( self::t( 'lancamentos' ), $comum, array( 'id' => (int) $id ) );
			}
			$wpdb->update( self::t( 'lancamentos' ), array( 'valor_centavos' => $valor ), array( 'id' => (int) $id ) );
			return true;
		}
		if ( $valor !== (int) $l->valor_centavos && self::percentual_da_fixa( $carteira_id, $l ) > 0 ) {
			$comum['origem'] = 'manual'; // dízimo com valor à mão: para de acompanhar as entradas
		}
		$data = self::data_valida( $d['data'] ?? '' ) ? $d['data'] : $l->data;
		$tipo = in_array( $d['tipo'] ?? '', self::TIPOS, true ) ? $d['tipo'] : $l->tipo;
		$meio_id = Carteiraok_Carteira::da_carteira( 'meios', $d['meio_id'] ?? 0, $carteira_id );
		$meio    = $meio_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meios' ) . ' WHERE id = %d', $meio_id ) ) : null;
		if ( $l->recorrente_id && 'previsto' === $l->status ) {
			$comp = $l->competencia; // conta fixa prevista continua no mês dela
		} elseif ( $meio && 'cartao' === $meio->tipo && $meio->dia_fechamento && $meio->dia_vencimento ) {
			$comp = Carteiraok_Util::mes_fatura( $data, $meio->dia_fechamento, $meio->dia_vencimento );
		} else {
			$comp = Carteiraok_Util::mes( $data );
		}
		$wpdb->update( self::t( 'lancamentos' ), $comum + array(
			'tipo'           => $tipo,
			'data'           => $data,
			'competencia'    => $comp,
			'valor_centavos' => $valor,
			'meio_id'        => $meio_id,
		), array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
		return true;
	}

	/**
	 * Empréstimo: o dinheiro que entra na conta + as parcelas a pagar (a diferença são os juros), tudo ou nada.
	 *
	 * $d: valor (o que entra), data, meio_entrada (conta, nunca cartão), parcelas, valor_parcela, data_parcela (1ª),
	 *     meio_id (por onde paga), intervalo_qtd + intervalo_unid, descricao, titular_id, grupo_id (das parcelas),
	 *     reembolsavel (das parcelas).
	 * As linhas ficam ligadas por emprestimo_id (= id da entrada) e a entrada não conta no dízimo.
	 * Devolve o id da entrada ou WP_Error.
	 */
	public static function emprestimo( $carteira_id, array $d, $user_id = 0 ) {
		global $wpdb;
		$t       = self::t( 'lancamentos' );
		$entrada = abs( (int) Carteiraok_Util::para_centavos( $d['valor'] ?? '' ) );
		$parcela = abs( (int) Carteiraok_Util::para_centavos( $d['valor_parcela'] ?? '' ) );
		$n       = (int) ( $d['parcelas'] ?? 0 );
		if ( $entrada <= 0 ) {
			return new WP_Error( 'valor', 'Informe quanto vai entrar do empréstimo.' );
		}
		if ( $parcela <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor de cada parcela do empréstimo.' );
		}
		if ( $n < 1 || $n > 120 ) {
			return new WP_Error( 'parcelas', 'O número de parcelas vai de 1 a 120.' );
		}
		$conta = (int) Carteiraok_Carteira::da_carteira( 'meios', $d['meio_entrada'] ?? 0, $carteira_id );
		if ( ! $conta || 'cartao' === $wpdb->get_var( $wpdb->prepare( 'SELECT tipo FROM ' . self::t( 'meios' ) . ' WHERE id = %d', $conta ) ) ) {
			return new WP_Error( 'conta', 'Escolha a conta em que o dinheiro do empréstimo entra.' );
		}
		$data = self::data_valida( $d['data'] ?? '' );
		$data_parcela = self::data_valida( $d['data_parcela'] ?? '' );
		if ( ! $data || ! $data_parcela ) {
			return new WP_Error( 'data', 'Informe a data em que o dinheiro entra e a data da 1ª parcela.' );
		}
		if ( $data_parcela < $data ) {
			return new WP_Error( 'data', 'A 1ª parcela está antes da data em que o dinheiro entra. Confira as datas.' );
		}
		$hoje  = Carteiraok_Util::agora( 'Y-m-d' );
		$nome  = trim( (string) ( $d['descricao'] ?? '' ) );
		$comum = array(
			'valor_em_centavos' => true,
			'descricao'         => '' !== $nome ? $nome : 'Empréstimo',
			'titular_id'        => $d['titular_id'] ?? 0,
			'origem'            => 'manual',
		);
		$wpdb->query( 'START TRANSACTION' );
		$e = self::gravar( $carteira_id, $comum + array(
			'tipo'     => 'entrada',
			'valor'    => $entrada,
			'data'     => $data,
			'meio_id'  => $conta,
			'grupo_id' => self::grupo_do_emprestimo( $carteira_id ),
			'status'   => $data > $hoje ? 'previsto' : 'confirmado',
		), $user_id );
		$s = is_wp_error( $e ) ? $e : self::gravar( $carteira_id, $comum + array(
			'tipo'             => 'saida',
			'valor'            => $parcela,
			'valor_eh_parcela' => true,
			'parcelas'         => $n,
			'data'             => $data_parcela,
			'meio_id'          => $d['meio_id'] ?? 0,
			'grupo_id'         => $d['grupo_id'] ?? 0,
			'intervalo_qtd'    => $d['intervalo_qtd'] ?? 1,
			'intervalo_unid'   => $d['intervalo_unid'] ?? 'mes',
			'reembolsavel'     => ! empty( $d['reembolsavel'] ),
			'status'           => $data_parcela > $hoje ? 'previsto' : 'confirmado',
		), $user_id );
		if ( is_wp_error( $s ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $s;
		}
		$ids = implode( ',', array_map( 'intval', array_merge( $e, $s ) ) );
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET emprestimo_id = %d WHERE carteira_id = %d AND id IN ({$ids})", $e[0], $carteira_id ) ) ) { // phpcs:ignore
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'banco', 'Não foi possível gravar agora. Nada foi lançado.' );
		}
		$wpdb->query( 'COMMIT' );
		return (int) $e[0];
	}

	/** Grupo de entrada do dinheiro do empréstimo (cria na primeira vez), para não se misturar com vendas e salário. */
	private static function grupo_do_emprestimo( $carteira_id ) {
		global $wpdb;
		$t  = self::t( 'grupos' );
		$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE carteira_id = %d AND tipo = 'entrada' AND ativo = 1 AND nome LIKE %s ORDER BY id LIMIT 1", $carteira_id, 'Empr%stimo%' ) );
		if ( ! $id ) {
			$ordem = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(ordem) FROM {$t} WHERE carteira_id = %d AND tipo = 'entrada' AND pai_id IS NULL", $carteira_id ) );
			$wpdb->insert( $t, array( 'carteira_id' => (int) $carteira_id, 'nome' => 'Empréstimos recebidos', 'tipo' => 'entrada', 'ordem' => $ordem + 1 ) );
			$id = (int) $wpdb->insert_id;
		}
		return $id;
	}

	/** Números de um empréstimo: entrou, a pagar (soma das parcelas), quantas parcelas e quanto já foi confirmado. */
	public static function resumo_emprestimo( $carteira_id, $emprestimo_id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT COALESCE(SUM(IF(tipo = \'entrada\', valor_centavos, 0)),0) AS entrou, COALESCE(SUM(IF(tipo = \'saida\', valor_centavos, 0)),0) AS pagar,
				COALESCE(SUM(tipo = \'saida\'),0) AS n, COALESCE(SUM(IF(tipo = \'saida\' AND status = \'confirmado\', valor_centavos, 0)),0) AS pago,
				MIN(IF(tipo = \'saida\', competencia, NULL)) AS de, MAX(IF(tipo = \'saida\', competencia, NULL)) AS ate
			 FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND emprestimo_id = %d', $carteira_id, $emprestimo_id
		) );
	}

	/** Apaga o empréstimo inteiro: o que entrou e todas as parcelas. */
	public static function apagar_emprestimo( $carteira_id, $emprestimo_id ) {
		global $wpdb;
		return (int) $emprestimo_id > 0 && (bool) $wpdb->delete( self::t( 'lancamentos' ), array( 'emprestimo_id' => (int) $emprestimo_id, 'carteira_id' => (int) $carteira_id ) );
	}

	/** As parcelas guardadas de uma compra, em ordem. */
	public static function da_compra( $carteira_id, $compra_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND compra_id = %d ORDER BY parcela, id', $carteira_id, $compra_id ) );
	}

	/**
	 * Intervalo entre as parcelas, deduzido das duas últimas datas (as primeiras podem ter a data do pagamento):
	 * array( quantidade, unidade dia|mes ). No cartão ou sem como saber, 1 mês.
	 */
	public static function intervalo_da_compra( array $linhas ) {
		$n = count( $linhas );
		if ( $n < 2 ) {
			return array( 1, 'mes' );
		}
		$a = $linhas[ $n - 2 ];
		$b = $linhas[ $n - 1 ];
		$k = max( 1, (int) $b->parcela - (int) $a->parcela );
		if ( $b->data <= $a->data ) {
			return array( 1, 'mes' );
		}
		$meses = self::meses_entre( $a->data, $b->data );
		$da    = (int) substr( $a->data, 8, 2 );
		$db    = (int) substr( $b->data, 8, 2 );
		$fim_a = $da === (int) gmdate( 't', strtotime( $a->data . ' 12:00:00' ) );
		$fim_b = $db === (int) gmdate( 't', strtotime( $b->data . ' 12:00:00' ) );
		if ( $meses > 0 && 0 === $meses % $k && ( $da === $db || ( $fim_b && $da > $db ) || ( $fim_a && $db > $da && $da < 31 ) ) ) {
			return array( intdiv( $meses, $k ), 'mes' );
		}
		return array( max( 1, (int) round( ( strtotime( $b->data . ' 12:00:00' ) - strtotime( $a->data . ' 12:00:00' ) ) / 86400 / $k ) ), 'dia' );
	}

	/**
	 * Edita uma compra parcelada inteira (tela Editar): o que editar() já faz mais, para a compra toda:
	 * meio_id (conta ou cartão), data (da compra no cartão; da 1ª parcela guardada fora dele), parcelas (total),
	 * intervalo_qtd + intervalo_unid (fora do cartão) e valor_alcance (esta | diante | todas).
	 * O que não vier, ou vier igual, não muda (faturas ajustadas à mão continuam onde estão).
	 * As parcelas que já existem são mudadas no lugar; só cria ou apaga no fim da fila, e nunca apaga parcela
	 * confirmada. Devolve true ou WP_Error (nesse caso nada mudou).
	 */
	public static function editar_compra( $carteira_id, $id, array $d, $todas = false, $user_id = 0 ) {
		global $wpdb;
		$l = self::um( $carteira_id, $id );
		if ( ! $l || ! $l->compra_id ) {
			return self::editar( $carteira_id, $id, $d, $todas );
		}
		$t      = self::t( 'lancamentos' );
		$linhas = self::da_compra( $carteira_id, $l->compra_id );
		$um     = $linhas[0];
		$ultima = end( $linhas );
		$ini    = (int) $um->parcela;
		$n_velho = (int) $l->parcelas;

		$busca_meio = function ( $mid ) use ( $wpdb, $carteira_id ) {
			return $mid ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meios' ) . ' WHERE id = %d AND carteira_id = %d', $mid, $carteira_id ) ) : null;
		};
		$e_cartao = function ( $m ) {
			return $m && 'cartao' === $m->tipo && $m->dia_fechamento && $m->dia_vencimento;
		};
		$meio_velho = $busca_meio( (int) $um->meio_id );
		$meio_id    = array_key_exists( 'meio_id', $d ) ? (int) Carteiraok_Carteira::da_carteira( 'meios', $d['meio_id'], $carteira_id ) : (int) $um->meio_id;
		if ( ! $meio_id && $meio_velho && ! (int) $meio_velho->ativo ) {
			$meio_id = (int) $meio_velho->id; // conta desativada não aparece na lista da tela: não perder
		}
		$meio       = $busca_meio( $meio_id );
		$era_cartao = $e_cartao( $meio_velho );
		$cartao     = $e_cartao( $meio );
		$muda_meio  = $meio_id !== (int) $um->meio_id;

		if ( isset( $d['data'] ) && '' !== $d['data'] && ! self::data_valida( $d['data'] ) ) {
			return new WP_Error( 'data', 'Informe uma data válida.' );
		}
		$data      = ! empty( $d['data'] ) ? $d['data'] : $um->data;
		$muda_data = $data !== $um->data;

		$n = isset( $d['parcelas'] ) && '' !== $d['parcelas'] ? (int) $d['parcelas'] : $n_velho;
		if ( $n < 1 || $n > 120 ) {
			return new WP_Error( 'parcelas', 'O número de parcelas vai de 1 a 120.' );
		}
		if ( $n < $ini ) {
			return new WP_Error( 'parcelas', 'Esta compra começa na parcela ' . $ini . ': o total não pode ser menor que isso.' );
		}
		foreach ( $linhas as $x ) {
			if ( $n < $n_velho && (int) $x->parcela > $n && 'confirmado' === $x->status ) {
				return new WP_Error( 'parcelas', 'A parcela ' . (int) $x->parcela . ' já está confirmada, então não dá para diminuir para ' . $n . '. Nada foi mudado.' );
			}
		}

		list( $qtd_v, $unid_v ) = self::intervalo_da_compra( $era_cartao ? array() : $linhas );
		$unid = in_array( $d['intervalo_unid'] ?? '', array( 'dia', 'semana', 'mes', 'ano' ), true ) ? $d['intervalo_unid'] : $unid_v;
		$qtd  = isset( $d['intervalo_qtd'] ) && (int) $d['intervalo_qtd'] > 0 ? (int) $d['intervalo_qtd'] : $qtd_v;
		$qtd  = min( array( 'dia' => 3660, 'semana' => 520, 'mes' => 120, 'ano' => 10 )[ $unid ], $qtd );
		$muda_int = ! $cartao && ( $qtd !== $qtd_v || $unid !== $unid_v );
		if ( ! $cartao && ( $n - 1 ) * $qtd * array( 'dia' => 1, 'semana' => 7, 'mes' => 31, 'ano' => 366 )[ $unid ] > 366 * 50 ) {
			return new WP_Error( 'intervalo', 'As parcelas passariam de 50 anos. Diminua a quantidade ou o intervalo.' );
		}
		if ( isset( $d['valor'] ) && '' !== $d['valor'] && 0 === (int) Carteiraok_Util::para_centavos( $d['valor'] ) ) {
			return new WP_Error( 'valor', 'Informe o valor.' );
		}

		$wpdb->query( 'START TRANSACTION' );
		$r = self::editar( $carteira_id, $id, $d, $todas );
		if ( is_wp_error( $r ) ) {
			$wpdb->query( 'ROLLBACK' );
			return $r;
		}
		$agora  = Carteiraok_Util::agora();
		$hoje   = substr( $agora, 0, 10 );
		$falhou = false;
		$grava  = function ( $rid, array $dados ) use ( $wpdb, $t, $carteira_id, $agora, &$falhou ) {
			if ( $dados && false === $wpdb->update( $t, $dados + array( 'atualizado_em' => $agora ), array( 'id' => (int) $rid, 'carteira_id' => (int) $carteira_id ) ) ) {
				$falhou = true;
			}
		};

		// Valor: só se mudou mesmo (a 1ª parcela pode ter uns centavos a mais, que não vão para as outras).
		$valor = (int) self::um( $carteira_id, $id )->valor_centavos;
		$alc   = $d['valor_alcance'] ?? 'esta';
		if ( $valor !== (int) $l->valor_centavos && in_array( $alc, array( 'diante', 'todas' ), true ) ) {
			foreach ( $linhas as $x ) {
				if ( 'todas' === $alc || (int) $x->parcela >= (int) $l->parcela ) {
					$grava( $x->id, array( 'valor_centavos' => $valor ) );
				}
			}
		}

		// Datas e meses de cada parcela.
		$refaz = $muda_data || $muda_int || ( $muda_meio && ( $cartao || $era_cartao ) );
		$passo = function ( $base, $k ) use ( $qtd, $unid ) {
			return self::data_somar( $base, $k * $qtd, $unid );
		};
		if ( $cartao ) {
			$fatura = Carteiraok_Util::mes_fatura( $data, $meio->dia_fechamento, $meio->dia_vencimento );
			if ( $era_cartao ) {
				// De cartão para cartão (ou só a data): anda o mesmo tanto que a fatura andou. Vale também para
				// compra que entrou no meio (3/10) e para fatura adiantada ou adiada à mão.
				$anda = self::meses_entre( Carteiraok_Util::mes_fatura( $um->data, $meio_velho->dia_fechamento, $meio_velho->dia_vencimento ), $fatura );
			}
		}
		foreach ( $linhas as $x ) {
			$k     = (int) $x->parcela - $ini;
			$dados = array();
			if ( $muda_meio ) {
				$dados['meio_id'] = $meio_id ? $meio_id : null;
			}
			if ( $refaz && $cartao ) {
				$dados['data']        = $data;
				$dados['competencia'] = $era_cartao ? Carteiraok_Util::somar_meses( $x->competencia, $anda ) : Carteiraok_Util::somar_meses( $fatura, $k );
				if ( ! $era_cartao && 0 === $k ) {
					$dados['status'] = 'confirmado'; // a compra já foi feita; as próximas a fatura confirma
				}
			} elseif ( $refaz && ( 0 === $k || $era_cartao || 'confirmado' !== $x->status ) ) {
				// Fora do cartão, parcela já paga (que não a 1ª) fica com a data do pagamento.
				$dados['data']        = $passo( $data, $k );
				$dados['competencia'] = Carteiraok_Util::mes( $dados['data'] );
				if ( $dados['data'] > $hoje ) {
					$dados['status'] = 'previsto'; // ainda não venceu
				}
			}
			$grava( $x->id, $dados );
		}

		if ( $n !== $n_velho ) {
			foreach ( $linhas as $x ) {
				if ( (int) $x->parcela > $n ) {
					$falhou = false === $wpdb->delete( $t, array( 'id' => (int) $x->id, 'carteira_id' => (int) $carteira_id ) ) || $falhou;
				} else {
					$grava( $x->id, 1 === $n ? array( 'parcelas' => null, 'parcela' => null, 'compra_id' => null ) : array( 'parcelas' => $n ) );
				}
			}
			// Só estica a fila se ela ia até o fim (fatura importada pode ter guardado só uma parcela).
			if ( $n > $n_velho && (int) $ultima->parcela === $n_velho ) {
				$base = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $ultima->id ), ARRAY_A ); // phpcs:ignore
				for ( $p = $n_velho + 1; $p <= $n; $p++ ) {
					$nova = $base;
					unset( $nova['id'] );
					$nova['parcela']     = $p;
					$nova['data']        = $cartao ? $base['data'] : $passo( $base['data'], $p - $n_velho );
					$nova['competencia'] = $cartao ? Carteiraok_Util::somar_meses( $base['competencia'], $p - $n_velho ) : Carteiraok_Util::mes( $nova['data'] );
					$nova['status']      = 'previsto';
					$nova['lancado_por'] = $user_id ? (int) $user_id : $base['lancado_por'];
					$nova['atualizado_em'] = $agora; // criado_em continua o da compra: é o mesmo registro no Histórico
					$falhou = ! $wpdb->insert( $t, $nova ) || $falhou;
				}
			}
		}
		$wpdb->query( $falhou ? 'ROLLBACK' : 'COMMIT' );
		return $falhou ? new WP_Error( 'banco', 'Não foi possível gravar agora. Nada foi mudado.' ) : true;
	}

	/** Confirma um previsto (conta fixa paga), podendo corrigir o valor. */
	public static function confirmar( $carteira_id, $id, $valor = null ) {
		global $wpdb;
		$dados = array( 'status' => 'confirmado', 'atualizado_em' => Carteiraok_Util::agora() );
		if ( null !== $valor && '' !== $valor ) {
			$c = abs( Carteiraok_Util::para_centavos( $valor ) );
			if ( $c > 0 ) {
				$dados['valor_centavos'] = $c;
			}
		}
		return (bool) $wpdb->update( self::t( 'lancamentos' ), $dados, array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
	}

	/**
	 * "Paguei a luz 180" / "recebi o salário": acha a conta PREVISTA que combina (mesmo tipo, mês da data, o anterior
	 * ou o seguinte). Combina se o nome tem palavra em comum, ou se é o mesmo grupo com valor até 20% diferente.
	 * Entre várias, fica a de mais pontos e, empatando, a de vencimento mais perto. Devolve a linha ou null.
	 */
	public static function previsto_parecido( $carteira_id, $tipo, $valor_centavos, $descricao, $grupo_id, $data ) {
		global $wpdb;
		$base = self::data_valida( $data ) ? $data : Carteiraok_Util::agora( 'Y-m-d' );
		$mes  = Carteiraok_Util::mes( $base );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'lancamentos' ) . " WHERE carteira_id = %d AND status = 'previsto' AND tipo = %s
			 AND competencia BETWEEN %s AND %s AND valor_centavos > 0",
			$carteira_id,
			$tipo,
			Carteiraok_Util::somar_meses( $mes, -1 ),
			Carteiraok_Util::somar_meses( $mes, 1 )
		) );
		$palavras = self::palavras( $descricao );
		$melhor   = null;
		$pontos   = 0;
		$dist     = PHP_INT_MAX;
		foreach ( $rows as $l ) {
			if ( $l->competencia > $mes && strtotime( $l->data ) - strtotime( $base ) > 10 * DAY_IN_SECONDS ) {
				continue; // a do mês que vem só se já está vencendo (senão "paguei a luz" duas vezes pagaria a próxima)
			}
			$nome  = (bool) array_intersect( $palavras, self::palavras( $l->descricao ) );
			$grupo = $grupo_id && (int) $l->grupo_id === (int) $grupo_id;
			$dif   = abs( (int) $l->valor_centavos - (int) $valor_centavos ) / max( 1, (int) $l->valor_centavos );
			if ( ! $nome && ! ( $grupo && $dif <= 0.2 ) ) {
				continue;
			}
			$p = ( $nome ? 3 : 0 ) + ( $grupo ? 3 : 0 ) + ( $dif < 0.005 ? 3 : ( $dif <= 0.2 ? 2 : ( $dif <= 0.5 ? 1 : 0 ) ) );
			$d = abs( strtotime( $l->data ) - strtotime( $base ) );
			if ( $p > $pontos || ( $p === $pontos && $d < $dist ) ) {
				$melhor = $l;
				$pontos = $p;
				$dist   = $d;
			}
		}
		return $melhor;
	}

	/** Palavras que dizem algo ("Conta de luz" → ["luz"]), sem acento. */
	private static function palavras( $texto ) {
		$vazias = array( 'paguei', 'pago', 'paga', 'pagamento', 'quitei', 'recebi', 'caiu', 'conta', 'contas', 'boleto', 'fatura', 'mes', 'para', 'pra', 'com', 'dos', 'das', 'que', 'reais', 'real' );
		$p      = preg_split( '/[^a-z0-9]+/', remove_accents( mb_strtolower( (string) $texto ) ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_diff( array_filter( $p, function ( $w ) {
			return strlen( $w ) >= 3 && ! ctype_digit( $w );
		} ), $vazias ) );
	}

	/**
	 * Marca uma conta prevista como paga/recebida, com o valor, o meio e a data informados.
	 * Devolve o estado anterior (para o Desfazer) ou WP_Error se ela não está mais prevista.
	 */
	public static function pagar_previsto( $carteira_id, $id, $valor_centavos, $meio_id, $data ) {
		global $wpdb;
		$l = self::um( $carteira_id, $id );
		if ( ! $l || 'previsto' !== $l->status ) {
			return new WP_Error( 'pago', 'Essa conta já estava marcada como paga.' );
		}
		$antes   = array(
			'status'         => $l->status,
			'valor_centavos' => (int) $l->valor_centavos,
			'meio_id'        => $l->meio_id ? (int) $l->meio_id : null,
			'data'           => $l->data,
			'competencia'    => $l->competencia,
			'origem'         => $l->origem,
		);
		$meio_id = Carteiraok_Carteira::da_carteira( 'meios', $meio_id, $carteira_id );
		$meio    = $meio_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'meios' ) . ' WHERE id = %d', $meio_id ) ) : null;
		$data    = self::data_valida( $data ) ? $data : $l->data;
		if ( $l->recorrente_id ) {
			$comp = $l->competencia; // conta fixa continua no mês dela, mesmo paga antes ou depois
		} elseif ( $meio && 'cartao' === $meio->tipo && $meio->dia_fechamento && $meio->dia_vencimento ) {
			$comp = Carteiraok_Util::mes_fatura( $data, $meio->dia_fechamento, $meio->dia_vencimento );
		} else {
			$comp = Carteiraok_Util::mes( $data );
		}
		$valor = (int) $valor_centavos > 0 ? abs( (int) $valor_centavos ) : (int) $l->valor_centavos;
		$novo  = array(
			'status'         => 'confirmado',
			'valor_centavos' => $valor,
			'meio_id'        => $meio_id,
			'data'           => $data,
			'competencia'    => $comp,
			'atualizado_em'  => Carteiraok_Util::agora(),
		);
		if ( $valor !== (int) $l->valor_centavos && self::percentual_da_fixa( $carteira_id, $l ) > 0 ) {
			$novo['origem'] = 'manual'; // dízimo pago com outro valor: para de acompanhar as entradas
		}
		$wpdb->update( self::t( 'lancamentos' ), $novo, array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
		return $antes;
	}

	/** Desfaz o pagar_previsto: volta a linha ao estado guardado. */
	public static function voltar( $carteira_id, $id, array $antes ) {
		global $wpdb;
		$ok = array_intersect_key( $antes, array_flip( array( 'status', 'valor_centavos', 'meio_id', 'data', 'competencia', 'origem' ) ) );
		if ( ! $ok ) {
			return false;
		}
		$ok['atualizado_em'] = Carteiraok_Util::agora();
		return (bool) $wpdb->update( self::t( 'lancamentos' ), $ok, array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
	}

	/* ---------------- Contas fixas ---------------- */

	public static function salvar_fixa( $carteira_id, array $d, $id = 0 ) {
		global $wpdb;
		$valor = abs( Carteiraok_Util::para_centavos( $d['valor'] ?? '' ) );
		$desc  = mb_substr( sanitize_text_field( $d['descricao'] ?? '' ), 0, 120 );
		if ( '' === $desc ) {
			return new WP_Error( 'descricao', 'Dê um nome (ex.: Salário, Energia).' );
		}
		$tipo = in_array( $d['tipo'] ?? '', self::TIPOS, true ) ? $d['tipo'] : 'saida';
		// Dízimo e parecidos: a conta é um % de tudo que entrou no mês (só saída e investimento).
		$pct = null;
		if ( 'percentual' === ( $d['modo'] ?? '' ) && 'entrada' !== $tipo ) {
			$pct = (float) str_replace( ',', '.', preg_replace( '/[^0-9,.]/', '', (string) ( $d['percentual'] ?? '' ) ) );
			if ( $pct <= 0 || $pct > 100 ) {
				return new WP_Error( 'percentual', 'Informe o % das entradas (ex.: 10 para o dízimo).' );
			}
			$pct   = round( $pct, 2 );
			$valor = 0;
		}
		$linha = array(
			'carteira_id'    => (int) $carteira_id,
			'descricao'      => $desc,
			'tipo'           => $tipo,
			'valor_centavos' => $valor,
			'percentual'     => $pct,
			'valor_variavel' => ! empty( $d['valor_variavel'] ) ? 1 : 0,
			'dia'            => max( 1, min( 31, (int) ( $d['dia'] ?? 10 ) ) ),
			'frequencia'     => isset( self::FREQUENCIAS[ $d['frequencia'] ?? '' ] ) || in_array( $d['frequencia'] ?? '', array( 'semanal', 'diaria', 'custom' ), true ) ? $d['frequencia'] : 'mensal',
			'intervalo_unid' => null,
			'intervalo_qtd'  => null,
			'automatico'     => ! empty( $d['automatico'] ) ? 1 : 0,
			'grupo_id'       => Carteiraok_Carteira::da_carteira( 'grupos', $d['grupo_id'] ?? 0, $carteira_id ),
			'titular_id'     => Carteiraok_Carteira::da_carteira( 'titulares', $d['titular_id'] ?? 0, $carteira_id ),
			'meio_id'        => Carteiraok_Carteira::da_carteira( 'meios', $d['meio_id'] ?? 0, $carteira_id ),
			'inicio'         => Carteiraok_Util::mes( ! empty( $d['inicio'] ) ? $d['inicio'] . '-01' : Carteiraok_Util::agora( 'Y-m-01' ) ),
			'fim'            => null,
			'ativo'          => 1,
		);
		if ( 'custom' === $linha['frequencia'] ) {
			$bruto = (object) array( 'frequencia' => 'custom', 'intervalo_unid' => $d['rep_unid'] ?? ( $d['intervalo_unid'] ?? 'mes' ), 'intervalo_qtd' => $d['rep_qtd'] ?? ( $d['intervalo_qtd'] ?? 1 ) );
			list( $linha['intervalo_unid'], $linha['intervalo_qtd'] ) = self::intervalo_da_fixa( $bruto );
		}
		$passo_m = self::passo_meses( $linha );
		$passo_d = self::passo_dias( $linha );
		if ( $passo_d && null !== $pct ) {
			return new WP_Error( 'percentual', 'Conta em % das entradas só funciona repetindo por mês ou ano. Escolha outra repetição ou informe o valor em reais.' );
		}
		$fim_txt = trim( (string) ( $d['fim'] ?? '' ) );
		if ( '' !== $fim_txt ) {
			$fim = $passo_d ? self::fim_em_dias( $fim_txt, $linha, $passo_d ) : Carteiraok_Util::fim_da_fixa( $fim_txt, $linha['inicio'], $passo_m );
			if ( ! $fim ) {
				return new WP_Error( 'fim', 'Não entendi o "Até". Digite o mês da última parcela (ex.: 2030-12) ou quantas parcelas são (ex.: 60 ou 60 meses).' );
			}
			if ( $fim < $linha['inicio'] ) {
				return new WP_Error( 'fim', 'O mês do "Até" é antes do primeiro mês. Confira as datas.' );
			}
			$linha['fim'] = $fim;
		}
		if ( $id ) {
			$id = (int) Carteiraok_Carteira::da_carteira( 'recorrentes', $id, $carteira_id );
			if ( ! $id ) {
				return new WP_Error( 'id', 'Conta não encontrada.' );
			}
			$linha['gerado_ate'] = null;
			$wpdb->update( self::t( 'recorrentes' ), $linha, array( 'id' => $id ) );
			self::apagar_previstos_futuros( $carteira_id, $id );
		} else {
			$wpdb->insert( self::t( 'recorrentes' ), $linha );
			$id = (int) $wpdb->insert_id;
		}
		self::gerar_fixas( $carteira_id );
		return $id;
	}

	/**
	 * "Até" de uma fixa que anda por dias ou semanas: data exata AAAA-MM-DD, mês (vale até o último dia dele),
	 * ou quantas parcelas são (conta a partir da primeira data). Devolve 'Y-m-d' ou null.
	 */
	private static function fim_em_dias( $texto, array $linha, $passo_dias ) {
		$t   = trim( mb_strtolower( (string) $texto ) );
		$ini = self::primeira_data( $linha['inicio'], $linha['dia'] );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $t ) && self::data_valida( $t ) ) {
			return $t;
		}
		if ( preg_match( '/^(\d{1,3})\s*(parcelas?|vezes|x)?$/u', $t, $m ) ) {
			return (int) $m[1] >= 1 ? self::mais_dias( $ini, ( (int) $m[1] - 1 ) * $passo_dias ) : null;
		}
		$mes = Carteiraok_Util::fim_da_fixa( $t, $linha['inicio'], 1 );
		return $mes ? gmdate( 'Y-m-t', strtotime( $mes . ' 12:00:00' ) ) : null;
	}

	/**
	 * Lançar com "Repete": cria a fixa (dia e primeiro mês = a data informada) e grava este mês
	 * como o primeiro dela, já confirmado se a data já chegou. Devolve o id da fixa.
	 */
	public static function lancar_repetindo( $carteira_id, array $p, $uid ) {
		global $wpdb;
		if ( (int) ( $p['parcelas'] ?? 1 ) > 1 ) {
			return new WP_Error( 'parcelas', 'Compra parcelada não repete. Escolha parcelas ou "Repete", não os dois.' );
		}
		$data = self::data_valida( $p['data'] ?? '' ) ? $p['data'] : Carteiraok_Util::agora( 'Y-m-d' );
		if ( abs( Carteiraok_Util::para_centavos( $p['valor'] ?? '' ) ) <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor.' );
		}
		$desc = trim( (string) ( $p['descricao'] ?? '' ) );
		$id   = self::salvar_fixa( $carteira_id, array(
			'tipo'       => $p['tipo'] ?? 'saida',
			'descricao'  => '' !== $desc ? $desc : 'Conta fixa',
			'valor'      => $p['valor'] ?? '',
			'dia'        => (int) substr( $data, 8, 2 ),
			'frequencia' => $p['frequencia'] ?? 'mensal',
			'rep_qtd'    => $p['rep_qtd'] ?? 1,
			'rep_unid'   => $p['rep_unid'] ?? 'mes',
			'automatico' => $p['automatico'] ?? 0,
			'grupo_id'   => $p['grupo_id'] ?? 0,
			'titular_id' => $p['titular_id'] ?? 0,
			'meio_id'    => $p['meio_id'] ?? 0,
			'inicio'     => substr( $data, 0, 7 ),
			'fim'        => $p['fim'] ?? '',
		) );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$mes   = Carteiraok_Util::mes( $data );
		$fixa  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'recorrentes' ) . ' WHERE id = %d', $id ) );
		if ( $fixa && self::passo_dias( $fixa ) ) {
			// Por dias ou semanas várias caem no mesmo mês: a do dia lançado é a da data exata.
			$linha = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND recorrente_id = %d AND data = %s', $carteira_id, $id, $data ) );
		} else {
			$linha = $wpdb->get_row( $wpdb->prepare( 'SELECT id FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND recorrente_id = %d AND competencia = %s', $carteira_id, $id, $mes ) );
		}
		$extra = array(
			'data'          => $data,
			'origem'        => 'manual',
			'lancado_por'   => $uid ? (int) $uid : null,
			'reembolsavel'  => ! empty( $p['reembolsavel'] ) ? 1 : 0,
			'atualizado_em' => Carteiraok_Util::agora(),
		);
		if ( $data <= Carteiraok_Util::agora( 'Y-m-d' ) ) {
			$extra['status'] = 'confirmado'; // está lançando agora: este já aconteceu
		}
		if ( $linha ) {
			$wpdb->update( self::t( 'lancamentos' ), $extra, array( 'id' => (int) $linha->id ) );
		} else {
			// Data antiga demais para a fixa gerar (mais de 3 meses): grava este avulso, ligado à fixa.
			self::gravar( $carteira_id, array(
				'tipo'          => $p['tipo'] ?? 'saida',
				'valor'         => $p['valor'] ?? '',
				'descricao'     => $desc,
				'data'          => $data,
				'grupo_id'      => $p['grupo_id'] ?? 0,
				'titular_id'    => $p['titular_id'] ?? 0,
				'meio_id'       => $p['meio_id'] ?? 0,
				'reembolsavel'  => ! empty( $p['reembolsavel'] ),
				'recorrente_id' => $id,
				'origem'        => 'manual',
			), $uid );
		}
		return $id;
	}

	/**
	 * Mudou o valor de um mês de uma fixa "deste mês em diante": grava o valor novo na fixa
	 * e nos meses seguintes ainda previstos (os já confirmados não mudam).
	 */
	public static function valor_em_diante( $carteira_id, $lancamento_id, $valor ) {
		global $wpdb;
		$l = self::um( $carteira_id, $lancamento_id );
		$c = abs( Carteiraok_Util::para_centavos( $valor ) );
		if ( ! $l || ! $l->recorrente_id || $c <= 0 ) {
			return false;
		}
		$wpdb->update( self::t( 'recorrentes' ), array( 'valor_centavos' => $c ), array( 'id' => (int) $l->recorrente_id, 'carteira_id' => (int) $carteira_id ) );
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::t( 'lancamentos' ) . " SET valor_centavos = %d, atualizado_em = %s WHERE carteira_id = %d AND recorrente_id = %d AND status = 'previsto' AND competencia > %s",
			$c,
			Carteiraok_Util::agora(),
			$carteira_id,
			$l->recorrente_id,
			$l->competencia
		) );
		return true;
	}

	/** O lançamento veio de uma fixa que ainda está valendo? */
	public static function de_fixa_ativa( $carteira_id, $l ) {
		global $wpdb;
		return $l && $l->recorrente_id && (int) $wpdb->get_var( $wpdb->prepare( 'SELECT ativo FROM ' . self::t( 'recorrentes' ) . ' WHERE id = %d AND carteira_id = %d', $l->recorrente_id, $carteira_id ) );
	}

	/**
	 * Editar de uma fixa "deste mês em diante": leva nome, grupo, de quem é e meio (e o valor, se a fixa
	 * não é em %) para a fixa e para os meses seguintes. Nome, grupo e de quem é mudam em todos os meses
	 * seguintes (é só a etiqueta); meio e valor só nos ainda previstos. Chamar depois de editar() deste mês.
	 */
	public static function em_diante( $carteira_id, $lancamento_id ) {
		global $wpdb;
		$l = self::um( $carteira_id, $lancamento_id );
		if ( ! $l || ! self::de_fixa_ativa( $carteira_id, $l ) ) {
			return false;
		}
		$pct      = self::percentual_da_fixa( $carteira_id, $l ) > 0;
		$etiqueta = array(
			'descricao'  => $l->descricao,
			'grupo_id'   => $l->grupo_id,
			'titular_id' => $l->titular_id,
		);
		$fixa = $etiqueta + array( 'meio_id' => $l->meio_id );
		if ( ! $pct ) {
			$fixa['valor_centavos'] = (int) $l->valor_centavos;
		}
		$fixa['descricao'] = mb_substr( (string) $fixa['descricao'], 0, 120 );
		$wpdb->update( self::t( 'recorrentes' ), $fixa, array( 'id' => (int) $l->recorrente_id, 'carteira_id' => (int) $carteira_id ) );
		$onde = array( 'carteira_id' => (int) $carteira_id, 'recorrente_id' => (int) $l->recorrente_id );
		$depois = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, status FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND recorrente_id = %d AND competencia > %s',
			$carteira_id, $l->recorrente_id, $l->competencia
		) );
		$agora = Carteiraok_Util::agora();
		foreach ( $depois as $d ) {
			$dados = $etiqueta + array( 'atualizado_em' => $agora );
			if ( 'previsto' === $d->status ) {
				$dados['meio_id'] = $l->meio_id;
				if ( ! $pct ) {
					$dados['valor_centavos'] = (int) $l->valor_centavos;
				}
			}
			$wpdb->update( self::t( 'lancamentos' ), $dados, array( 'id' => (int) $d->id ) + $onde );
		}
		return true;
	}

	public static function desligar_fixa( $carteira_id, $id ) {
		global $wpdb;
		$wpdb->update( self::t( 'recorrentes' ), array( 'ativo' => 0 ), array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
		self::apagar_previstos_futuros( $carteira_id, $id );
	}

	/** Apaga os previstos ainda não confirmados de uma conta fixa, do mês atual em diante. */
	private static function apagar_previstos_futuros( $carteira_id, $recorrente_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'DELETE FROM ' . self::t( 'lancamentos' ) . " WHERE carteira_id = %d AND recorrente_id = %d AND status = 'previsto' AND competencia >= %s",
			$carteira_id,
			$recorrente_id,
			Carteiraok_Util::agora( 'Y-m-01' )
		) );
	}

	public static function fixas( $carteira_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t( 'recorrentes' ) . ' WHERE carteira_id = %d AND ativo = 1 ORDER BY dia, descricao',
			$carteira_id
		) );
	}

	/** Gera os previstos das fixas até MESES_A_FRENTE meses adiante (ou até $ate, o mês aberto na tela). Barato: só gera o que falta. */
	public static function gerar_fixas( $carteira_id, $ate = null ) {
		global $wpdb;
		$limite = Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), self::MESES_A_FRENTE );
		// Mês ou ano mais à frente aberto na tela: gera até lá, para a fixa aparecer sem buraco (até 10 anos).
		if ( $ate && preg_match( '/^\d{4}-\d{2}-01$/', $ate ) && $ate > $limite ) {
			$limite = min( $ate, Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), 120 ) );
		}
		foreach ( self::fixas( $carteira_id ) as $f ) {
			if ( (float) $f->percentual > 0 ) {
				continue; // calculada sobre as entradas: ver recalcular_percentuais()
			}
			$passo = self::passo_meses( $f );
			if ( null === $passo ) {
				self::gerar_por_data( $carteira_id, $f, $limite );
				continue;
			}
			$mes = $f->gerado_ate ? Carteiraok_Util::somar_meses( $f->gerado_ate, 1 ) : $f->inicio;
			// Nunca gera mais de 3 meses para trás (conta cadastrada com início antigo).
			$min = Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), -3 );
			if ( $mes < $min ) {
				$mes = $min;
			}
			$ultimo = null;
			while ( $mes <= $limite && ( ! $f->fim || $mes <= $f->fim ) ) {
				if ( $passo > 1 && 0 !== self::meses_entre( $f->inicio, $mes ) % $passo ) {
					$ultimo = $mes;
					$mes    = Carteiraok_Util::somar_meses( $mes, 1 );
					continue;
				}
				$ja = (int) $wpdb->get_var( $wpdb->prepare(
					'SELECT COUNT(*) FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND recorrente_id = %d AND competencia = %s',
					$carteira_id, $f->id, $mes
				) );
				if ( ! $ja && (int) $f->valor_centavos > 0 ) { // sem valor estimado, não há o que prever
					$dias = (int) gmdate( 't', strtotime( $mes ) );
					$data = substr( $mes, 0, 8 ) . str_pad( (string) min( (int) $f->dia, $dias ), 2, '0', STR_PAD_LEFT );
					self::gravar( $carteira_id, array(
						'tipo'              => $f->tipo,
						'data'              => $data,
						'competencia'       => $mes,
						'valor'             => (int) $f->valor_centavos,
						'valor_em_centavos' => true,
						'descricao'         => $f->descricao,
						'grupo_id'          => $f->grupo_id,
						'titular_id'        => $f->titular_id,
						'meio_id'           => $f->meio_id,
						'recorrente_id'     => $f->id,
						'origem'            => 'fixa',
						// Automática: o que já chegou no dia entra confirmado; o futuro fica previsto até o dia.
						'status'            => ! empty( $f->automatico ) && $data <= Carteiraok_Util::agora( 'Y-m-d' ) ? 'confirmado' : 'previsto',
					) );
				}
				$ultimo = $mes;
				$mes    = Carteiraok_Util::somar_meses( $mes, 1 );
			}
			if ( $ultimo ) {
				$wpdb->update( self::t( 'recorrentes' ), array( 'gerado_ate' => $ultimo ), array( 'id' => (int) $f->id ) );
			}
		}
		self::recalcular_percentuais( $carteira_id, $limite );
		self::confirmar_automaticas( $carteira_id );
	}

	/**
	 * Fixa por dias ou semanas (todo dia, toda semana, a cada 15 dias...): gera uma linha por data, do último ponto
	 * gerado (gerado_ate) até 12 meses adiante, sem passar de 3 meses para trás nem do "Até".
	 */
	private static function gerar_por_data( $carteira_id, $f, $limite ) {
		global $wpdb;
		$pd    = self::passo_dias( $f );
		$min   = Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), -3 );
		$topo  = min( $limite, Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), 12 ) );
		$teto  = gmdate( 'Y-m-t', strtotime( $topo . ' 12:00:00' ) );
		if ( $f->fim && $f->fim < $teto ) {
			$teto = $f->fim;
		}
		$prox = $f->gerado_ate ? self::mais_dias( $f->gerado_ate, $pd ) : self::primeira_data( $f->inicio, $f->dia );
		if ( $prox < $min ) {
			$dias = (int) floor( ( strtotime( $min . ' 12:00:00' ) - strtotime( $prox . ' 12:00:00' ) ) / 86400 );
			$prox = self::mais_dias( $prox, (int) ceil( $dias / $pd ) * $pd );
		}
		$ultimo = null;
		for ( $n = 0; $prox <= $teto && $n < 800; $n++ ) {
			if ( (int) $f->valor_centavos > 0 ) {
				self::gravar( $carteira_id, array(
					'tipo'              => $f->tipo,
					'data'              => $prox,
					'valor'             => (int) $f->valor_centavos,
					'valor_em_centavos' => true,
					'descricao'         => $f->descricao,
					'grupo_id'          => $f->grupo_id,
					'titular_id'        => $f->titular_id,
					'meio_id'           => $f->meio_id,
					'recorrente_id'     => $f->id,
					'origem'            => 'fixa',
					'status'            => ! empty( $f->automatico ) && $prox <= Carteiraok_Util::agora( 'Y-m-d' ) ? 'confirmado' : 'previsto',
				) );
			}
			$ultimo = $prox;
			$prox   = self::mais_dias( $prox, $pd );
		}
		if ( $ultimo ) {
			$wpdb->update( self::t( 'recorrentes' ), array( 'gerado_ate' => $ultimo ), array( 'id' => (int) $f->id ) );
		}
	}

	/**
	 * Fixas em % das entradas (dízimo): em cada mês, valor = % de todas as entradas daquele mês
	 * (recebidas e previstas). Enquanto o mês está previsto, acompanha as entradas: cria quando
	 * aparece entrada, muda quando ela muda e some se não sobrar entrada. Pago (confirmado) ou
	 * valor mudado à mão (origem 'manual') não mexe mais.
	 */
	public static function recalcular_percentuais( $carteira_id, $limite ) {
		global $wpdb;
		$min = Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), -3 );
		foreach ( self::fixas( $carteira_id ) as $f ) {
			$pct = (float) $f->percentual;
			if ( $pct <= 0 ) {
				continue;
			}
			$de  = max( $f->inicio, $min );
			$ate = $f->fim ? min( $f->fim, $limite ) : $limite;
			if ( $de > $ate ) {
				continue;
			}
			$entradas = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT competencia, SUM(valor_centavos) AS total FROM ' . self::t( 'lancamentos' ) . " WHERE carteira_id = %d AND tipo = 'entrada' AND emprestimo_id IS NULL AND competencia BETWEEN %s AND %s GROUP BY competencia",
				$carteira_id, $de, $ate
			) ) as $e ) {
				$entradas[ $e->competencia ] = (int) $e->total;
			}
			$tem = array();
			foreach ( (array) $wpdb->get_results( $wpdb->prepare(
				'SELECT id, competencia, status, origem, valor_centavos FROM ' . self::t( 'lancamentos' ) . ' WHERE carteira_id = %d AND recorrente_id = %d AND competencia BETWEEN %s AND %s',
				$carteira_id, $f->id, $de, $ate
			) ) as $l ) {
				$tem[ $l->competencia ] = $l;
			}
			$passo = self::passo_meses( $f ) ?? 1;
			for ( $mes = $de; $mes <= $ate; $mes = Carteiraok_Util::somar_meses( $mes, 1 ) ) {
				if ( $passo > 1 && 0 !== self::meses_entre( $f->inicio, $mes ) % $passo ) {
					continue;
				}
				$v = (int) round( ( $entradas[ $mes ] ?? 0 ) * $pct / 100 );
				$l = $tem[ $mes ] ?? null;
				if ( $l ) {
					if ( 'previsto' !== $l->status || 'fixa' !== $l->origem ) {
						continue;
					}
					if ( $v <= 0 ) {
						$wpdb->delete( self::t( 'lancamentos' ), array( 'id' => (int) $l->id, 'carteira_id' => (int) $carteira_id ) );
					} elseif ( $v !== (int) $l->valor_centavos ) {
						$wpdb->update( self::t( 'lancamentos' ), array( 'valor_centavos' => $v, 'atualizado_em' => Carteiraok_Util::agora() ), array( 'id' => (int) $l->id ) );
					}
					continue;
				}
				if ( $v <= 0 ) {
					continue;
				}
				$dias = (int) gmdate( 't', strtotime( $mes ) );
				$data = substr( $mes, 0, 8 ) . str_pad( (string) min( (int) $f->dia, $dias ), 2, '0', STR_PAD_LEFT );
				self::gravar( $carteira_id, array(
					'tipo'              => $f->tipo,
					'data'              => $data,
					'competencia'       => $mes,
					'valor'             => $v,
					'valor_em_centavos' => true,
					'descricao'         => $f->descricao,
					'grupo_id'          => $f->grupo_id,
					'titular_id'        => $f->titular_id,
					'meio_id'           => $f->meio_id,
					'recorrente_id'     => $f->id,
					'origem'            => 'fixa',
					'status'            => ! empty( $f->automatico ) && $data <= Carteiraok_Util::agora( 'Y-m-d' ) ? 'confirmado' : 'previsto',
				) );
			}
		}
	}

	/** % da fixa de um lançamento (0 se não for fixa em %). */
	public static function percentual_da_fixa( $carteira_id, $l ) {
		global $wpdb;
		if ( ! $l || ! $l->recorrente_id ) {
			return 0.0;
		}
		return (float) $wpdb->get_var( $wpdb->prepare( 'SELECT percentual FROM ' . self::t( 'recorrentes' ) . ' WHERE id = %d AND carteira_id = %d', $l->recorrente_id, $carteira_id ) );
	}

	/**
	 * Só o valor de um lançamento (aba Ano). Numa fixa em %, valor mudado à mão para de acompanhar as entradas.
	 */
	public static function mudar_valor( $carteira_id, $id, $valor ) {
		global $wpdb;
		$l = self::um( $carteira_id, $id );
		$c = abs( Carteiraok_Util::para_centavos( $valor ) );
		if ( ! $l ) {
			return new WP_Error( 'id', 'Lançamento não encontrado.' );
		}
		if ( $c <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor. Para tirar, use Apagar.' );
		}
		if ( (int) $l->valor_centavos < 0 ) {
			$c = -$c; // estorno continua estorno
		}
		if ( $c === (int) $l->valor_centavos ) {
			return true;
		}
		$dados = array( 'valor_centavos' => $c, 'atualizado_em' => Carteiraok_Util::agora() );
		if ( self::percentual_da_fixa( $carteira_id, $l ) > 0 ) {
			$dados['origem'] = 'manual';
		}
		$wpdb->update( self::t( 'lancamentos' ), $dados, array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
		return true;
	}

	/** Fixas automáticas: confirma as previstas cujo dia já chegou (roda ao abrir o painel). */
	public static function confirmar_automaticas( $carteira_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::t( 'lancamentos' ) . ' l JOIN ' . self::t( 'recorrentes' ) . " r ON r.id = l.recorrente_id
			 SET l.status = 'confirmado', l.atualizado_em = %s
			 WHERE l.carteira_id = %d AND l.status = 'previsto' AND r.automatico = 1 AND l.data <= %s",
			Carteiraok_Util::agora(),
			$carteira_id,
			Carteiraok_Util::agora( 'Y-m-d' )
		) );
	}

	/** Meses entre dois 'Y-m-d' (só ano e mês contam). */
	public static function meses_entre( $de, $ate ) {
		return ( (int) substr( $ate, 0, 4 ) - (int) substr( $de, 0, 4 ) ) * 12 + (int) substr( $ate, 5, 2 ) - (int) substr( $de, 5, 2 );
	}

	/* ---------------- Totais das telas ---------------- */

	/** Lançamentos de um mês (competência), com nomes de grupo, titular e meio. */
	public static function do_mes( $carteira_id, $mes ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*, g.nome AS grupo, gp.nome AS grupo_pai, t.nome AS titular, t.tipo AS titular_tipo, m.apelido AS meio, m.tipo AS meio_tipo, r.percentual AS fixa_pct
			 FROM ' . self::t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . self::t( 'recorrentes' ) . ' r ON r.id = l.recorrente_id
			 LEFT JOIN ' . self::t( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . self::t( 'grupos' ) . ' gp ON gp.id = g.pai_id
			 LEFT JOIN ' . self::t( 'titulares' ) . ' t ON t.id = l.titular_id
			 LEFT JOIN ' . self::t( 'meios' ) . ' m ON m.id = l.meio_id
			 WHERE l.carteira_id = %d AND l.competencia = %s
			 ORDER BY l.data DESC, l.id DESC',
			$carteira_id,
			$mes
		) );
	}

	/**
	 * Resumo do mês: entradas, saídas, investimentos, sobra, quanto ainda está previsto,
	 * gastos por grupo (pai) e por titular.
	 */
	public static function resumo_mes( $carteira_id, $mes ) {
		$r = array(
			'entrada' => 0, 'saida' => 0, 'investimento' => 0,
			'previsto_saida' => 0, 'previsto_entrada' => 0,
			'por_grupo' => array(), 'por_titular' => array(), 'a_receber' => array(),
		);
		foreach ( self::do_mes( $carteira_id, $mes ) as $l ) {
			$v = (int) $l->valor_centavos;
			$r[ $l->tipo ] += $v;
			if ( 'previsto' === $l->status ) {
				$r[ 'entrada' === $l->tipo ? 'previsto_entrada' : 'previsto_saida' ] += $v;
			}
			if ( 'saida' === $l->tipo ) {
				$g = $l->grupo_pai ? $l->grupo_pai : ( $l->grupo ? $l->grupo : 'Sem grupo' );
				$r['por_grupo'][ $g ] = ( $r['por_grupo'][ $g ] ?? 0 ) + $v;
				$t = $l->titular ? $l->titular : 'Sem titular';
				$r['por_titular'][ $t ] = ( $r['por_titular'][ $t ] ?? 0 ) + $v;
				if ( $l->reembolsavel ) {
					$r['a_receber'][ $t ] = ( $r['a_receber'][ $t ] ?? 0 ) + $v;
				}
			}
		}
		arsort( $r['por_grupo'] );
		arsort( $r['por_titular'] );
		$r['sobra'] = $r['entrada'] - $r['saida'];
		$r['sobra_pos_invest'] = $r['sobra'] - $r['investimento'];
		return $r;
	}

	/**
	 * Grade do ano, como a aba "Lançar" da planilha: linhas = grupos e subgrupos, colunas = 12 meses.
	 * Devolve [ 'meses' => [...], 'linhas' => [ tipo => [ grupo_id => [ 'nome', 'meses' => [mes => centavos], 'filhos' => [...] ] ] ],
	 *           'totais' => [ tipo => [ mes => centavos ] ] ].
	 */
	/** $meses (opcional): lista de meses AAAA-MM-01 em ordem (ex.: mês passado + atual + 11); sem ela, jan a dez de $ano. */
	public static function grade_ano( $carteira_id, $ano, $meses = null ) {
		global $wpdb;
		$ano = (int) $ano;
		if ( ! $meses ) {
			$meses = array();
			for ( $m = 1; $m <= 12; $m++ ) {
				$meses[] = sprintf( '%04d-%02d-01', $ano, $m );
			}
		}
		$meses = array_values( $meses );
		$ult   = count( $meses ) - 1;
		$somas = $wpdb->get_results( $wpdb->prepare(
			'SELECT tipo, grupo_id, competencia, SUM(valor_centavos) AS total FROM ' . self::t( 'lancamentos' ) . '
			 WHERE carteira_id = %d AND competencia BETWEEN %s AND %s GROUP BY tipo, grupo_id, competencia',
			$carteira_id,
			$meses[0],
			$meses[ $ult ]
		) );
		$vazio  = array_fill_keys( $meses, 0 );
		$linhas = array();
		$filho_de = array();
		foreach ( self::TIPOS as $tipo ) {
			$linhas[ $tipo ] = array();
			foreach ( Carteiraok_Carteira::grupos( $carteira_id, $tipo, false ) as $g ) {
				$linhas[ $tipo ][ $g->id ] = array( 'nome' => $g->nome, 'meses' => $vazio, 'filhos' => array() );
				foreach ( $g->filhos as $f ) {
					$linhas[ $tipo ][ $g->id ]['filhos'][ $f->id ] = array( 'nome' => $f->nome, 'meses' => $vazio );
					$filho_de[ $f->id ] = $g->id;
				}
			}
			$linhas[ $tipo ][0] = array( 'nome' => 'Sem grupo', 'meses' => $vazio, 'filhos' => array() );
		}
		$totais = array_fill_keys( self::TIPOS, $vazio );
		foreach ( $somas as $s ) {
			$tipo = $s->tipo;
			if ( ! isset( $linhas[ $tipo ] ) ) {
				continue;
			}
			$gid = (int) $s->grupo_id;
			$v   = (int) $s->total;
			if ( isset( $filho_de[ $gid ] ) && isset( $linhas[ $tipo ][ $filho_de[ $gid ] ] ) ) {
				$pai = $filho_de[ $gid ];
				$linhas[ $tipo ][ $pai ]['filhos'][ $gid ]['meses'][ $s->competencia ] += $v;
				$linhas[ $tipo ][ $pai ]['meses'][ $s->competencia ] += $v;
			} elseif ( isset( $linhas[ $tipo ][ $gid ] ) ) {
				$linhas[ $tipo ][ $gid ]['meses'][ $s->competencia ] += $v;
			} else {
				$linhas[ $tipo ][0]['meses'][ $s->competencia ] += $v;
			}
			$totais[ $tipo ][ $s->competencia ] += $v;
		}
		// Esconde grupos sem nenhum valor no ano (a grade fica curta como a planilha).
		foreach ( $linhas as $tipo => $gs ) {
			foreach ( $gs as $id => $g ) {
				if ( ! array_sum( $g['meses'] ) ) {
					unset( $linhas[ $tipo ][ $id ] );
					continue;
				}
				foreach ( $g['filhos'] as $fid => $f ) {
					if ( ! array_sum( $f['meses'] ) ) {
						unset( $linhas[ $tipo ][ $id ]['filhos'][ $fid ] );
					}
				}
			}
		}
		// Lançamentos de cada célula (para tocar e mudar o valor ou apagar na própria grade).
		// Chave "tipo|grupo|mês"; quem está num subgrupo aparece também na linha do grupo pai.
		$itens = array();
		$todos = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.id, l.tipo, l.grupo_id, l.competencia, l.data, l.descricao, l.valor_centavos, l.status, l.compra_id, l.parcela, l.parcelas, l.recorrente_id, l.origem, r.ativo AS fixa_ativa, r.percentual AS fixa_pct
			 FROM ' . self::t( 'lancamentos' ) . ' l LEFT JOIN ' . self::t( 'recorrentes' ) . ' r ON r.id = l.recorrente_id
			 WHERE l.carteira_id = %d AND l.competencia BETWEEN %s AND %s ORDER BY l.data, l.id',
			$carteira_id,
			$meses[0],
			$meses[ $ult ]
		) );
		foreach ( $todos as $l ) {
			$gid = (int) $l->grupo_id;
			$chaves = array();
			if ( isset( $filho_de[ $gid ] ) && isset( $linhas[ $l->tipo ][ $filho_de[ $gid ] ] ) ) {
				$chaves[] = $l->tipo . '|' . $filho_de[ $gid ] . '|' . $l->competencia;
				$chaves[] = $l->tipo . '|' . $gid . '|' . $l->competencia;
			} elseif ( isset( $linhas[ $l->tipo ][ $gid ] ) ) {
				$chaves[] = $l->tipo . '|' . $gid . '|' . $l->competencia;
			} else {
				$chaves[] = $l->tipo . '|0|' . $l->competencia;
			}
			foreach ( $chaves as $k ) {
				$itens[ $k ][] = $l;
			}
		}
		return array( 'meses' => $meses, 'linhas' => $linhas, 'totais' => $totais, 'itens' => $itens );
	}

	/**
	 * Lançamentos de um tipo num conjunto de meses, em linhas para Ano e Mês.
	 * Saídas: cada CARTÃO é uma linha (abre nos grupos); o resto (banco, Pix, dinheiro, sem meio) vai por GRUPO
	 * (abre nos subgrupos), porque o dono controla pela natureza, não pelo banco. Entradas: uma linha por banco.
	 * Também devolve o que vai voltar ("vou receber de volta") por pessoa/empresa.
	 * Chaves (linhas e janela da aba Ano): "m<cartão>", "m<cartão>g<grupo>", "g<grupo>", "g<grupo>s<subgrupo>";
	 * itens em "<tipo>|<chave>|mês", e "receber|t<titular>|mês" / "receber|todos|mês". 0 = sem grupo / sem meio.
	 * Cada linha: [ meio (obj|null), nome, gid, meses, filhos => [ chave => [ nome, gid, meses ] ] ].
	 */
	public static function saidas_por_meio( $carteira_id, array $meses, $tipo = 'saida' ) {
		global $wpdb;
		$tipo  = in_array( $tipo, self::TIPOS, true ) ? $tipo : 'saida';
		$vazio = array_fill_keys( $meses, 0 );
		$ls    = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.id, l.tipo, l.grupo_id, l.meio_id, l.titular_id, l.reembolsavel, l.competencia, l.data, l.descricao, l.valor_centavos, l.status, l.compra_id, l.parcela, l.parcelas, l.recorrente_id, l.origem,
			        r.ativo AS fixa_ativa, r.percentual AS fixa_pct, COALESCE(NULLIF(g.pai_id, 0), g.id, 0) AS grupo_pai_id, COALESCE(gp.nome, g.nome) AS grupo_pai, g.nome AS grupo_nome, t.nome AS titular
			 FROM ' . self::t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . self::t( 'recorrentes' ) . ' r ON r.id = l.recorrente_id
			 LEFT JOIN ' . self::t( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . self::t( 'grupos' ) . ' gp ON gp.id = g.pai_id
			 LEFT JOIN ' . self::t( 'titulares' ) . " t ON t.id = l.titular_id
			 WHERE l.carteira_id = %d AND l.tipo = %s AND l.competencia BETWEEN %s AND %s ORDER BY l.data, l.id",
			$carteira_id,
			$tipo,
			reset( $meses ),
			end( $meses )
		) );
		$meios = array();
		foreach ( Carteiraok_Carteira::meios( $carteira_id, false ) as $m ) {
			$meios[ (int) $m->id ] = $m;
		}
		$out     = array();
		$receber = array();
		$rec_tot = $vazio;
		$itens   = array();
		foreach ( $ls as $l ) {
			$mid  = (int) $l->meio_id && isset( $meios[ (int) $l->meio_id ] ) ? (int) $l->meio_id : 0;
			$meio = $mid ? $meios[ $mid ] : null;
			$gid  = (int) $l->grupo_pai_id;
			$gnom = $gid && $l->grupo_pai ? $l->grupo_pai : 'Sem grupo';
			$v    = (int) $l->valor_centavos;
			$c    = $l->competencia;
			if ( 'saida' === $tipo && ! ( $meio && 'cartao' === $meio->tipo ) ) {
				// Fora do cartão: linha do grupo, filho = subgrupo (ou o próprio grupo).
				$k   = 'g' . $gid;
				$sid = (int) $l->grupo_id ? (int) $l->grupo_id : 0;
				$fk  = $k . 's' . $sid;
				$lin = array( 'meio' => null, 'nome' => $gnom, 'gid' => $gid );
				$fil = array( 'nome' => $sid && $l->grupo_nome ? $l->grupo_nome : $gnom, 'gid' => $sid );
			} else {
				$k   = 'm' . $mid;
				$fk  = $k . 'g' . $gid;
				$lin = array( 'meio' => $meio, 'nome' => $meio ? $meio->apelido . ( $meio->final4 ? ' •' . $meio->final4 : '' ) : ( 'entrada' === $tipo ? 'Sem banco informado' : 'Sem cartão nem banco' ), 'gid' => 0 );
				$fil = array( 'nome' => $gnom, 'gid' => $gid );
			}
			if ( ! isset( $out[ $k ] ) ) {
				$out[ $k ] = $lin + array( 'meses' => $vazio, 'filhos' => array() );
			}
			if ( ! isset( $out[ $k ]['filhos'][ $fk ] ) ) {
				$out[ $k ]['filhos'][ $fk ] = $fil + array( 'meses' => $vazio );
			}
			$out[ $k ]['meses'][ $c ]                 += $v;
			$out[ $k ]['filhos'][ $fk ]['meses'][ $c ] += $v;
			$itens[ $tipo . '|' . $k . '|' . $c ][]  = $l;
			$itens[ $tipo . '|' . $fk . '|' . $c ][] = $l;
			if ( $l->reembolsavel && 'saida' === $tipo ) {
				$tid = (int) $l->titular_id;
				if ( ! isset( $receber[ $tid ] ) ) {
					$receber[ $tid ] = array( 'nome' => $l->titular ? $l->titular : 'Sem dono', 'meses' => $vazio );
				}
				$receber[ $tid ]['meses'][ $c ] += $v;
				$rec_tot[ $c ]                  += $v;
				$itens[ 'receber|t' . $tid . '|' . $c ][] = $l;
				$itens[ 'receber|todos|' . $c ][]         = $l;
			}
		}
		// Cartões (e bancos, nas entradas) primeiro, pelo nome; depois os grupos, do maior para o menor.
		uksort( $out, function ( $a, $b ) use ( $out ) {
			$ca = 'm' === $a[0];
			$cb = 'm' === $b[0];
			if ( $ca !== $cb ) {
				return $ca ? -1 : 1;
			}
			if ( $ca ) {
				if ( ! $out[ $a ]['meio'] || ! $out[ $b ]['meio'] ) {
					return $out[ $a ]['meio'] ? -1 : ( $out[ $b ]['meio'] ? 1 : 0 );
				}
				return strcasecmp( $out[ $a ]['nome'], $out[ $b ]['nome'] );
			}
			if ( 'g0' === $a || 'g0' === $b ) {
				return 'g0' === $a ? 1 : -1; // "Sem grupo" no fim
			}
			return array_sum( $out[ $b ]['meses'] ) - array_sum( $out[ $a ]['meses'] );
		} );
		foreach ( $out as $k => $o ) {
			uasort( $out[ $k ]['filhos'], function ( $a, $b ) {
				return array_sum( $b['meses'] ) - array_sum( $a['meses'] );
			} );
		}
		uasort( $receber, function ( $a, $b ) {
			return array_sum( $b['meses'] ) - array_sum( $a['meses'] );
		} );
		return array( 'meios' => $out, 'receber' => $receber, 'receber_total' => $rec_tot, 'itens' => $itens );
	}

	/**
	 * Para onde vai o dinheiro num período (aba "Para onde vai"): saídas e investimentos por grupo e subgrupo.
	 * Devolve [ tipo => [ 'total' => c, 'grupos' => [ gid => [ nome, total, filhos => [ gid => [ nome, total ] ] ] ] ] ].
	 */
	public static function destino( $carteira_id, $de, $ate ) {
		global $wpdb;
		$ls  = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.tipo, l.grupo_id, SUM(l.valor_centavos) AS total, g.nome, g.pai_id, gp.nome AS pai_nome
			 FROM ' . self::t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . self::t( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . self::t( 'grupos' ) . " gp ON gp.id = g.pai_id
			 WHERE l.carteira_id = %d AND l.tipo IN ('saida','investimento') AND l.competencia BETWEEN %s AND %s
			 GROUP BY l.tipo, l.grupo_id",
			$carteira_id,
			$de,
			$ate
		) );
		$out = array(
			'saida'        => array( 'total' => 0, 'grupos' => array() ),
			'investimento' => array( 'total' => 0, 'grupos' => array() ),
		);
		foreach ( $ls as $l ) {
			$v   = (int) $l->total;
			$pai = $l->pai_id ? (int) $l->pai_id : (int) $l->grupo_id;
			$nom = $l->pai_id ? (string) $l->pai_nome : ( $l->nome ? (string) $l->nome : 'Sem grupo' );
			if ( ! $l->nome ) {
				$pai = 0;
				$nom = 'Sem grupo';
			}
			$t = &$out[ $l->tipo ];
			$t['total'] += $v;
			if ( ! isset( $t['grupos'][ $pai ] ) ) {
				$t['grupos'][ $pai ] = array( 'nome' => $nom, 'total' => 0, 'filhos' => array() );
			}
			$t['grupos'][ $pai ]['total'] += $v;
			if ( $l->pai_id ) {
				$t['grupos'][ $pai ]['filhos'][ (int) $l->grupo_id ] = array( 'nome' => (string) $l->nome, 'total' => $v );
			}
			unset( $t );
		}
		foreach ( $out as $tipo => $t ) {
			uasort( $out[ $tipo ]['grupos'], function ( $a, $b ) {
				return $b['total'] - $a['total'];
			} );
			foreach ( $out[ $tipo ]['grupos'] as $gid => $g ) {
				uasort( $out[ $tipo ]['grupos'][ $gid ]['filhos'], function ( $a, $b ) {
					return $b['total'] - $a['total'];
				} );
			}
		}
		return $out;
	}

	/**
	 * Cartões: total de cada fatura nos próximos meses (o "comprometido"), como a 1ª linha das abas de cartão.
	 * Devolve [ meio_id => [ 'meio' => obj, 'meses' => [mes => centavos] ] ].
	 */
	public static function faturas( $carteira_id, $a_partir, $meses = 12 ) {
		global $wpdb;
		$fim    = Carteiraok_Util::somar_meses( $a_partir, $meses - 1 );
		$lista  = array();
		$vazio  = array();
		for ( $i = 0; $i < $meses; $i++ ) {
			$vazio[ Carteiraok_Util::somar_meses( $a_partir, $i ) ] = 0;
		}
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			if ( 'cartao' === $m->tipo ) {
				$lista[ $m->id ] = array( 'meio' => $m, 'meses' => $vazio );
			}
		}
		if ( ! $lista ) {
			return $lista;
		}
		$somas = $wpdb->get_results( $wpdb->prepare(
			'SELECT meio_id, competencia, SUM(valor_centavos) AS total FROM ' . self::t( 'lancamentos' ) . "
			 WHERE carteira_id = %d AND tipo = 'saida' AND meio_id IS NOT NULL AND competencia BETWEEN %s AND %s
			 GROUP BY meio_id, competencia",
			$carteira_id,
			$a_partir,
			$fim
		) );
		foreach ( $somas as $s ) {
			if ( isset( $lista[ $s->meio_id ]['meses'][ $s->competencia ] ) ) {
				$lista[ $s->meio_id ]['meses'][ $s->competencia ] = (int) $s->total;
			}
		}
		return $lista;
	}

	/** Parcelas de um cartão a partir de um mês, para o detalhe da fatura (compra, quem, parcela). */
	public static function itens_fatura( $carteira_id, $meio_id, $mes ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*, t.nome AS titular, g.nome AS grupo FROM ' . self::t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . self::t( 'titulares' ) . ' t ON t.id = l.titular_id
			 LEFT JOIN ' . self::t( 'grupos' ) . " g ON g.id = l.grupo_id
			 WHERE l.carteira_id = %d AND l.meio_id = %d AND l.competencia = %s AND l.tipo = 'saida'
			 ORDER BY l.data, l.id",
			$carteira_id,
			$meio_id,
			$mes
		) );
	}

	/* ---------------- Pagamento de fatura ---------------- */

	/**
	 * Registra que a fatura (cartão + mês) foi paga com um banco. Pode ser em partes.
	 * Não é lançamento: não entra em entrou/saiu; só tira do saldo do banco.
	 */
	public static function pagar_fatura( $carteira_id, $cartao_id, $mes, $banco_id, $valor, $data, $user_id ) {
		global $wpdb;
		$cartao = Carteiraok_Carteira::da_carteira( 'meios', $cartao_id, $carteira_id );
		$banco  = Carteiraok_Carteira::da_carteira( 'meios', $banco_id, $carteira_id );
		$tipos  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, tipo FROM ' . self::t( 'meios' ) . ' WHERE carteira_id = %d AND id IN (%d, %d)', $carteira_id, (int) $cartao, (int) $banco ), OBJECT_K );
		if ( ! $cartao || ! $banco || 'cartao' !== ( $tipos[ $cartao ]->tipo ?? '' ) || 'cartao' === ( $tipos[ $banco ]->tipo ?? 'cartao' ) ) {
			return new WP_Error( 'meio', 'Escolha o cartão e o banco de onde saiu o dinheiro.' );
		}
		$mes = Carteiraok_Util::mes( $mes );
		$v   = is_int( $valor ) ? $valor : abs( Carteiraok_Util::para_centavos( $valor ) );
		if ( ! $mes || $v <= 0 ) {
			return new WP_Error( 'valor', 'Informe o valor pago.' );
		}
		$dt = DateTime::createFromFormat( '!Y-m-d', (string) $data );
		$wpdb->insert( self::t( 'pagamentos' ), array(
			'carteira_id'    => (int) $carteira_id,
			'cartao_id'      => (int) $cartao,
			'banco_id'       => (int) $banco,
			'competencia'    => $mes,
			'data'           => $dt && $dt->format( 'Y-m-d' ) === $data ? $data : Carteiraok_Util::agora( 'Y-m-d' ),
			'valor_centavos' => $v,
			'lancado_por'    => (int) $user_id,
			'criado_em'      => Carteiraok_Util::agora(),
		) );
		return (int) $wpdb->insert_id;
	}

	public static function desfazer_pagamento( $carteira_id, $id ) {
		global $wpdb;
		return (bool) $wpdb->delete( self::t( 'pagamentos' ), array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
	}

	/** Pagamentos de uma fatura (cartão + mês), com o nome do banco. */
	public static function pagamentos_fatura( $carteira_id, $cartao_id, $mes ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT p.*, m.apelido AS banco FROM ' . self::t( 'pagamentos' ) . ' p LEFT JOIN ' . self::t( 'meios' ) . ' m ON m.id = p.banco_id
			 WHERE p.carteira_id = %d AND p.cartao_id = %d AND p.competencia = %s ORDER BY p.data, p.id',
			$carteira_id, $cartao_id, Carteiraok_Util::mes( $mes )
		) );
	}

	/** Quanto já foi pago de cada fatura num período: [ cartao_id => [ mes => centavos ] ]. */
	public static function pagos( $carteira_id, $de, $ate ) {
		global $wpdb;
		$out = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			'SELECT cartao_id, competencia, SUM(valor_centavos) AS total FROM ' . self::t( 'pagamentos' ) . '
			 WHERE carteira_id = %d AND competencia BETWEEN %s AND %s GROUP BY cartao_id, competencia',
			$carteira_id, $de, $ate
		) ) as $r ) {
			$out[ (int) $r->cartao_id ][ $r->competencia ] = (int) $r->total;
		}
		return $out;
	}
}
