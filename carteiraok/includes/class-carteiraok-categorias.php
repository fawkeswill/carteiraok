<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Categoria certa sozinha (melhoria 3 do PROJETO-Melhorias, 0.33.0). Uma regra só para fatura, foto de nota,
 * frase do WhatsApp, aviso do iPhone e pendência do Claude:
 *   1. loja corrigida pela pessoa (tabela categorias_lugar, tipo "loja", gravada quando ela muda a categoria);
 *   2. o que ela já escolheu antes para descrição parecida (Leitura::memoria, pelo histórico);
 *   3. tipo de lugar (tabela categorias_lugar, tipo "lugar": palavras → categoria; vem pronta e é editável);
 *   4. só então o palpite da IA.
 * Tudo por carteira; a tela fica em Cadastros › Lugares e categorias.
 */
class Carteiraok_Categorias {

	/** Tipos de lugar que vêm prontos: nome, palavras, nomes de categoria a procurar (na ordem). */
	const PADRAO = array(
		array( 'Posto de combustível', 'posto, abastec, gasolina, etanol, combustivel, diesel', array( 'combustivel' ) ),
		array( 'Estacionamento e pedágio', 'estacionamento, estacionar, zona azul, parking, pedagio', array( 'estacionamento', 'pedagio' ) ),
		array( 'Oficina e peças', 'oficina, mecanic, borracharia, autopeca, auto peca, pneu, lava jato, lavajato', array( 'revisao', 'pecas' ) ),
		array( 'Restaurante e lanche', 'restaurante, lanchonete, pizzaria, hamburgueria, churrascaria, sorveteria, ifood, almoco, jantar', array( 'restaurante', 'lanche' ) ),
		array( 'Supermercado', 'supermercado, mercado, atacadao, atacarejo, assai, hortifruti, acougue', array( 'supermercado', 'mercado' ) ),
		array( 'Padaria', 'padaria, panificadora', array( 'padaria' ) ),
		array( 'Feira', 'feira', array( 'feira' ) ),
		array( 'Farmácia', 'farmacia, drogaria, drogasil, pague menos, raia', array( 'farmacia' ) ),
		array( 'Academia', 'academia, smartfit, smart fit', array( 'academia' ) ),
		array( 'Material de construção', 'material de construcao, ferragem, vidracaria, madeireira, home center, tintas', array( 'material', 'reforma' ) ),
		array( 'Pet', 'pet shop, petshop, veterinari, racao', array( 'pet' ) ),
		array( 'Transporte por app', 'uber, taxi, cabify', array( 'uber', 'taxi' ) ),
	);

	private static function t() {
		return Carteiraok_DB::tabela( 'categorias_lugar' );
	}

	public static function norm( $s ) {
		return trim( preg_replace( '/\s+/', ' ', preg_replace( '/[^a-z0-9 ]+/', ' ', remove_accents( mb_strtolower( (string) $s ) ) ) ) );
	}

	/** Mesma chave da memória da leitura: as 2 primeiras palavras, sem números ("Posto Shell 123" → "posto shell"). */
	public static function chave( $desc ) {
		$p = array_values( array_filter( explode( ' ', preg_replace( '/\d+/', ' ', self::norm( $desc ) ) ), function ( $x ) {
			return strlen( $x ) > 1;
		} ) );
		return implode( ' ', array_slice( $p, 0, 2 ) );
	}

	/** grupo_id => tipo (entrada|saida|investimento), só os ativos da carteira. */
	private static function tipos_dos_grupos( $cid ) {
		$m = array();
		foreach ( Carteiraok_Lancamentos::TIPOS as $tipo ) {
			foreach ( Carteiraok_Carteira::grupos( $cid, $tipo ) as $g ) {
				$m[ (int) $g->id ] = $tipo;
				foreach ( $g->filhos as $f ) {
					$m[ (int) $f->id ] = $tipo;
				}
			}
		}
		return $m;
	}

	/** Categoria de saída pelo nome (contém), na ordem dos candidatos; subgrupo vale antes do grupo. */
	private static function grupo_pelo_nome( $cid, array $nomes ) {
		$folhas = array();
		$pais   = array();
		foreach ( Carteiraok_Carteira::grupos( $cid, 'saida' ) as $g ) {
			$pais[ (int) $g->id ] = self::norm( $g->nome );
			foreach ( $g->filhos as $f ) {
				$folhas[ (int) $f->id ] = self::norm( $f->nome );
			}
		}
		foreach ( $nomes as $n ) {
			foreach ( array( $folhas, $pais ) as $lista ) {
				foreach ( $lista as $id => $nome ) {
					if ( false !== strpos( $nome, $n ) ) {
						return $id;
					}
				}
			}
		}
		return 0;
	}

	/* ---------------- Tipos de lugar ---------------- */

	/** Tipos de lugar da carteira (cria os prontos na primeira vez). */
	public static function lugares( $cid ) {
		global $wpdb;
		if ( ! get_option( 'carteiraok_lugares_' . (int) $cid ) ) {
			update_option( 'carteiraok_lugares_' . (int) $cid, 1, false );
			foreach ( self::PADRAO as $p ) {
				$wpdb->insert( self::t(), array(
					'carteira_id'   => (int) $cid,
					'tipo'          => 'lugar',
					'chave'         => self::norm( $p[0] ),
					'nome'          => $p[0],
					'palavras'      => $p[1],
					'grupo_id'      => self::grupo_pelo_nome( $cid, $p[2] ) ?: null,
					'atualizado_em' => Carteiraok_Util::agora(),
				) );
			}
		}
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE carteira_id = %d AND tipo = 'lugar' ORDER BY nome", $cid ) );
	}

	public static function salvar_lugar( $cid, $id, $nome, $palavras, $grupo_id ) {
		global $wpdb;
		$nome     = mb_substr( sanitize_text_field( (string) $nome ), 0, 120 );
		$palavras = implode( ', ', array_filter( array_map( array( __CLASS__, 'norm' ), explode( ',', (string) $palavras ) ) ) );
		if ( '' === $nome || '' === $palavras ) {
			return new WP_Error( 'lugar', 'Dê um nome e pelo menos uma palavra (ex.: posto, gasolina).' );
		}
		$d = array(
			'nome'          => $nome,
			'chave'         => mb_substr( self::norm( $nome ), 0, 80 ),
			'palavras'      => mb_substr( $palavras, 0, 255 ),
			'grupo_id'      => Carteiraok_Carteira::da_carteira( 'grupos', $grupo_id, $cid ) ?: null,
			'atualizado_em' => Carteiraok_Util::agora(),
		);
		if ( $id ) {
			$wpdb->update( self::t(), $d, array( 'id' => (int) $id, 'carteira_id' => (int) $cid, 'tipo' => 'lugar' ) );
			return (int) $id;
		}
		self::lugares( $cid ); // garante os prontos antes do primeiro novo
		$wpdb->insert( self::t(), $d + array( 'carteira_id' => (int) $cid, 'tipo' => 'lugar' ) );
		return (int) $wpdb->insert_id;
	}

	/** Grupo pelo tipo de lugar: alguma palavra aparece no começo de uma palavra do texto. */
	public static function por_lugar( $cid, $texto ) {
		$n = ' ' . self::norm( $texto );
		foreach ( self::lugares( $cid ) as $l ) {
			if ( ! $l->grupo_id ) {
				continue;
			}
			foreach ( array_filter( array_map( 'trim', explode( ',', $l->palavras ) ) ) as $p ) {
				if ( false !== strpos( $n, ' ' . $p ) ) {
					return (int) $l->grupo_id;
				}
			}
		}
		return 0;
	}

	/* ---------------- Lojas aprendidas ---------------- */

	public static function lojas( $cid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE carteira_id = %d AND tipo = 'loja' ORDER BY atualizado_em DESC LIMIT 300", $cid ) );
	}

	/** A pessoa escolheu esta categoria para esta descrição: vale da próxima vez, em qualquer caminho. */
	public static function aprender( $cid, $descricao, $grupo_id ) {
		global $wpdb;
		$k = self::chave( $descricao );
		$g = Carteiraok_Carteira::da_carteira( 'grupos', $grupo_id, $cid );
		if ( '' === $k || ! $g ) {
			return;
		}
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::t() . " WHERE carteira_id = %d AND tipo = 'loja' AND chave = %s", $cid, $k ) );
		$d  = array( 'grupo_id' => $g, 'nome' => mb_substr( sanitize_text_field( (string) $descricao ), 0, 120 ), 'atualizado_em' => Carteiraok_Util::agora() );
		if ( $id ) {
			$wpdb->update( self::t(), $d, array( 'id' => $id ) );
		} else {
			$wpdb->insert( self::t(), $d + array( 'carteira_id' => (int) $cid, 'tipo' => 'loja', 'chave' => mb_substr( $k, 0, 80 ) ) );
		}
	}

	public static function mudar_loja( $cid, $id, $grupo_id ) {
		global $wpdb;
		$g = Carteiraok_Carteira::da_carteira( 'grupos', $grupo_id, $cid );
		if ( $g ) {
			$wpdb->update( self::t(), array( 'grupo_id' => $g, 'atualizado_em' => Carteiraok_Util::agora() ), array( 'id' => (int) $id, 'carteira_id' => (int) $cid, 'tipo' => 'loja' ) );
		}
	}

	public static function apagar( $cid, $id ) {
		global $wpdb;
		$wpdb->delete( self::t(), array( 'id' => (int) $id, 'carteira_id' => (int) $cid ) );
	}

	/** chave => grupo_id das lojas corrigidas (para a memória da leitura). */
	public static function correcoes( $cid ) {
		$m = array();
		foreach ( self::lojas( $cid ) as $l ) {
			if ( $l->grupo_id ) {
				$m[ $l->chave ] = (int) $l->grupo_id;
			}
		}
		return $m;
	}

	/* ---------------- Sugestão ---------------- */

	/**
	 * Categoria para uma descrição, sem IA: loja corrigida > histórico > tipo de lugar. 0 = não sabe (fica a IA).
	 * O grupo sugerido tem que ser do mesmo tipo do lançamento (nada de grupo de entrada num gasto).
	 * $de: devolve por referência de onde veio (loja|historico|lugar).
	 */
	public static function sugerir( $cid, $descricao, $tipo = 'saida', &$de = null ) {
		$de    = '';
		$k     = self::chave( $descricao );
		$tipos = self::tipos_dos_grupos( $cid );
		$ok    = function ( $g ) use ( $tipos, $tipo ) {
			return $g && isset( $tipos[ $g ] ) && $tipos[ $g ] === $tipo;
		};
		if ( '' !== $k ) {
			$c = self::correcoes( $cid );
			if ( isset( $c[ $k ] ) && $ok( $c[ $k ] ) ) {
				$de = 'loja';
				return $c[ $k ];
			}
			$mem = Carteiraok_Leitura::memoria( $cid );
			if ( isset( $mem[ $k ] ) && $ok( $mem[ $k ][0] ) ) {
				$de = 'historico';
				return $mem[ $k ][0];
			}
		}
		if ( 'saida' === $tipo ) {
			$g = self::por_lugar( $cid, $descricao );
			if ( $ok( $g ) ) {
				$de = 'lugar';
				return $g;
			}
		}
		return 0;
	}
}
