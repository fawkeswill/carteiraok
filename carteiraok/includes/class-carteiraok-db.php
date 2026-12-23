<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tabelas próprias do plugin e migrações por CARTEIRAOK_DB_VERSION.
 * Dinheiro sempre em centavos (BIGINT). Toda tabela com dado do cliente tem carteira_id.
 */
class Carteiraok_DB {

	public static function tabela( $nome ) {
		global $wpdb;
		return $wpdb->prefix . 'carteiraok_' . $nome;
	}

	public static function ativar() {
		self::criar_tabelas();
		self::criar_papel();
		update_option( 'carteiraok_db_versao', CARTEIRAOK_DB_VERSION, false );
		Carteiraok_Painel::criar_paginas();
	}

	public static function verificar_atualizacao() {
		$antes = (string) get_option( 'carteiraok_db_versao', '0' );
		if ( $antes !== (string) CARTEIRAOK_DB_VERSION ) {
			self::criar_tabelas();
			self::criar_papel();
			if ( version_compare( $antes, '2', '<' ) ) {
				// DB 2: "tipo" de grupos e contas fixas era curto demais para "investimento" (12 letras).
				global $wpdb;
				$wpdb->query( 'UPDATE ' . self::tabela( 'grupos' ) . " SET tipo = 'investimento' WHERE tipo = 'investimen'" ); // phpcs:ignore
				$wpdb->query( 'UPDATE ' . self::tabela( 'recorrentes' ) . " SET tipo = 'investimento' WHERE tipo = 'investimen'" ); // phpcs:ignore
				foreach ( (array) $wpdb->get_col( 'SELECT id FROM ' . self::tabela( 'carteiras' ) ) as $cid ) { // phpcs:ignore
					$tem = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::tabela( 'grupos' ) . " WHERE carteira_id = %d AND tipo = 'investimento'", $cid ) );
					if ( ! $tem ) {
						Carteiraok_Carteira::criar_grupos_padrao( $cid, 'investimento' );
					}
				}
			}
			if ( version_compare( $antes, '4', '<' ) ) {
				// DB 4: capa do site (0.5.0). Criar página precisa do WordPress inteiro carregado (links), então espera o init.
				add_action( 'init', array( 'Carteiraok_Painel', 'criar_paginas' ), 20 );
			}
			update_option( 'carteiraok_db_versao', CARTEIRAOK_DB_VERSION, false );
		}
	}

	/** Função dos clientes: só acessam o painel do Carteiraok. */
	public static function criar_papel() {
		if ( ! get_role( 'carteiraok_cliente' ) ) {
			add_role( 'carteiraok_cliente', 'Cliente Carteiraok', array( 'read' => true, 'carteiraok_acessar' => true ) );
		}
		$admin = get_role( 'administrator' );
		if ( $admin && ! $admin->has_cap( 'carteiraok_acessar' ) ) {
			$admin->add_cap( 'carteiraok_acessar' );
		}
	}

	public static function criar_tabelas() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();

		// A conta da família ou do negócio.
		$t = self::tabela( 'carteiras' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			nome VARCHAR(120) NOT NULL,
			dono_id BIGINT UNSIGNED NOT NULL,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY dono_id (dono_id)
		) {$c};" );

		// Quem acessa cada carteira (até config max_membros).
		$t = self::tabela( 'membros' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			papel VARCHAR(20) NOT NULL DEFAULT 'membro',
			whatsapp VARCHAR(20) NULL,
			avisos TINYINT(1) NOT NULL DEFAULT 1,
			avisos_canal VARCHAR(10) NOT NULL DEFAULT 'whatsapp',
			avisos_hora TINYINT UNSIGNED NOT NULL DEFAULT 8,
			aviso_dia DATE NULL,
			wa_ultima DATETIME NULL,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY carteira_user (carteira_id,user_id),
			KEY user_id (user_id),
			KEY whatsapp (whatsapp)
		) {$c};" );

		// "Quem": pessoa ou empresa a quem o gasto/ganho pertence.
		$t = self::tabela( 'titulares' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			nome VARCHAR(80) NOT NULL,
			tipo VARCHAR(10) NOT NULL DEFAULT 'pessoa',
			cnpj VARCHAR(14) NULL,
			reembolsa TINYINT(1) NOT NULL DEFAULT 0,
			ativo TINYINT(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY carteira_id (carteira_id)
		) {$c};" );

		// Grupos e subgrupos (pai_id); dia_vencimento é o padrão das contas do subgrupo.
		$t = self::tabela( 'grupos' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			pai_id BIGINT UNSIGNED NULL,
			nome VARCHAR(80) NOT NULL,
			tipo VARCHAR(12) NOT NULL DEFAULT 'saida',
			ordem INT NOT NULL DEFAULT 0,
			dia_vencimento TINYINT UNSIGNED NULL,
			ativo TINYINT(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY carteira_pai (carteira_id,pai_id)
		) {$c};" );

		// Meios: banco, cartão ou dinheiro. Do cartão só o final de 4 dígitos.
		$t = self::tabela( 'meios' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			tipo VARCHAR(10) NOT NULL DEFAULT 'banco',
			apelido VARCHAR(60) NOT NULL,
			instituicao VARCHAR(60) NULL,
			final4 CHAR(4) NULL,
			titular_id BIGINT UNSIGNED NULL,
			dia_fechamento TINYINT UNSIGNED NULL,
			dia_vencimento TINYINT UNSIGNED NULL,
			limite_centavos BIGINT NULL,
			saldo_inicial_centavos BIGINT NULL,
			saldo_inicial_data DATE NULL,
			logo VARCHAR(120) NULL,
			ativo TINYINT(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY carteira_id (carteira_id)
		) {$c};" );

		// Contas fixas: geram lançamentos previstos todo mês.
		$t = self::tabela( 'recorrentes' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			descricao VARCHAR(120) NOT NULL,
			tipo VARCHAR(12) NOT NULL DEFAULT 'saida',
			valor_centavos BIGINT NOT NULL DEFAULT 0,
			valor_variavel TINYINT(1) NOT NULL DEFAULT 0,
			dia TINYINT UNSIGNED NOT NULL DEFAULT 10,
			frequencia VARCHAR(10) NOT NULL DEFAULT 'mensal',
			intervalo_unid VARCHAR(8) NULL,
			intervalo_qtd SMALLINT UNSIGNED NULL,
			automatico TINYINT(1) NOT NULL DEFAULT 0,
			percentual DECIMAL(5,2) NULL,
			grupo_id BIGINT UNSIGNED NULL,
			titular_id BIGINT UNSIGNED NULL,
			meio_id BIGINT UNSIGNED NULL,
			inicio DATE NOT NULL,
			fim DATE NULL,
			gerado_ate DATE NULL,
			ativo TINYINT(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (id),
			KEY carteira_id (carteira_id)
		) {$c};" );

		// Pagamento de fatura de cartão: tira do saldo do banco, mas NÃO entra no resultado
		// (as compras já contaram no mês da fatura). competencia = mês da fatura paga.
		$t = self::tabela( 'pagamentos' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			cartao_id BIGINT UNSIGNED NOT NULL,
			banco_id BIGINT UNSIGNED NOT NULL,
			competencia DATE NOT NULL,
			data DATE NOT NULL,
			valor_centavos BIGINT NOT NULL,
			lancado_por BIGINT UNSIGNED NULL,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY carteira_cartao (carteira_id,cartao_id,competencia),
			KEY carteira_banco (carteira_id,banco_id,data)
		) {$c};" );

		// Transferência entre contas da própria pessoa (DB 12): mexe só no saldo das duas contas,
		// nunca em entrou/saiu (Carteiraok_Transferencias).
		$t = self::tabela( 'transferencias' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			de_id BIGINT UNSIGNED NOT NULL,
			para_id BIGINT UNSIGNED NOT NULL,
			data DATE NOT NULL,
			valor_centavos BIGINT NOT NULL,
			descricao VARCHAR(120) NULL,
			origem VARCHAR(10) NOT NULL DEFAULT 'manual',
			lancado_por BIGINT UNSIGNED NULL,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY carteira_data (carteira_id,data)
		) {$c};" );

		// DB 19: orçamento, um limite mensal por grupo ou subgrupo de saída.
		$t = self::tabela( 'orcamentos' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			grupo_id BIGINT UNSIGNED NOT NULL,
			limite_centavos BIGINT NOT NULL,
			criado_em DATETIME NOT NULL,
			atualizado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY um_por_grupo (carteira_id, grupo_id)
		) {$c};" );

		// DB 13: conexões do Claude (conector MCP). Só o hash dos tokens; uma linha por aparelho/conta do Claude.
		$t = self::tabela( 'conectores' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			client_id VARCHAR(40) NOT NULL,
			nome VARCHAR(80) NULL,
			funcoes VARCHAR(200) NULL,
			acesso_hash CHAR(64) NULL,
			acesso_expira DATETIME NULL,
			renovacao_hash CHAR(64) NULL,
			renovacao_expira DATETIME NULL,
			criado_em DATETIME NOT NULL,
			usado_em DATETIME NULL,
			PRIMARY KEY  (id),
			KEY acesso (acesso_hash),
			KEY renovacao (renovacao_hash),
			KEY pessoa (user_id)
		) {$c};" );

		// Categoria pelo lugar (DB 15): tipo "lugar" (palavras → categoria, editável) e "loja" (correção aprendida).
		// DB 18: tipo "nota" = o que a pessoa ensinou ao robô (quando → categoria, cartão/conta e de quem é).
		$t = self::tabela( 'categorias_lugar' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			tipo VARCHAR(8) NOT NULL DEFAULT 'loja',
			chave VARCHAR(80) NOT NULL DEFAULT '',
			nome VARCHAR(120) NOT NULL DEFAULT '',
			palavras VARCHAR(255) NULL,
			grupo_id BIGINT UNSIGNED NULL,
			meio_id BIGINT UNSIGNED NULL,
			titular_id BIGINT UNSIGNED NULL,
			atualizado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY carteira_tipo (carteira_id,tipo,chave)
		) {$c};" );

		// Localização (DB 14): posições do OwnTracks de cada pessoa. registrado_em em UTC (o "tst" do app).
		$t = self::tabela( 'posicoes' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			lat DECIMAL(9,6) NOT NULL,
			lon DECIMAL(9,6) NOT NULL,
			precisao SMALLINT UNSIGNED NULL,
			velocidade SMALLINT UNSIGNED NULL,
			bateria TINYINT UNSIGNED NULL,
			registrado_em DATETIME NOT NULL,
			recebido_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY pessoa_hora (user_id,registrado_em),
			KEY carteira_id (carteira_id)
		) {$c};" );

		// Pendências (DB 14): lugar indicado pelo Claude onde a pessoa pode gastar; o robô pergunta se gastou.
		$t = self::tabela( 'pendencias' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL,
			tipo VARCHAR(40) NOT NULL DEFAULT '',
			estabelecimento VARCHAR(120) NOT NULL DEFAULT '',
			endereco VARCHAR(200) NULL,
			lat DECIMAL(9,6) NULL,
			lon DECIMAL(9,6) NULL,
			grupo_id BIGINT UNSIGNED NULL,
			varios TINYINT(1) NOT NULL DEFAULT 0,
			status VARCHAR(12) NOT NULL DEFAULT 'aberta',
			perguntas TINYINT UNSIGNED NOT NULL DEFAULT 0,
			proxima_em DATETIME NULL,
			lancamentos VARCHAR(255) NULL,
			origem VARCHAR(12) NOT NULL DEFAULT 'claude',
			criado_em DATETIME NOT NULL,
			fechado_em DATETIME NULL,
			PRIMARY KEY  (id),
			KEY pessoa_status (user_id,status),
			KEY carteira_id (carteira_id)
		) {$c};" );

		// Cada entrada ou saída. competencia = mês em que conta no resultado (no cartão, o mês da fatura).
		$t = self::tabela( 'lancamentos' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			tipo VARCHAR(12) NOT NULL DEFAULT 'saida',
			data DATE NOT NULL,
			competencia DATE NOT NULL,
			valor_centavos BIGINT NOT NULL,
			descricao VARCHAR(160) NOT NULL DEFAULT '',
			grupo_id BIGINT UNSIGNED NULL,
			titular_id BIGINT UNSIGNED NULL,
			meio_id BIGINT UNSIGNED NULL,
			parcela TINYINT UNSIGNED NULL,
			parcelas TINYINT UNSIGNED NULL,
			compra_id BIGINT UNSIGNED NULL,
			emprestimo_id BIGINT UNSIGNED NULL,
			recorrente_id BIGINT UNSIGNED NULL,
			reembolsavel TINYINT(1) NOT NULL DEFAULT 0,
			origem VARCHAR(12) NOT NULL DEFAULT 'manual',
			status VARCHAR(12) NOT NULL DEFAULT 'confirmado',
			documento_id BIGINT UNSIGNED NULL,
			lancado_por BIGINT UNSIGNED NULL,
			local_nome VARCHAR(120) NULL,
			local_endereco VARCHAR(200) NULL,
			lat DECIMAL(9,6) NULL,
			lon DECIMAL(9,6) NULL,
			criado_em DATETIME NOT NULL,
			atualizado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY carteira_comp (carteira_id,competencia),
			KEY carteira_meio (carteira_id,meio_id,competencia),
			KEY compra_id (compra_id),
			KEY emprestimo_id (emprestimo_id),
			KEY recorrente_id (recorrente_id)
		) {$c};" );

		// Arquivos recebidos (fatura, extrato, nota). O arquivo é apagado depois de lido.
		$t = self::tabela( 'documentos' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			enviado_por BIGINT UNSIGNED NULL,
			canal VARCHAR(12) NOT NULL DEFAULT 'painel',
			tipo VARCHAR(20) NULL,
			mime VARCHAR(80) NULL,
			hash CHAR(64) NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'recebido',
			resumo MEDIUMTEXT NULL,
			caminho VARCHAR(255) NULL,
			criado_em DATETIME NOT NULL,
			apagado_em DATETIME NULL,
			PRIMARY KEY  (id),
			KEY carteira_id (carteira_id),
			KEY carteira_hash (carteira_id,hash)
		) {$c};" );

		// Uso da IA: custo e limite diário por carteira.
		$t = self::tabela( 'ia_uso' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			carteira_id BIGINT UNSIGNED NOT NULL,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			tipo VARCHAR(30) NOT NULL,
			modelo VARCHAR(60) NOT NULL,
			tokens_entrada INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_saida INT UNSIGNED NOT NULL DEFAULT 0,
			tokens_pensamento INT UNSIGNED NOT NULL DEFAULT 0,
			segundos DECIMAL(6,1) NOT NULL DEFAULT 0,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY carteira_data (carteira_id,criado_em),
			KEY criado_em (criado_em)
		) {$c};" );

		$t = self::tabela( 'log' );
		dbDelta( "CREATE TABLE {$t} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			nivel VARCHAR(10) NOT NULL,
			mensagem TEXT NOT NULL,
			criado_em DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY criado_em (criado_em)
		) {$c};" );
	}
}
