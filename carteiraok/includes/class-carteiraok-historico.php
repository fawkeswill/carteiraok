<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Histórico: o que foi registrado na carteira, do mais novo para o mais antigo, pela hora do REGISTRO (criado_em),
 * não pela data da compra. Só lê; junta lançamentos, transferências e pagamentos de fatura.
 *
 * Para não inundar a tela:
 * - compra parcelada = 1 registro (as parcelas têm o mesmo compra_id);
 * - conta fixa = 1 registro por conta e dia (os meses gerados juntos);
 * - fatura, extrato, nota com vários itens e fixas geradas juntas = 1 "lote" (mesma origem e autor, até 5 s entre um e outro).
 */
class Carteiraok_Historico {

	const POR_PAGINA = 30;

	/** Filtro "por onde entrou" => origens guardadas no banco. */
	const ENTRADAS = array(
		'painel'   => array( 'Painel', array( 'manual' ) ),
		'whatsapp' => array( 'WhatsApp', array( 'whatsapp' ) ),
		'fatura'   => array( 'Fatura do cartão', array( 'fatura' ) ),
		'extrato'  => array( 'Extrato do banco', array( 'extrato' ) ),
		'fixa'     => array( 'Conta fixa', array( 'fixa' ) ),
		'captura'  => array( 'Aviso do celular', array( 'captura' ) ),
		'claude'   => array( 'Assistente de IA', array( 'claude' ) ),
	);

	private static function t( $nome ) {
		return Carteiraok_DB::tabela( $nome );
	}

	/** Como cada linha de lancamentos se junta num registro: c<compra> ou r<fixa>_<dia>. */
	private static function chave_sql() {
		return "IF( l.recorrente_id IS NOT NULL, CONCAT( 'r', l.recorrente_id, '_', DATE( l.criado_em ) ), CONCAT( 'c', COALESCE( l.compra_id, l.id ) ) )";
	}

	/**
	 * Uma página do histórico: array( 'lotes' => [...], 'mais' => bool ).
	 * Cada lote: em, origem, autor (id ou 0), registros (cada um com ->linhas completas do banco e ->classe).
	 */
	public static function pagina( $carteira_id, $pagina = 1, $busca = '', $entrada = '' ) {
		$lotes = self::lotes( self::registros( (int) $carteira_id, trim( (string) $busca ) ) );
		if ( isset( self::ENTRADAS[ $entrada ] ) ) {
			$quais = self::ENTRADAS[ $entrada ][1];
			$lotes = array_values( array_filter( $lotes, function ( $l ) use ( $quais ) {
				return in_array( $l->origem, $quais, true );
			} ) );
		}
		$de = ( max( 1, (int) $pagina ) - 1 ) * self::POR_PAGINA;
		$pg = array_slice( $lotes, $de, self::POR_PAGINA );
		self::completar( (int) $carteira_id, $pg );
		return array( 'lotes' => $pg, 'mais' => count( $lotes ) > $de + self::POR_PAGINA );
	}

	/** Todos os registros da carteira em versão leve (chave, hora, origem, autor), do mais novo para o mais antigo. */
	private static function registros( $cid, $busca ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $busca ) . '%';
		$sql  = 'SELECT ' . self::chave_sql() . " AS chave, 'lancamento' AS classe, MIN( l.criado_em ) AS em, MIN( l.id ) AS id,
				MAX( l.lancado_por ) AS autor, MAX( l.documento_id ) AS doc, MAX( l.recorrente_id ) AS fixa, MAX( l.origem ) AS origem,
				MAX( CASE WHEN l.lancado_por IS NOT NULL THEN l.origem END ) AS origem_autor
			FROM " . self::t( 'lancamentos' ) . ' l WHERE l.carteira_id = %d' . ( '' !== $busca ? ' AND l.descricao LIKE %s' : '' ) . ' GROUP BY chave';
		$regs = (array) $wpdb->get_results( '' !== $busca ? $wpdb->prepare( $sql, $cid, $like ) : $wpdb->prepare( $sql, $cid ) ); // phpcs:ignore
		foreach ( $regs as $r ) {
			// Fixa: os meses gerados sozinhos não têm autor; o que a pessoa lançou com "Repete?" tem. O dízimo com valor
			// mudado à mão vira 'manual' no banco, mas sem autor: continua sendo conta fixa.
			$r->origem = $r->origem_autor ? $r->origem_autor : ( $r->fixa ? 'fixa' : $r->origem );
		}

		$m    = self::t( 'meios' );
		$sql  = "SELECT CONCAT( 't', t.id ) AS chave, 'transferencia' AS classe, t.criado_em AS em, t.id, t.lancado_por AS autor, NULL AS doc, NULL AS fixa, t.origem
			FROM " . self::t( 'transferencias' ) . " t LEFT JOIN {$m} a ON a.id = t.de_id LEFT JOIN {$m} b ON b.id = t.para_id
			WHERE t.carteira_id = %d" . ( '' !== $busca ? " AND CONCAT_WS( ' ', 'transferência', t.descricao, a.apelido, b.apelido ) LIKE %s" : '' );
		$regs = array_merge( $regs, (array) $wpdb->get_results( '' !== $busca ? $wpdb->prepare( $sql, $cid, $like ) : $wpdb->prepare( $sql, $cid ) ) ); // phpcs:ignore

		// Pagamento de fatura só é registrado pelo painel.
		$sql  = "SELECT CONCAT( 'p', p.id ) AS chave, 'pagamento' AS classe, p.criado_em AS em, p.id, p.lancado_por AS autor, NULL AS doc, NULL AS fixa, 'manual' AS origem
			FROM " . self::t( 'pagamentos' ) . " p LEFT JOIN {$m} a ON a.id = p.cartao_id LEFT JOIN {$m} b ON b.id = p.banco_id
			WHERE p.carteira_id = %d" . ( '' !== $busca ? " AND CONCAT_WS( ' ', 'pagamento de fatura', a.apelido, b.apelido ) LIKE %s" : '' );
		$regs = array_merge( $regs, (array) $wpdb->get_results( '' !== $busca ? $wpdb->prepare( $sql, $cid, $like ) : $wpdb->prepare( $sql, $cid ) ) ); // phpcs:ignore

		usort( $regs, function ( $a, $b ) {
			$c = strcmp( $b->em, $a->em );
			return $c ? $c : (int) $b->id - (int) $a->id;
		} );
		return $regs;
	}

	/** Junta em lotes o que entrou de uma vez só. */
	private static function lotes( array $regs ) {
		$lotes = array();
		$atual = null;
		$ultimo = null;
		foreach ( $regs as $r ) {
			$junta = $atual && $ultimo && $r->origem === $ultimo->origem && (int) $r->autor === (int) $ultimo->autor
				&& strtotime( $ultimo->em ) - strtotime( $r->em ) <= 5
				&& ( in_array( $r->origem, array( 'fatura', 'extrato', 'fixa' ), true ) || ( $r->doc && $r->doc === $ultimo->doc ) );
			if ( $junta ) {
				$atual->registros[] = $r;
				$atual->em          = $r->em; // hora em que o lote começou
			} else {
				$atual   = (object) array( 'em' => $r->em, 'origem' => $r->origem, 'autor' => (int) $r->autor, 'registros' => array( $r ) );
				$lotes[] = $atual;
			}
			$ultimo = $r;
		}
		return $lotes;
	}

	/** Busca os dados completos só do que vai aparecer na página. */
	private static function completar( $cid, array $lotes ) {
		global $wpdb;
		$por_chave = array();
		$compras   = array( 0 );
		$fixas     = array( 0 );
		$outros    = array( 'transferencia' => array( 0 ), 'pagamento' => array( 0 ) );
		foreach ( $lotes as $lote ) {
			foreach ( $lote->registros as $r ) {
				$r->linhas              = array();
				$por_chave[ $r->chave ] = $r;
				if ( 'lancamento' !== $r->classe ) {
					$outros[ $r->classe ][] = (int) $r->id;
				} elseif ( $r->fixa ) {
					$fixas[] = (int) $r->fixa;
				} else {
					$compras[] = (int) substr( $r->chave, 1 );
				}
			}
		}
		if ( ! $por_chave ) {
			return;
		}
		$compras = implode( ',', array_unique( $compras ) );
		$fixas   = implode( ',', array_unique( $fixas ) );
		$m       = self::t( 'meios' );
		$rows    = (array) $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*, ' . self::chave_sql() . ' AS chave, g.nome AS grupo, gp.nome AS grupo_pai, ti.nome AS titular, d.canal AS doc_canal, d.tipo AS doc_tipo, d.criado_em AS doc_em
			 FROM ' . self::t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . self::t( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . self::t( 'grupos' ) . ' gp ON gp.id = g.pai_id
			 LEFT JOIN ' . self::t( 'titulares' ) . ' ti ON ti.id = l.titular_id
			 LEFT JOIN ' . self::t( 'documentos' ) . " d ON d.id = l.documento_id AND d.carteira_id = l.carteira_id
			 WHERE l.carteira_id = %d AND ( l.id IN ({$compras}) OR l.compra_id IN ({$compras}) OR l.recorrente_id IN ({$fixas}) )
			 ORDER BY l.competencia, l.data, l.id", // phpcs:ignore
			$cid
		) );
		$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT t.*, CONCAT( 't', t.id ) AS chave, a.apelido AS de_nome, b.apelido AS para_nome FROM " . self::t( 'transferencias' ) . " t
			 LEFT JOIN {$m} a ON a.id = t.de_id LEFT JOIN {$m} b ON b.id = t.para_id
			 WHERE t.carteira_id = %d AND t.id IN (" . implode( ',', $outros['transferencia'] ) . ')', // phpcs:ignore
			$cid
		) ) );
		$rows = array_merge( $rows, (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT p.*, CONCAT( 'p', p.id ) AS chave, a.apelido AS cartao_nome, a.final4 AS cartao_final4, b.apelido AS banco_nome FROM " . self::t( 'pagamentos' ) . " p
			 LEFT JOIN {$m} a ON a.id = p.cartao_id LEFT JOIN {$m} b ON b.id = p.banco_id
			 WHERE p.carteira_id = %d AND p.id IN (" . implode( ',', $outros['pagamento'] ) . ')', // phpcs:ignore
			$cid
		) ) );
		foreach ( $rows as $l ) {
			if ( isset( $por_chave[ $l->chave ] ) ) {
				$por_chave[ $l->chave ]->linhas[] = $l;
			}
		}
	}

	/** "Por onde entrou" em palavras. $l = uma linha do registro (para saber se o arquivo veio pelo WhatsApp). */
	public static function por_onde( $origem, $l = null ) {
		$nomes = array(
			'manual' => 'Painel', 'whatsapp' => 'WhatsApp', 'email' => 'E-mail', 'fatura' => 'Fatura do cartão', 'extrato' => 'Extrato do banco',
			'fixa' => 'Conta fixa', 'importacao' => 'Importação', 'captura' => 'Aviso do celular', 'claude' => 'Assistente de IA',
		);
		$nome = $nomes[ $origem ] ?? 'não registrado';
		// Só vale o arquivo que já existia quando o lançamento entrou: a fatura que chega depois também marca o documento.
		if ( $l && ! empty( $l->doc_canal ) && $l->doc_em <= $l->criado_em ) {
			if ( in_array( $origem, array( 'fatura', 'extrato' ), true ) ) {
				$nome .= 'whatsapp' === $l->doc_canal ? ' (pelo WhatsApp)' : ' (pelo painel)';
			} elseif ( in_array( $origem, array( 'manual', 'whatsapp' ), true ) ) {
				$nome .= ' (foto ou arquivo)';
			}
		}
		return $nome;
	}

	/** Quem lançou: nome, "automático" (conta fixa) ou "não registrado" (sem autor, ou pessoa que saiu). */
	public static function quem( $autor, $origem ) {
		static $nomes = array();
		$autor = (int) $autor;
		if ( ! $autor ) {
			return 'fixa' === $origem ? 'automático' : 'não registrado';
		}
		if ( ! isset( $nomes[ $autor ] ) ) {
			$u               = get_userdata( $autor );
			$nomes[ $autor ] = $u ? (string) $u->display_name : 'não registrado';
		}
		return $nomes[ $autor ];
	}
}
