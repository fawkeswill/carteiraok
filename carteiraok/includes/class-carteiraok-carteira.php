<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A carteira (conta da família ou do negócio): criação, membros e grupos padrão.
 */
class Carteiraok_Carteira {

	/**
	 * Grupos e subgrupos que toda carteira nova recebe, inspirados na planilha do dono.
	 * O cliente pode renomear, esconder e criar outros.
	 * Formato: tipo => [ grupo => [ subgrupos ] ].
	 */
	public static function grupos_padrao() {
		return array(
			'entrada'      => array(
				'Trabalho e negócio' => array( 'Pró-labore / retirada', 'Salário', 'Vendas e serviços', '13º e férias' ),
				'Outras entradas'    => array( 'Aluguéis recebidos', 'Rendimentos', 'Reembolsos (retornos)', 'Outros ganhos' ),
			),
			'saida'        => array(
				'Moradia'                   => array( 'Prestação ou aluguel', 'Condomínio', 'IPTU', 'Energia', 'Água', 'Internet', 'Gás', 'Segurança', 'Manutenção' ),
				'Alimentação'               => array( 'Supermercado', 'Feira', 'Padaria', 'Restaurante e delivery' ),
				'Automóvel'                 => array( 'Prestação', 'Combustível', 'Seguro', 'IPVA e licenciamento', 'Revisão e peças', 'Estacionamento e pedágio' ),
				'Casa e serviços'           => array( 'Diarista', 'Celular', 'Assinaturas e streaming' ),
				'Saúde'                     => array( 'Plano de saúde', 'Farmácia', 'Consultas e exames', 'Academia' ),
				'Educação'                  => array( 'Escola e faculdade', 'Cursos e idiomas', 'Transporte escolar' ),
				'Pessoais e família'        => array( 'Despesas pessoais', 'Mesada', 'Ajuda a familiares', 'Presentes' ),
				'Bancos e empréstimos'      => array( 'Empréstimos', 'Financiamentos', 'Tarifas e juros' ),
				'Construção e reformas'     => array( 'Material', 'Mão de obra' ),
				'Impostos'                  => array( 'Imposto de renda', 'DAS (MEI/Simples)', 'Outros impostos' ),
				'Lazer e viagens'           => array( 'Passeios', 'Viagens' ),
				'Contribuições'             => array( 'Dízimo e doações' ),
				'Outros gastos'             => array( 'Outros' ),
			),
			'investimento' => array(
				'Investimentos' => array( 'Aplicações', 'Previdência', 'Reserva de emergência' ),
			),
		);
	}

	/**
	 * Cria a carteira de um usuário, com ele como dono, um titular com o nome dele e os grupos padrão.
	 * Devolve o id da carteira (ou a já existente).
	 */
	public static function criar( $user_id, $nome = '' ) {
		global $wpdb;
		$existente = self::da_pessoa( $user_id );
		if ( $existente ) {
			return $existente;
		}
		$user  = get_userdata( $user_id );
		$agora = Carteiraok_Util::agora();
		$nome  = '' !== $nome ? $nome : ( $user ? 'Carteira de ' . $user->display_name : 'Minha carteira' );

		$wpdb->insert( Carteiraok_DB::tabela( 'carteiras' ), array(
			'nome'      => $nome,
			'dono_id'   => (int) $user_id,
			'criado_em' => $agora,
		) );
		$carteira_id = (int) $wpdb->insert_id;
		if ( ! $carteira_id ) {
			Carteiraok_Log::erro( 'Não foi possível criar a carteira do usuário ' . (int) $user_id . '.' );
			return 0;
		}

		$wpdb->insert( Carteiraok_DB::tabela( 'membros' ), array(
			'carteira_id' => $carteira_id,
			'user_id'     => (int) $user_id,
			'papel'       => 'dono',
			'criado_em'   => $agora,
		) );

		$wpdb->insert( Carteiraok_DB::tabela( 'titulares' ), array(
			'carteira_id' => $carteira_id,
			'nome'        => $user ? $user->display_name : 'Eu',
			'tipo'        => 'pessoa',
		) );

		self::criar_grupos_padrao( $carteira_id );
		Carteiraok_Log::info( 'Carteira ' . $carteira_id . ' criada.' );
		return $carteira_id;
	}

	/** Cria os grupos padrão (todos, ou só os de um tipo). */
	public static function criar_grupos_padrao( $carteira_id, $so_tipo = null ) {
		global $wpdb;
		$tabela = Carteiraok_DB::tabela( 'grupos' );
		$ordem  = 0;
		foreach ( self::grupos_padrao() as $tipo => $grupos ) {
			if ( $so_tipo && $tipo !== $so_tipo ) {
				$ordem += count( $grupos );
				continue;
			}
			foreach ( $grupos as $grupo => $subgrupos ) {
				$wpdb->insert( $tabela, array(
					'carteira_id' => (int) $carteira_id,
					'nome'        => $grupo,
					'tipo'        => $tipo,
					'ordem'       => $ordem++,
				) );
				$pai = (int) $wpdb->insert_id;
				foreach ( $subgrupos as $i => $sub ) {
					$wpdb->insert( $tabela, array(
						'carteira_id' => (int) $carteira_id,
						'pai_id'      => $pai,
						'nome'        => $sub,
						'tipo'        => $tipo,
						'ordem'       => $i,
					) );
				}
			}
		}
	}

	/** Carteira de que o usuário participa (dono ou membro), ou 0. */
	public static function da_pessoa( $user_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT carteira_id FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE user_id = %d ORDER BY id LIMIT 1',
			$user_id
		) );
	}

	/** Quantas pessoas já estão na carteira. */
	public static function total_membros( $carteira_id ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE carteira_id = %d',
			$carteira_id
		) );
	}

	/** Põe a segunda pessoa na carteira, respeitando o limite de membros. */
	public static function adicionar_membro( $carteira_id, $user_id, $whatsapp = '' ) {
		global $wpdb;
		if ( self::da_pessoa( $user_id ) ) {
			return new WP_Error( 'ja_membro', 'Esta pessoa já participa de uma carteira.' );
		}
		if ( self::total_membros( $carteira_id ) >= (int) Carteiraok_Util::config( 'max_membros' ) ) {
			return new WP_Error( 'limite', 'Esta carteira já tem o número máximo de pessoas.' );
		}
		$wpdb->insert( Carteiraok_DB::tabela( 'membros' ), array(
			'carteira_id' => (int) $carteira_id,
			'user_id'     => (int) $user_id,
			'papel'       => 'membro',
			'whatsapp'    => '' !== $whatsapp ? Carteiraok_Util::apenas_digitos( $whatsapp ) : null,
			'criado_em'   => Carteiraok_Util::agora(),
		) );
		return true;
	}

	public static function definir_whatsapp( $carteira_id, $user_id, $whatsapp ) {
		global $wpdb;
		$wpdb->update(
			Carteiraok_DB::tabela( 'membros' ),
			array( 'whatsapp' => Carteiraok_Util::apenas_digitos( $whatsapp ) ),
			array( 'carteira_id' => (int) $carteira_id, 'user_id' => (int) $user_id )
		);
	}

	/**
	 * Membro dono deste WhatsApp (para o robô saber de quem é a mensagem), ou null.
	 * Compara os 8 últimos dígitos, porque o WhatsApp às vezes manda o número sem o 9 ou sem o 55.
	 */
	public static function membro_por_whatsapp( $whatsapp ) {
		global $wpdb;
		$d = Carteiraok_Util::apenas_digitos( $whatsapp );
		if ( strlen( $d ) < 8 ) {
			return null;
		}
		$candidatos = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE RIGHT(whatsapp, 8) = %s',
			substr( $d, -8 )
		) );
		// Os 8 últimos dígitos podem coincidir entre DDDs diferentes: confere também o DDD.
		$ddd = self::ddd( $d );
		foreach ( $candidatos as $c ) {
			$dc = self::ddd( $c->whatsapp );
			if ( '' === $ddd || '' === $dc || $dc === $ddd ) {
				return $c;
			}
		}
		return null;
	}

	/** DDD de um número brasileiro (com ou sem 55 e com ou sem o 9), ou '' se não der para saber. */
	public static function ddd( $numero ) {
		$d = Carteiraok_Util::apenas_digitos( $numero );
		if ( strlen( $d ) >= 12 && 0 === strpos( $d, '55' ) ) {
			$d = substr( $d, 2 );
		}
		return in_array( strlen( $d ), array( 10, 11 ), true ) ? substr( $d, 0, 2 ) : '';
	}

	public static function membros( $carteira_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE carteira_id = %d ORDER BY id',
			$carteira_id
		) );
	}

	public static function nome_do_dono( $carteira_id ) {
		global $wpdb;
		$dono = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT dono_id FROM ' . Carteiraok_DB::tabela( 'carteiras' ) . ' WHERE id = %d', $carteira_id ) );
		$u    = $dono ? get_userdata( $dono ) : null;
		return $u ? $u->display_name : '';
	}

	public static function criar_titular( $carteira_id, $nome, $tipo = 'pessoa', $cnpj = '', $reembolsa = false ) {
		global $wpdb;
		$wpdb->insert( Carteiraok_DB::tabela( 'titulares' ), array(
			'reembolsa'   => $reembolsa ? 1 : 0,
			'carteira_id' => (int) $carteira_id,
			'nome'        => mb_substr( sanitize_text_field( $nome ), 0, 80 ),
			'tipo'        => 'empresa' === $tipo ? 'empresa' : 'pessoa',
			'cnpj'        => '' !== $cnpj ? substr( Carteiraok_Util::apenas_digitos( $cnpj ), 0, 14 ) : null,
		) );
		return (int) $wpdb->insert_id;
	}

	/** O que é gasto desta pessoa/empresa volta para o cliente? (marca "vou receber de volta" sozinho). */
	public static function reembolsa( $carteira_id, $titular_id ) {
		global $wpdb;
		return $titular_id && (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT reembolsa FROM ' . Carteiraok_DB::tabela( 'titulares' ) . ' WHERE id = %d AND carteira_id = %d', $titular_id, $carteira_id ) );
	}

	/* ---------------- Listas da carteira (sempre filtradas pela carteira) ---------------- */

	public static function titulares( $carteira_id, $so_ativos = true ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'titulares' ) . ' WHERE carteira_id = %d' . ( $so_ativos ? ' AND ativo = 1' : '' ) . ' ORDER BY tipo DESC, nome',
			$carteira_id
		) );
	}

	/**
	 * Saldo de um banco (ou dinheiro) agora: saldo informado numa data + o que entrou − o que saiu
	 * nesse meio DEPOIS dessa data (o saldo informado já inclui o próprio dia). Só lançamentos confirmados.
	 * Devolve null se o banco não tem saldo inicial.
	 */
	public static function saldo_meio( $carteira_id, $meio ) {
		global $wpdb;
		if ( null === $meio->saldo_inicial_centavos || ! $meio->saldo_inicial_data ) {
			return null;
		}
		$mov = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(CASE WHEN tipo = 'entrada' THEN valor_centavos ELSE -valor_centavos END), 0)
			 FROM " . Carteiraok_DB::tabela( 'lancamentos' ) . "
			 WHERE carteira_id = %d AND meio_id = %d AND status = 'confirmado' AND data > %s AND data <= %s",
			$carteira_id, (int) $meio->id, $meio->saldo_inicial_data, Carteiraok_Util::agora( 'Y-m-d' )
		) );
		$pago = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COALESCE(SUM(valor_centavos), 0) FROM ' . Carteiraok_DB::tabela( 'pagamentos' ) . '
			 WHERE carteira_id = %d AND banco_id = %d AND data > %s AND data <= %s',
			$carteira_id, (int) $meio->id, $meio->saldo_inicial_data, Carteiraok_Util::agora( 'Y-m-d' )
		) );
		$transf = Carteiraok_Transferencias::efeito_no_saldo( $carteira_id, (int) $meio->id, $meio->saldo_inicial_data, Carteiraok_Util::agora( 'Y-m-d' ) );
		return (int) $meio->saldo_inicial_centavos + $mov - $pago + $transf;
	}

	/** Bancos e dinheiro com saldo: [ [meio, saldo] ]. */
	public static function saldos( $carteira_id ) {
		$out = array();
		foreach ( self::meios( $carteira_id ) as $m ) {
			if ( 'cartao' !== $m->tipo ) {
				$s = self::saldo_meio( $carteira_id, $m );
				if ( null !== $s ) {
					$out[] = array( $m, $s );
				}
			}
		}
		return $out;
	}

	public static function meios( $carteira_id, $so_ativos = true ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE carteira_id = %d' . ( $so_ativos ? ' AND ativo = 1' : '' ) .  " ORDER BY FIELD(tipo,'banco','dinheiro','cartao'), apelido",
			$carteira_id
		) );
	}

	/** Grupos em árvore: [ grupo (com ->filhos) ]. */
	/**
	 * Edita um grupo ou subgrupo (0.55.0): nome e, para subgrupo, o grupo a que pertence (mesmo tipo).
	 * Os lançamentos continuam ligados pelo id, então nada se perde. true ou WP_Error.
	 */
	public static function editar_grupo( $carteira_id, $id, $nome, $novo_pai = null ) {
		global $wpdb;
		$t    = Carteiraok_DB::tabela( 'grupos' );
		$nome = mb_substr( sanitize_text_field( (string) $nome ), 0, 80 );
		$g    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND carteira_id = %d", (int) $id, (int) $carteira_id ) ); // phpcs:ignore
		if ( ! $g ) {
			return new WP_Error( 'grupo', 'Não achei esse grupo.' );
		}
		if ( '' === $nome ) {
			return new WP_Error( 'grupo', 'Dê um nome ao grupo.' );
		}
		$d = array( 'nome' => $nome );
		if ( $g->pai_id && null !== $novo_pai && (int) $novo_pai !== (int) $g->pai_id ) {
			$pai = $wpdb->get_row( $wpdb->prepare( "SELECT id, tipo FROM {$t} WHERE id = %d AND carteira_id = %d AND pai_id IS NULL AND ativo = 1", (int) $novo_pai, (int) $carteira_id ) ); // phpcs:ignore
			if ( ! $pai || $pai->tipo !== $g->tipo ) {
				return new WP_Error( 'grupo', 'Esse subgrupo só pode ir para um grupo do mesmo tipo.' );
			}
			$d['pai_id'] = (int) $pai->id;
			$d['ordem']  = 999;
		}
		$wpdb->update( $t, $d, array( 'id' => (int) $id, 'carteira_id' => (int) $carteira_id ) );
		return true;
	}

	/** Sobe ou desce um grupo/subgrupo entre os irmãos (mesmo tipo e mesmo pai); renumera a fila inteira. */
	public static function mover_grupo( $carteira_id, $id, $direcao ) {
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'grupos' );
		$g = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND carteira_id = %d", (int) $id, (int) $carteira_id ) ); // phpcs:ignore
		if ( ! $g ) {
			return;
		}
		$onde  = $g->pai_id ? $wpdb->prepare( 'pai_id = %d', (int) $g->pai_id ) : 'pai_id IS NULL';
		$fila  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE carteira_id = %d AND tipo = %s AND ativo = 1 AND {$onde} ORDER BY ordem, id", (int) $carteira_id, $g->tipo ) ) ); // phpcs:ignore
		$pos   = array_search( (int) $id, $fila, true );
		$outro = false === $pos ? false : $pos + ( 'sobe' === $direcao ? -1 : 1 );
		if ( false === $pos || $outro < 0 || $outro >= count( $fila ) ) {
			return;
		}
		$tmp           = $fila[ $pos ];
		$fila[ $pos ]  = $fila[ $outro ];
		$fila[ $outro ] = $tmp;
		foreach ( $fila as $i => $gid ) {
			$wpdb->update( $t, array( 'ordem' => $i ), array( 'id' => $gid, 'carteira_id' => (int) $carteira_id ) );
		}
	}

	public static function grupos( $carteira_id, $tipo = null, $so_ativos = true ) {
		global $wpdb;
		$sql  = 'SELECT * FROM ' . Carteiraok_DB::tabela( 'grupos' ) . ' WHERE carteira_id = %d' . ( $so_ativos ? ' AND ativo = 1' : '' );
		$args = array( $carteira_id );
		if ( $tipo ) {
			$sql   .= ' AND tipo = %s';
			$args[] = $tipo;
		}
		$todos = $wpdb->get_results( $wpdb->prepare( $sql . ' ORDER BY ordem, id', $args ) ); // phpcs:ignore
		$pais  = array();
		foreach ( $todos as $g ) {
			if ( ! $g->pai_id ) {
				$g->filhos       = array();
				$pais[ $g->id ] = $g;
			}
		}
		foreach ( $todos as $g ) {
			if ( $g->pai_id && isset( $pais[ $g->pai_id ] ) ) {
				$pais[ $g->pai_id ]->filhos[] = $g;
			}
		}
		return array_values( $pais );
	}

	/** Confere se um id (grupo, titular, meio...) pertence à carteira. Devolve o id ou null. */
	public static function da_carteira( $tabela, $id, $carteira_id ) {
		global $wpdb;
		$id = (int) $id;
		if ( $id <= 0 ) {
			return null;
		}
		$ok = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT id FROM ' . Carteiraok_DB::tabela( $tabela ) . ' WHERE id = %d AND carteira_id = %d',
			$id,
			$carteira_id
		) );
		return $ok ? $ok : null;
	}
}
