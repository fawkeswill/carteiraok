<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Orçamento (0.58.0): limite mensal por grupo ou subgrupo de saída, o mesmo todo mês até mudar.
 *
 * Conta pela competência, como o Mês e o "Para onde vai" (no cartão, o mês da fatura), para os números baterem.
 * - feito: confirmado, aviso do celular, compra parcelada no cartão e compra no cartão com data até hoje;
 * - previsto: o resto do mês (conta fixa ainda não paga, por exemplo).
 *
 * Avisos: ao chegar a 80% e a 100% do que já foi FEITO (o previsto não dispara), no mês atual e no seguinte (compra
 * depois do fechamento cai na próxima fatura). Por pessoa: uma vez por faixa e mês, no máximo um por categoria por dia,
 * fora do silêncio. WhatsApp na janela grátis de 23 h; senão, e-mail. Ao definir o limite, o que já passou não avisa.
 */
class Carteiraok_Orcamento {

	const META_AVISO  = 'carteiraok_orc_aviso';  // '0' = não quero aviso
	const META_ESTADO = 'carteiraok_orc_estado'; // [ 'AAAA-MM' => [ grupo_id => [ faixa, dia do aviso ] ] ]

	public static function iniciar() {
		add_action( Carteiraok_Pendencias::GANCHO, array( __CLASS__, 'rodar' ), 20 ); // relógio de 5 min que já existe
	}

	private static function t() {
		return Carteiraok_DB::tabela( 'orcamentos' );
	}

	/** Limites da carteira (só grupos de saída ativos): [ grupo_id => objeto ]. */
	public static function limites( $cid ) {
		global $wpdb;
		$g = Carteiraok_DB::tabela( 'grupos' );
		$r = array();
		foreach ( $wpdb->get_results( $wpdb->prepare(
			'SELECT o.grupo_id, o.limite_centavos, g.nome, g.pai_id, p.nome AS pai_nome FROM ' . self::t() . " o
			 JOIN {$g} g ON g.id = o.grupo_id AND g.carteira_id = o.carteira_id AND g.tipo = 'saida' AND g.ativo = 1
			 LEFT JOIN {$g} p ON p.id = g.pai_id
			 WHERE o.carteira_id = %d ORDER BY COALESCE(p.ordem, g.ordem), COALESCE(g.pai_id, g.id), g.pai_id IS NOT NULL, g.ordem, g.id",
			$cid
		) ) as $l ) {
			$r[ (int) $l->grupo_id ] = $l;
		}
		return $r;
	}

	/** Gasto por grupo num mês, com os subgrupos somados no pai: [ grupo_id => [ feito, previsto ] ]. */
	public static function gastos( $cid, $mes ) {
		global $wpdb;
		$linhas = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.grupo_id, g.pai_id, SUM(l.valor_centavos) AS total,
			 SUM(CASE WHEN l.status = 'confirmado' OR l.origem = 'captura' OR (m.tipo = 'cartao' AND (l.compra_id IS NOT NULL OR l.data <= %s)) THEN l.valor_centavos ELSE 0 END) AS feito
			 FROM " . Carteiraok_DB::tabela( 'lancamentos' ) . ' l
			 JOIN ' . Carteiraok_DB::tabela( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'meios' ) . " m ON m.id = l.meio_id
			 WHERE l.carteira_id = %d AND l.tipo = 'saida' AND l.competencia = %s
			 GROUP BY l.grupo_id, g.pai_id",
			Carteiraok_Util::agora( 'Y-m-d' ), $cid, $mes
		) );
		$r = array();
		foreach ( $linhas as $l ) {
			foreach ( array_filter( array( (int) $l->grupo_id, (int) $l->pai_id ) ) as $id ) {
				$r[ $id ]    = $r[ $id ] ?? array( 0, 0 );
				$r[ $id ][0] += (int) $l->feito;
				$r[ $id ][1] += (int) $l->total - (int) $l->feito;
			}
		}
		return $r;
	}

	/**
	 * Orçamento de um mês (AAAA-MM-01): itens + totais em centavos.
	 * resta = limite - feito - previsto. No total, subgrupo com limite não soma de novo se o pai também tem limite.
	 */
	public static function situacao( $cid, $mes ) {
		$lim = self::limites( $cid );
		$s   = array( 'itens' => array(), 'limite' => 0, 'feito' => 0, 'previsto' => 0, 'resta' => 0, 'pct' => 0 );
		if ( ! $lim ) {
			return $s;
		}
		$gas = self::gastos( $cid, $mes );
		foreach ( $lim as $id => $l ) {
			$limite  = (int) $l->limite_centavos;
			$feito   = $gas[ $id ][0] ?? 0;
			$prev    = $gas[ $id ][1] ?? 0;
			$pct     = (int) floor( 100 * max( 0, $feito ) / max( 1, $limite ) );
			$dentro  = $l->pai_id && isset( $lim[ (int) $l->pai_id ] );
			$s['itens'][] = array(
				'grupo_id' => $id,
				'nome'     => $l->pai_nome ? $l->pai_nome . ' › ' . $l->nome : $l->nome,
				'limite'   => $limite,
				'feito'    => $feito,
				'previsto' => $prev,
				'resta'    => $limite - $feito - $prev,
				'pct'      => $pct,
				'faixa'    => $pct >= 100 ? 100 : ( $pct >= 80 ? 80 : 0 ),
				'dentro'   => $dentro,
			);
			if ( ! $dentro ) {
				$s['limite']   += $limite;
				$s['feito']    += $feito;
				$s['previsto'] += $prev;
			}
		}
		$s['resta'] = $s['limite'] - $s['feito'] - $s['previsto'];
		$s['pct']   = (int) floor( 100 * max( 0, $s['feito'] ) / max( 1, $s['limite'] ) );
		return $s;
	}

	/** Média por mês dos 3 meses passados (só dos meses que têm algo lançado): [ grupo_id => centavos ]. */
	public static function medias( $cid ) {
		$soma = array();
		$n    = 0;
		for ( $i = 1; $i <= 3; $i++ ) {
			$g = self::gastos( $cid, Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), -$i ) );
			if ( ! $g ) {
				continue;
			}
			$n++;
			foreach ( $g as $id => $v ) {
				$soma[ $id ] = ( $soma[ $id ] ?? 0 ) + $v[0] + $v[1];
			}
		}
		return array_map( function ( $v ) use ( $n ) {
			return max( 0, (int) round( $v / $n ) );
		}, $soma );
	}

	/** Grava (ou tira, com 0) o limite de um grupo de saída da carteira. true ou WP_Error. */
	public static function definir( $cid, $grupo_id, $centavos ) {
		global $wpdb;
		$ok = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Carteiraok_DB::tabela( 'grupos' ) . " WHERE id = %d AND carteira_id = %d AND tipo = 'saida' AND ativo = 1", $grupo_id, $cid ) );
		if ( ! $ok ) {
			return new WP_Error( 'grupo', 'Escolha uma categoria de saída desta carteira.' );
		}
		$centavos = (int) $centavos;
		if ( $centavos < 0 || $centavos > 100000000000 ) {
			return new WP_Error( 'limite', 'Informe um limite válido.' );
		}
		if ( 0 === $centavos ) {
			$wpdb->delete( self::t(), array( 'carteira_id' => (int) $cid, 'grupo_id' => $ok ) );
			return true;
		}
		$agora = Carteiraok_Util::agora();
		$r     = $wpdb->query( $wpdb->prepare(
			'INSERT INTO ' . self::t() . ' (carteira_id, grupo_id, limite_centavos, criado_em, atualizado_em) VALUES (%d, %d, %d, %s, %s)
			 ON DUPLICATE KEY UPDATE limite_centavos = VALUES(limite_centavos), atualizado_em = VALUES(atualizado_em)',
			$cid, $ok, $centavos, $agora, $agora
		) );
		if ( false === $r ) {
			return new WP_Error( 'banco', 'Não foi possível gravar agora.' );
		}
		self::marcar_atual( $cid, $ok );
		return true;
	}

	/* ---------------- Avisos ---------------- */

	public static function quer_aviso( $uid ) {
		return '0' !== (string) get_user_meta( (int) $uid, self::META_AVISO, true );
	}

	private static function meses() {
		$m = Carteiraok_Util::agora( 'Y-m-01' );
		return array( $m, Carteiraok_Util::somar_meses( $m, 1 ) );
	}

	/** Estado dos avisos da pessoa, sem os meses que já passaram. */
	private static function estado( $uid ) {
		$e = get_user_meta( (int) $uid, self::META_ESTADO, true );
		$h = Carteiraok_Util::agora( 'Y-m' );
		return array_filter( is_array( $e ) ? $e : array(), function ( $k ) use ( $h ) {
			return (string) $k >= $h;
		}, ARRAY_FILTER_USE_KEY );
	}

	/** Limite novo: a faixa em que o gasto já está fica como "avisada" (a pessoa acabou de ver na tela). */
	private static function marcar_atual( $cid, $grupo_id ) {
		$faixas = array();
		foreach ( self::meses() as $mes ) {
			foreach ( self::situacao( $cid, $mes )['itens'] as $i ) {
				if ( $i['grupo_id'] === (int) $grupo_id ) {
					$faixas[ substr( $mes, 0, 7 ) ] = $i['faixa'];
				}
			}
		}
		foreach ( Carteiraok_Carteira::membros( $cid ) as $m ) {
			$e = self::estado( $m->user_id );
			foreach ( $faixas as $mes => $f ) {
				$e[ $mes ][ (int) $grupo_id ] = array( $f, '' );
			}
			update_user_meta( (int) $m->user_id, self::META_ESTADO, $e );
		}
	}

	/** A cada 5 min: só as carteiras com limite e com algo lançado ou mudado nas últimas 48 h. Devolve quantos avisos saíram. */
	public static function rodar( $so_carteira = 0 ) {
		global $wpdb;
		$n = 0;
		if ( ! (int) Carteiraok_Util::config( 'avisos_ligados' ) ) {
			return $n;
		}
		try {
			$desde = gmdate( 'Y-m-d H:i:s', strtotime( Carteiraok_Util::agora() ) - 2 * DAY_IN_SECONDS );
			$cids  = $wpdb->get_col( $wpdb->prepare(
				'SELECT DISTINCT o.carteira_id FROM ' . self::t() . ' o WHERE ( %d = 0 OR o.carteira_id = %d ) AND EXISTS
				 ( SELECT 1 FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' l WHERE l.carteira_id = o.carteira_id AND l.atualizado_em >= %s )',
				(int) $so_carteira, (int) $so_carteira, $desde
			) );
			foreach ( $cids as $cid ) {
				$sit = array();
				foreach ( self::meses() as $mes ) {
					$sit[ $mes ] = self::situacao( (int) $cid, $mes );
				}
				foreach ( Carteiraok_Carteira::membros( (int) $cid ) as $m ) {
					$n += self::avisar( $m, $sit ) ? 1 : 0;
				}
			}
		} catch ( Throwable $e ) {
			Carteiraok_Log::aviso( 'Orçamento: erro no relógio (' . get_class( $e ) . ').' );
		}
		return $n;
	}

	private static function avisar( $m, array $sit ) {
		$uid = (int) $m->user_id;
		if ( ! self::quer_aviso( $uid ) || Carteiraok_Pendencias::silencio( $uid ) ) {
			return false; // no silêncio fica para depois: a faixa não é marcada
		}
		$hoje   = Carteiraok_Util::agora( 'Y-m-d' );
		$e      = self::estado( $uid );
		$ja     = array(); // categorias já avisadas hoje, em qualquer mês
		$linhas = array();
		foreach ( $e as $gs ) {
			foreach ( $gs as $g => $x ) {
				if ( ( $x[1] ?? '' ) === $hoje ) {
					$ja[ $g ] = 1;
				}
			}
		}
		foreach ( $sit as $mes => $s ) {
			$k = substr( $mes, 0, 7 );
			foreach ( $s['itens'] as $i ) {
				$g = $i['grupo_id'];
				if ( ! $i['faixa'] || $i['faixa'] <= (int) ( $e[ $k ][ $g ][0] ?? 0 ) || isset( $ja[ $g ] ) ) {
					continue;
				}
				$e[ $k ][ $g ] = array( $i['faixa'], $hoje );
				$ja[ $g ]      = 1;
				$linhas[]      = self::frase( $i, $k === substr( $hoje, 0, 7 ) ? '' : $k );
			}
		}
		if ( ! $linhas ) {
			return false;
		}
		update_user_meta( $uid, self::META_ESTADO, $e ); // antes de enviar: nunca repete
		$u = get_userdata( $uid );
		if ( ! $u ) {
			return false;
		}
		$txt  = "*Orçamento*\n" . implode( "\n", $linhas );
		$para = Carteiraok_Pendencias::whatsapp_na_janela( (int) $m->carteira_id, $uid );
		if ( $para && ! is_wp_error( Carteiraok_WhatsApp::enviar_texto( $para, $txt . "\n\nMande \"orçamento\" para ver tudo." ) ) ) {
			return true;
		}
		return (bool) wp_mail( $u->user_email, 'Carteiraok: aviso do seu orçamento', str_replace( '*', '', $txt ) . "\n\nVer tudo ou desligar este aviso: " . Carteiraok_Painel::url( array( 'aba' => 'orcamento' ) ) );
	}

	private static function frase( array $i, $mes = '' ) {
		$de = $mes ? ' na fatura de ' . substr( $mes, 5, 2 ) . '/' . substr( $mes, 0, 4 ) : '';
		if ( $i['feito'] > $i['limite'] ) {
			return '🔴 *' . $i['nome'] . '* passou ' . Carteiraok_Util::moeda( $i['feito'] - $i['limite'] ) . ' do limite de ' . Carteiraok_Util::moeda( $i['limite'] ) . $de . '.';
		}
		if ( $i['feito'] === $i['limite'] ) {
			return '🔴 *' . $i['nome'] . '* chegou ao limite de ' . Carteiraok_Util::moeda( $i['limite'] ) . $de . '.';
		}
		return '🟡 *' . $i['nome'] . '* já usou ' . $i['pct'] . '% do limite' . $de . ': ' . Carteiraok_Util::moeda( $i['feito'] ) . ' de ' . Carteiraok_Util::moeda( $i['limite'] ) . '.';
	}

	/** Resposta ao "orçamento" no WhatsApp. */
	public static function texto( $cid ) {
		Carteiraok_Lancamentos::gerar_fixas( $cid );
		$s = self::situacao( $cid, Carteiraok_Util::agora( 'Y-m-01' ) );
		if ( ! $s['itens'] ) {
			return "Você ainda não tem limites de gasto.\n\nDefina quanto quer gastar por mês em cada categoria: " . Carteiraok_Painel::url( array( 'aba' => 'orcamento' ) );
		}
		$t = "🎯 *Orçamento do mês*\n";
		foreach ( $s['itens'] as $i ) {
			$t .= "\n" . ( 100 === $i['faixa'] ? '🔴' : ( 80 === $i['faixa'] ? '🟡' : '🟢' ) ) . ' ' . $i['nome'] . ': ' . Carteiraok_Util::moeda( $i['feito'] ) . ' de ' . Carteiraok_Util::moeda( $i['limite'] ) . ' (' . $i['pct'] . '%)'
				. ( $i['previsto'] > 0 ? ', mais ' . Carteiraok_Util::moeda( $i['previsto'] ) . ' previsto' : '' );
		}
		return $t . "\n\n" . ( $s['resta'] >= 0 ? 'Ainda pode gastar: *' . Carteiraok_Util::moeda( $s['resta'] ) . '*' : 'Vai passar do total em *' . Carteiraok_Util::moeda( -$s['resta'] ) . '*' );
	}
}
