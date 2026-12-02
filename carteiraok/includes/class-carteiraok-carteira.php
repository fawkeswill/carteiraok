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

	public static function criar_grupos_padrao( $carteira_id ) {
		global $wpdb;
		$tabela = Carteiraok_DB::tabela( 'grupos' );
		$ordem  = 0;
		foreach ( self::grupos_padrao() as $tipo => $grupos ) {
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
	public static function adicionar_membro( $carteira_id, $user_id ) {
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
			'criado_em'   => Carteiraok_Util::agora(),
		) );
		return true;
	}
}
