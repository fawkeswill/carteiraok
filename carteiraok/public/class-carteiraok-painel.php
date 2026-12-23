<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Painel do cliente (shortcode [carteiraok_painel]).
 * Abas: mes (padrão), lancar, ano, cartoes, fixas, cadastros, pessoas. Endereço: ?aba=...&mes=AAAA-MM.
 * Tudo é montado no servidor; formulários vão para admin-post.php (action carteiraok_acao + faz=...).
 * Toda leitura e gravação usa a carteira do usuário conectado, nunca um id vindo do navegador.
 */
class Carteiraok_Painel {

	const ABAS = array(
		'mes'       => 'Mês',
		'lancar'    => '+ Lançar',
		'ano'       => 'Ano',
		'destino'   => 'Para onde vai',
		'orcamento' => 'Orçamento',
		'cartoes'   => 'Cartões',
		'fixas'     => 'Fixas',
		'historico' => 'Histórico',
		'cadastros' => 'Cadastros',
		'pessoas'   => 'Pessoas',
		'conta'     => 'Minha conta',
		'ajuda'     => 'Ajuda',
	);

	const NOMES_MES = array( 1 => 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez' );

	public static function iniciar() {
		add_shortcode( 'carteiraok_painel', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_carteiraok_acao', array( __CLASS__, 'acao' ) );
		add_action( 'wp_ajax_carteiraok_grupo_novo', array( __CLASS__, 'ajax_grupo_novo' ) );
		add_action( 'wp_ajax_carteiraok_rapido', array( __CLASS__, 'ajax_rapido' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'registrar' ) );
	}

	public static function registrar() {
		wp_register_style( 'carteiraok', CARTEIRAOK_URL . 'public/carteiraok.css', array(), CARTEIRAOK_VERSION );
		wp_register_script( 'carteiraok', CARTEIRAOK_URL . 'public/carteiraok.js', array(), CARTEIRAOK_VERSION, true );
	}

	public static function url( $args = array() ) {
		$id  = (int) Carteiraok_Util::config( 'pagina_painel_id' );
		$url = $id ? get_permalink( $id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/** Cria as páginas Entrar e Minha carteira na ativação, se ainda não existem. */
	public static function criar_paginas() {
		$paginas = array(
			'pagina_entrar_id' => array( 'Entrar', 'entrar', '[carteiraok_entrar]' ),
			'pagina_painel_id' => array( 'Minha carteira', 'minha-carteira', '[carteiraok_painel]' ),
			'pagina_inicio_id' => array( 'Carteiraok', 'inicio', '[carteiraok_inicio]' ),
		);
		$novos = array();
		foreach ( $paginas as $chave => $p ) {
			$id = (int) Carteiraok_Util::config( $chave );
			if ( $id && get_post_status( $id ) ) {
				continue;
			}
			$id = wp_insert_post( array(
				'post_title'   => $p[0],
				'post_name'    => $p[1],
				'post_content' => $p[2],
				'post_status'  => 'publish',
				'post_type'    => 'page',
			) );
			if ( $id && ! is_wp_error( $id ) ) {
				$novos[ $chave ] = (int) $id;
			}
		}
		if ( $novos ) {
			Carteiraok_Util::salvar_config( $novos );
		}
		// Capa como página inicial, se o site ainda mostra a lista de posts.
		$capa = (int) Carteiraok_Util::config( 'pagina_inicio_id' );
		if ( $capa && 'posts' === get_option( 'show_on_front' ) ) {
			update_option( 'show_on_front', 'page' );
			update_option( 'page_on_front', $capa );
		}
	}

	/* ---------------- Formatação ---------------- */

	private static function rotulo_mes( $mes, $com_ano = true ) {
		$ts = strtotime( $mes );
		return self::NOMES_MES[ (int) gmdate( 'n', $ts ) ] . ( $com_ano ? '/' . gmdate( 'y', $ts ) : '' );
	}

	private static function nome_mes_longo( $mes ) {
		$longos = array( 1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro' );
		$ts     = strtotime( $mes );
		return $longos[ (int) gmdate( 'n', $ts ) ] . ' de ' . gmdate( 'Y', $ts );
	}

	private static function m( $centavos ) {
		return esc_html( Carteiraok_Util::moeda( $centavos ) );
	}

	/** Valor para as grades do Ano e dos Cartões: sem "R$", com centavos (pedido do dono, 17/12/2026). */
	private static function curto( $centavos ) {
		if ( ! $centavos ) {
			return '';
		}
		return esc_html( number_format( $centavos / 100, 2, ',', '.' ) );
	}

	private static function form_inicio( $faz, $classe = 'cok-form', $com_arquivo = false ) {
		return '<form class="' . esc_attr( $classe ) . '" method="post"' . ( $com_arquivo ? ' enctype="multipart/form-data"' : '' ) . ' action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="carteiraok_acao"><input type="hidden" name="faz" value="' . esc_attr( $faz ) . '">'
			. wp_nonce_field( 'carteiraok_' . $faz, '_cok', true, false );
	}

	/** <select> de grupos com subgrupos (optgroup), filtrado por tipo pelo JS via data-tipo. */
	private static function select_grupos( $carteira_id, $nome, $atual = 0 ) {
		$h = '<select name="' . esc_attr( $nome ) . '" class="cok-grupos"><option value="">— escolha —</option>';
		foreach ( Carteiraok_Lancamentos::TIPOS as $tipo ) {
			foreach ( Carteiraok_Carteira::grupos( $carteira_id, $tipo ) as $g ) {
				$h .= '<optgroup data-tipo="' . esc_attr( $tipo ) . '" data-id="' . (int) $g->id . '" label="' . esc_attr( $g->nome ) . '">';
				if ( ! $g->filhos ) {
					$h .= '<option value="' . (int) $g->id . '"' . selected( $atual, $g->id, false ) . '>' . esc_html( $g->nome ) . '</option>';
				}
				foreach ( $g->filhos as $f ) {
					$h .= '<option value="' . (int) $f->id . '"' . selected( $atual, $f->id, false ) . '>' . esc_html( $f->nome ) . '</option>';
				}
				$h .= '</optgroup>';
			}
		}
		return $h . '<option value="novo" data-novo="1">＋ Criar grupo novo…</option></select>';
	}

	private static function select_titulares( $carteira_id, $nome, $atual = 0 ) {
		$h     = '<select name="' . esc_attr( $nome ) . '">';
		$lista = Carteiraok_Carteira::titulares( $carteira_id );
		if ( ! $atual ) {
			// Sem escolha anterior: já vem marcada a pessoa que está lançando.
			$atual = Carteiraok_Rapido::titular_da_pessoa( $carteira_id, get_current_user_id() );
		}
		foreach ( $lista as $t ) {
			$h .= '<option value="' . (int) $t->id . '"' . ( $t->reembolsa ? ' data-reembolsa="1"' : '' ) . selected( $atual, $t->id, false ) . '>' . esc_html( $t->nome ) . ( 'empresa' === $t->tipo ? ' (empresa)' : '' ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function select_meios( $carteira_id, $nome, $atual = 0, $sem_cartao = false ) {
		$h = '<select name="' . esc_attr( $nome ) . '" class="cok-meios"><option value="" data-tipo="">— não informar —</option>';
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			if ( $sem_cartao && 'cartao' === $m->tipo ) {
				continue;
			}
			$h .= '<option value="' . (int) $m->id . '" data-tipo="' . esc_attr( $m->tipo ) . '"' . selected( $atual, $m->id, false ) . '>' . esc_html( self::nome_meio( $m ) ) . '</option>';
		}
		return $h . '</select>';
	}

	/** Banco reconhecido do meio (arquivo da logo) ou ''. */
	public static function banco_do_meio( $m ) {
		return Carteiraok_Logos::banco( $m );
	}

	/** Logo do banco (ou o ícone do tipo) para pôr antes do nome. */
	private static function icone_meio( $m, $px = 22 ) {
		$u = Carteiraok_Logos::url( $m );
		if ( $u ) {
			return '<img class="cok-logo-banco" src="' . esc_url( $u ) . '" width="' . (int) $px . '" height="' . (int) $px . '" alt="" loading="lazy">';
		}
		$icone = array( 'cartao' => '💳', 'banco' => '🏦', 'dinheiro' => '💵' );
		return '<span class="cok-emoji-meio" aria-hidden="true">' . ( $icone[ $m->tipo ] ?? '' ) . '</span>';
	}

	/** Escolha do banco com as logos + logo própria. $m = meio sendo editado (ou null no cadastro). */
	private static function escolher_banco( $m = null ) {
		$atual = $m ? ( isset( Carteiraok_Logos::BANCOS[ (string) $m->instituicao ] ) || 'outro' === $m->instituicao ? (string) $m->instituicao : Carteiraok_Logos::banco( $m ) ) : '';
		$h = '<div class="cok-so-instituicao"' . ( $m && 'dinheiro' === $m->tipo ? ' hidden' : '' ) . '><span class="cok-rotulo">Banco</span><div class="cok-bancos-lista">';
		foreach ( Carteiraok_Logos::BANCOS as $arq => $nome ) {
			$h .= '<label class="cok-banco-op"><input type="radio" name="instituicao" value="' . esc_attr( $arq ) . '" data-nome="' . esc_attr( $nome ) . '"' . checked( $atual, $arq, false ) . '><img src="' . esc_url( Carteiraok_Logos::url_banco( $arq ) ) . '" width="36" height="36" alt="" loading="lazy"><span>' . esc_html( $nome ) . '</span></label>';
		}
		$h .= '<label class="cok-banco-op"><input type="radio" name="instituicao" value="outro"' . checked( $atual, 'outro', false ) . '><span class="cok-banco-outro" aria-hidden="true">🏦</span><span>Outro</span></label></div>';
		$h .= '<label>Logo própria (opcional) <input type="file" name="logo" accept="image/png,image/jpeg,image/webp"></label>';
		if ( $m && ! empty( $m->logo ) ) {
			$h .= '<label class="cok-check"><input type="checkbox" name="tirar_logo" value="1"> Tirar a logo que enviei</label>';
		}
		$h .= '<p class="cok-nota">Não achou o seu? Escolha "Outro" e envie a logo (PNG ou JPG, até 2 MB). A logo enviada vale só para a sua carteira.</p></div>';
		return $h;
	}

	/** Nome com a logo, para listas em HTML (não usar dentro de <option>). */
	private static function nome_meio_html( $m ) {
		return '<span class="cok-nome-meio">' . self::icone_meio( $m ) . esc_html( $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' ) ) . '</span>';
	}

	private static function nome_meio( $m ) {
		$icone = array( 'cartao' => '💳', 'banco' => '🏦', 'dinheiro' => '💵' );
		return ( $icone[ $m->tipo ] ?? '' ) . ' ' . $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' );
	}

	/* ---------------- Tela ---------------- */

	public static function shortcode() {
		nocache_headers();
		wp_enqueue_style( 'carteiraok' );
		wp_enqueue_script( 'carteiraok' );
		if ( is_user_logged_in() ) {
			wp_localize_script( 'carteiraok', 'CarteiraokGrupo', array( 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'carteiraok_grupo_novo' ) ) );
		}
		if ( ! is_user_logged_in() ) {
			return '<div class="cok"><div class="cok-caixa"><p>Entre para ver a sua carteira.</p><p><a class="cok-botao" href="' . esc_url( Carteiraok_Conta::url() ) . '">Entrar</a> <a class="cok-botao cok-claro" href="' . esc_url( Carteiraok_Conta::url( array( 'aba' => 'criar' ) ) ) . '">Criar conta</a></p></div></div>';
		}
		if ( ! current_user_can( 'carteiraok_acessar' ) ) {
			return '<div class="cok"><div class="cok-caixa"><p>Esta conta não tem acesso ao Carteiraok.</p></div></div>';
		}
		$uid = get_current_user_id();
		$cid = Carteiraok_Carteira::da_pessoa( $uid );
		if ( ! $cid ) {
			$cid = Carteiraok_Carteira::criar( $uid ); // administrador testando, ou conta antiga sem carteira
		}
		$g   = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$aba = isset( $g['aba'] ) && ( isset( self::ABAS[ $g['aba'] ] ) || in_array( $g['aba'], array( 'conferir', 'editar' ), true ) ) ? $g['aba'] : 'mes';
		$mes = ( isset( $g['mes'] ) && preg_match( '/^\d{4}-\d{2}$/', (string) $g['mes'] ) ) ? $g['mes'] . '-01' : Carteiraok_Util::agora( 'Y-m-01' );
		// Fixas: gera até o mês (ou dezembro do ano) aberto, para aparecerem em qualquer mês/ano futuro.
		$ate = $mes;
		if ( 'ano' === $aba && isset( $g['ano'] ) ) {
			$ate = max( 2000, min( 2100, (int) $g['ano'] ) ) . '-12-01';
		} elseif ( 'ano' === $aba ) {
			$ate = Carteiraok_Util::somar_meses( self::inicio_ano( $g ), 12 );
		}
		Carteiraok_Lancamentos::gerar_fixas( $cid, $ate );

		$h = '<div class="cok cok-painel">' . Carteiraok_Manutencao::faixa();
		$h .= '<header class="cok-topo">' . Carteiraok_Tela::logo()
			. '<div class="cok-topo-acoes">'
			. ( 'mes' === $aba ? self::nav_mes_pilula( $mes ) : '' )
			. '<button type="button" class="cok-olho" aria-pressed="false" aria-label="Ocultar ou mostrar valores" title="Ocultar ou mostrar valores">'
			. '<span class="cok-olho-ver">' . self::icone( 'olho' ) . '</span>'
			. '<span class="cok-olho-off">' . self::icone( 'olho-off' ) . '</span>'
			. '</button>'
			. '<a class="cok-sair" href="' . esc_url( wp_logout_url( Carteiraok_Conta::url() ) ) . '">Sair</a>'
			. '</div></header>';
		$h .= '<nav class="cok-abas">';
		foreach ( self::ABAS as $k => $rotulo ) {
			$h .= '<a class="' . ( $k === $aba || ( 'conferir' === $aba && 'lancar' === $k ) ? 'ativa' : '' ) . ( 'lancar' === $k ? ' cok-aba-lancar' : '' ) . '" href="' . esc_url( self::url( array( 'aba' => $k ) ) ) . '">' . esc_html( $rotulo ) . '</a>';
		}
		$h .= '</nav>';
		$h .= self::menu_baixo( $aba );

		if ( ! empty( $g['ok'] ) ) {
			$h .= '<div class="cok-caixa cok-ok"><p>' . esc_html( self::mensagem( (string) $g['ok'] ) ) . '</p></div>';
		}
		if ( ! empty( $g['erro'] ) ) {
			$h .= '<div class="cok-caixa cok-erro"><p>' . esc_html( self::mensagem( (string) $g['erro'] ) ) . '</p></div>';
		}
		if ( 'mes' === $aba ) {
			$h .= Carteiraok_Ajuda::guia( $uid, ! empty( $g['guia'] ) );
			$h .= Carteiraok_Ajuda::cartao_mes( $cid, $uid, self::form_inicio( 'esconder_passos', '' ) );
		}

		switch ( $aba ) {
			case 'lancar':
				$h .= self::aba_lancar( $cid );
				break;
			case 'editar':
				$h .= self::aba_editar( $cid, (int) ( $g['id'] ?? 0 ), 'historico' === ( $g['de'] ?? '' ) );
				break;
			case 'conferir':
				$h .= self::aba_conferir( $cid, (int) ( $g['doc'] ?? 0 ), isset( $g['meio'] ) ? (int) $g['meio'] : null, isset( $g['comp'] ) ? (string) $g['comp'] : '', isset( $g['ajuste'] ) && '' !== $g['ajuste'] ? (int) $g['ajuste'] : null );
				break;
			case 'ano':
				if ( isset( $g['ano'] ) ) {
					$h .= self::aba_ano( $cid, max( 2000, min( 2100, (int) $g['ano'] ) ) );
				} else {
					$h .= self::aba_ano( $cid, 0, self::inicio_ano( $g ) );
				}
				break;
			case 'destino':
				$h .= self::aba_destino( $cid, (string) ( $g['de'] ?? '' ), (string) ( $g['ate'] ?? '' ) );
				break;
			case 'cartoes':
				$h .= self::aba_cartoes( $cid, $mes, isset( $g['cartao'] ) ? (int) $g['cartao'] : 0 );
				break;
			case 'fixas':
				$h .= self::aba_fixas( $cid );
				break;
			case 'historico':
				$h .= self::aba_historico( $cid, $g );
				break;
			case 'cadastros':
				$h .= self::aba_cadastros( $cid );
				break;
			case 'pessoas':
				$h .= self::aba_pessoas( $cid, $uid );
				break;
			case 'conta':
				$h .= self::aba_conta( $cid, $uid );
				break;
			case 'orcamento':
				$h .= self::aba_orcamento( $cid, $uid, $mes );
				break;
			case 'ajuda':
				$h .= Carteiraok_Ajuda::aba( $cid, $uid );
				break;
			default:
				$h .= self::aba_mes( $cid, $mes );
		}
		if ( in_array( $aba, array( 'lancar', 'editar', 'fixas' ), true ) ) {
			$h .= self::dicas_json( $cid );
		}
		return $h . '</div>';
	}

	/** Abas que ficam no "Mais" do menu de baixo (celular). */
	const MAIS = array( 'orcamento', 'historico', 'fixas', 'destino', 'cadastros', 'pessoas', 'conta', 'ajuda' );

	/** Ícones simples (traço) do menu de baixo e do topo. */
	private static function icone( $nome ) {
		$d = array(
			'mes'      => '<rect x="3.5" y="5" width="17" height="15.5" rx="3"/><path d="M3.5 10h17M8 3v4M16 3v4"/>',
			'cartoes'  => '<rect x="2.5" y="5.5" width="19" height="13" rx="2.5"/><path d="M2.5 10h19M6.5 15h4"/>',
			'lancar'   => '<path d="M12 5v14M5 12h14"/>',
			'ano'      => '<path d="M4 20V10M9.33 20V4M14.67 20v-7M20 20V8"/>',
			'mais'     => '<circle cx="5.5" cy="12" r="1.3"/><circle cx="12" cy="12" r="1.3"/><circle cx="18.5" cy="12" r="1.3"/>',
			'olho'     => '<path d="M2 12s3.8-6.5 10-6.5S22 12 22 12s-3.8 6.5-10 6.5S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
			'olho-off' => '<path d="M3 3l18 18M10.6 10.6a3 3 0 0 0 4.2 4.2M9.9 5.2A10.7 10.7 0 0 1 12 5.5c6.2 0 10 6.5 10 6.5a17.7 17.7 0 0 1-3.3 4.1M6.6 6.6C3.9 8.4 2 12 2 12s3.8 6.5 10 6.5c1.5 0 2.8-.3 4-.8"/>',
			'seta'     => '<path d="M9 6l6 6-6 6"/>',
		);
		$tam = 'seta' === $nome ? 18 : ( in_array( $nome, array( 'olho', 'olho-off' ), true ) ? 19 : 24 );
		return '<svg viewBox="0 0 24 24" width="' . $tam . '" height="' . $tam . '" fill="none" stroke="currentColor" stroke-width="' . ( 'lancar' === $nome ? '2.6' : '1.9' ) . '" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d[ $nome ] . '</svg>';
	}

	/**
	 * Menu fixo embaixo, só no celular (no computador ficam as abas de cima):
	 * Mês · Cartões · + (Lançar) · Ano · Mais (Histórico, Fixas, Para onde vai, Cadastros, Pessoas, Minha conta, Sair).
	 */
	private static function menu_baixo( $aba ) {
		$ativa = 'conferir' === $aba ? 'lancar' : ( 'editar' === $aba ? 'mes' : $aba );
		$item  = function ( $k, $rotulo ) use ( $ativa ) {
			return '<a class="cok-baixo-item' . ( 'lancar' === $k ? ' cok-baixo-mais-um' : '' ) . ( $k === $ativa ? ' ativa' : '' ) . '" href="' . esc_url( self::url( array( 'aba' => $k ) ) ) . '"' . ( $k === $ativa ? ' aria-current="page"' : '' ) . '>'
				. ( 'lancar' === $k ? '<span class="cok-baixo-bola">' . self::icone( 'lancar' ) . '</span>' : self::icone( $k ) ) . '<span>' . esc_html( $rotulo ) . '</span></a>';
		};
		$h  = '<nav class="cok-baixo" aria-label="Menu">';
		$h .= $item( 'mes', 'Mês' ) . $item( 'cartoes', 'Cartões' ) . $item( 'lancar', 'Lançar' ) . $item( 'ano', 'Ano' );
		$h .= '<details class="cok-baixo-mais' . ( in_array( $ativa, self::MAIS, true ) ? ' ativa' : '' ) . '"><summary class="cok-baixo-item">' . self::icone( 'mais' ) . '<span>Mais</span></summary>';
		$h .= '<div class="cok-folha" role="menu"><span class="cok-folha-alca" aria-hidden="true"></span>';
		foreach ( self::MAIS as $k ) {
			$h .= '<a role="menuitem" class="' . ( $k === $ativa ? 'ativa' : '' ) . '" href="' . esc_url( self::url( array( 'aba' => $k ) ) ) . '">' . esc_html( self::ABAS[ $k ] ) . '<span aria-hidden="true">›</span></a>';
		}
		$h .= '<a role="menuitem" class="cok-folha-sair" href="' . esc_url( wp_logout_url( Carteiraok_Conta::url() ) ) . '">Sair</a></div></details>';
		return $h . '</nav>';
	}

	private static function mensagem( $codigo ) {
		$msgs = array(
			'lancado'     => 'Lançado.',
			'repete'      => 'Lançado e guardado em Fixas: nos próximos meses aparece sozinho.',
			'parcelado'   => 'Compra lançada em parcelas nos próximos meses.',
			'apagado'     => 'Apagado.',
			'confirmado'  => 'Confirmado como pago.',
			'pago'        => 'Fatura marcada como paga. O valor saiu do saldo do banco.',
			'salvo'       => 'Salvo.',
			'transferido' => 'Transferência registrada. Saiu do saldo de uma conta e entrou no da outra (não conta como gasto nem como ganho).',
			'senha'       => 'Senha trocada.',
			'chave'       => 'Compras do celular ligadas. Copie a chave abaixo para o Atalhos.',
			'local'         => 'Localização ligada. Agora configure o OwnTracks no celular com os dados abaixo.',
			'local_senha'   => 'Senha nova do OwnTracks criada. Troque no app: a antiga não funciona mais.',
			'local_off'     => 'Localização desligada. Nada novo é gravado e os assistentes não veem mais onde você está.',
			'local_apagado' => 'Histórico de localização apagado.',
			'claude'      => 'Assistente removido. Ele não acessa mais a sua carteira.',
			'ia_ligada'   => 'Acesso dos assistentes ligado.',
			'ia_desligada' => 'Todos os assistentes foram desligados. Nenhum entra na sua carteira.',
			'ia_funcoes'  => 'Funções salvas. Já valem na próxima pergunta (alguns assistentes só atualizam a lista ao reconectar).',
			'ia_chave'    => 'Chave criada. Copie agora: ela não aparece de novo.',
			'desligado'   => 'Compras do celular desligadas. A chave antiga não funciona mais.',
			'convite'     => 'Convite criado. Mande o link para a outra pessoa.',
			'descartado'  => 'Leitura descartada. Nada foi lançado.',
			'permissao'   => 'Só o dono da carteira pode fazer isso.',
			'invalido'    => 'Não foi possível fazer isso.',
		);
		if ( isset( $msgs[ $codigo ] ) ) {
			return $msgs[ $codigo ];
		}
		$t = get_transient( 'carteiraok_msg_' . preg_replace( '/[^a-z0-9]/', '', $codigo ) );
		return $t ? (string) $t : 'Pronto.';
	}

	/* ---------------- Aba Mês ---------------- */

	private static function nav_mes( $aba, $mes, $extra = array() ) {
		$ant = substr( Carteiraok_Util::somar_meses( $mes, -1 ), 0, 7 );
		$pro = substr( Carteiraok_Util::somar_meses( $mes, 1 ), 0, 7 );
		return '<div class="cok-navmes"><a href="' . esc_url( self::url( array( 'aba' => $aba, 'mes' => $ant ) + $extra ) ) . '" aria-label="Mês anterior">‹</a><strong>' . esc_html( self::nome_mes_longo( $mes ) ) . '</strong><a href="' . esc_url( self::url( array( 'aba' => $aba, 'mes' => $pro ) + $extra ) ) . '" aria-label="Próximo mês">›</a></div>';
	}

	/** Pílula compacta de mês no cabeçalho da aba Mês (ex.: ‹ Dez 26 ›). */
	private static function nav_mes_pilula( $mes ) {
		$ant = substr( Carteiraok_Util::somar_meses( $mes, -1 ), 0, 7 );
		$pro = substr( Carteiraok_Util::somar_meses( $mes, 1 ), 0, 7 );
		$ts  = strtotime( $mes );
		$rot = ucfirst( self::NOMES_MES[ (int) gmdate( 'n', $ts ) ] ) . ' ' . gmdate( 'y', $ts );
		return '<div class="cok-navmes-pilula" aria-label="Escolher mês">'
			. '<a href="' . esc_url( self::url( array( 'aba' => 'mes', 'mes' => $ant ) ) ) . '" aria-label="Mês anterior">‹</a>'
			. '<span>' . esc_html( $rot ) . '</span>'
			. '<a href="' . esc_url( self::url( array( 'aba' => 'mes', 'mes' => $pro ) ) ) . '" aria-label="Próximo mês">›</a>'
			. '</div>';
	}

	/** Rótulo de grupo/banco/cartão nas linhas do Mês: ícone circular 34px + nome (e subtítulo opcional). */
	private static function meio_grupo_html( $meio, $nome, $sub = '' ) {
		if ( $meio ) {
			$ic    = '<span class="cok-linha-ic">' . self::icone_meio( $meio, 34 ) . '</span>';
			$titulo = esc_html( $meio->apelido ) . ( $meio->final4 ? ' <span class="cok-final4">•' . esc_html( $meio->final4 ) . '</span>' : '' );
		} else {
			$ic    = '<span class="cok-linha-ic"><span class="cok-linha-letra cok-letra-grupo" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) $nome, 0, 1 ) ) ) . '</span></span>';
			$titulo = esc_html( $nome );
		}
		return '<span class="cok-meio-nome">' . $ic . '<span class="cok-meio-txt"><span class="cok-meio-tit">' . $titulo . '</span>' . ( $sub ? '<small>' . $sub . '</small>' : '' ) . '</span></span>';
	}

	private static function aba_mes( $cid, $mes ) {
		self::$cid_tela = (int) $cid;
		$r  = Carteiraok_Lancamentos::resumo_mes( $cid, $mes );
		$en = Carteiraok_Lancamentos::saidas_por_meio( $cid, array( $mes ), 'entrada' );
		$sm = Carteiraok_Lancamentos::saidas_por_meio( $cid, array( $mes ) );
		$pg = Carteiraok_Lancamentos::pagos( $cid, $mes, $mes );
		$h  = '<div class="cok-conteudo" data-mes="' . esc_attr( substr( $mes, 0, 7 ) ) . '">';
		$h .= self::topo_mes( $cid, $mes, $r );

		// Contas previstas a confirmar (fora do cartão): aparecem logo abaixo do resumo para dar baixa rápido.
		$prev = array_filter( Carteiraok_Lancamentos::do_mes( $cid, $mes ), function ( $l ) {
			return 'previsto' === $l->status && ! ( $l->meio_tipo === 'cartao' );
		} );
		if ( $prev ) {
			$h .= '<div class="cok-secao-topo"><h3>Contas a confirmar</h3><span class="cok-secao-dica">Arraste ou toque</span></div>';
			$h .= '<div class="cok-cartao cok-cartao-lista"><ul class="cok-itens cok-lista-curta">';
			foreach ( $prev as $l ) {
				$h .= self::linha_lanc( $l, $mes, array( gmdate( 'd/m', strtotime( $l->data ) ), $l->grupo ) );
			}
			$h .= '</ul></div>';
		}

		// 1) Entradas agrupadas em um único cartão branco.
		$h .= '<h3>Entradas</h3><div class="cok-cartao cok-meios-mes">';
		if ( ! $en['meios'] ) {
			$h .= '<p class="cok-nota cok-vazio-card">Nenhuma entrada neste mês.</p>';
		}
		foreach ( $en['meios'] as $k => $o ) {
			$h .= '<details class="cok-det cok-meio-mes" data-k="e' . esc_attr( $k ) . '"><summary>'
				. self::meio_grupo_html( $o['meio'], $o['nome'] )
				. '<span class="cok-meio-dir"><strong class="cok-pos cok-val">' . self::m( $o['meses'][ $mes ] ) . '</strong><span class="cok-chev">' . self::icone( 'seta' ) . '</span></span></summary>'
				. self::lista_curta( $en['itens'][ 'entrada|' . $k . '|' . $mes ] ?? array(), $mes, true ) . '</details>';
		}
		$h .= '<div class="cok-total-linha"><span>Total de entradas</span><strong class="cok-pos cok-val">' . self::m( $r['entrada'] ) . '</strong></div></div>';

		// 2) Saídas agrupadas em um único cartão branco (cartões + grupos).
		$h .= '<h3>Saídas</h3><div class="cok-cartao cok-meios-mes">';
		if ( ! $sm['meios'] ) {
			$h .= '<p class="cok-nota cok-vazio-card">Nenhuma saída neste mês.</p>';
		}
		foreach ( $sm['meios'] as $k => $o ) {
			$v    = (int) $o['meses'][ $mes ];
			$meio = $o['meio'];
			$sub  = '';
			if ( $meio && 'cartao' === $meio->tipo ) {
				$mid  = (int) $meio->id;
				$pago = $pg[ $mid ][ $mes ] ?? 0;
				$sub  = ( $meio->dia_vencimento ? 'vence dia ' . (int) $meio->dia_vencimento : 'fatura' )
					. ( $v > 0 && $pago >= $v ? ' · <span class="cok-tag cok-tag-paga">paga ✓</span>' : ( $v > 0 ? ' · <a class="cok-tag cok-tag-acao" href="' . esc_url( self::url( array( 'aba' => 'cartoes', 'cartao' => $mid, 'mes' => substr( $mes, 0, 7 ) ) ) . '#pagar' ) . '">' . ( $pago ? 'Falta ' . self::m( $v - $pago ) : 'Paguei' ) . '</a>' : '' ) );
			}
			$h .= '<details class="cok-det cok-meio-mes" data-k="s' . esc_attr( $k ) . '"><summary>'
				. self::meio_grupo_html( $meio, $o['nome'], $sub )
				. '<span class="cok-meio-dir"><strong class="cok-val">' . self::m( $v ) . '</strong><span class="cok-chev">' . self::icone( 'seta' ) . '</span></span></summary>'
				. self::lista_curta( $sm['itens'][ 'saida|' . $k . '|' . $mes ] ?? array(), $mes, (bool) $meio ) . '</details>';
		}
		$h .= '<div class="cok-total-linha"><span>Total de saídas</span><strong class="cok-val">' . self::m( $r['saida'] ) . '</strong></div></div>';

		// 3) Detalhes do resultado (investimento e previstos).
		if ( $r['investimento'] || $r['previsto_saida'] ) {
			$h .= '<div class="cok-resultado-mes">';
			if ( $r['investimento'] ) {
				$h .= '<div class="cok-cartao"><div class="cok-total-linha"><span>Investido</span><strong class="cok-val">' . self::m( $r['investimento'] ) . '</strong></div>'
					. '<div class="cok-total-linha cok-resultado ' . ( $r['sobra_pos_invest'] >= 0 ? 'cok-sobrou' : 'cok-faltou' ) . '"><span>Resultado depois de investir</span><strong class="cok-val">' . self::m( $r['sobra_pos_invest'] ) . '</strong></div></div>';
			}
			if ( $r['previsto_saida'] ) {
				$h .= '<p class="cok-nota">Das saídas, <span class="cok-val">' . self::m( $r['previsto_saida'] ) . '</span> ainda são previstas (fixas ou parcelas), não confirmadas.</p>';
			}
			$h .= '</div>';
		}

		// 4) A receber de volta: só aparece quando houver valor marcado no mês.
		if ( $sm['receber'] ) {
			$h .= '<h3>A receber de volta</h3><div class="cok-cartao cok-meios-mes">';
			$h .= '<details class="cok-det cok-meio-mes cok-receber" data-k="receber"><summary>'
				. self::meio_grupo_html( null, 'Total a receber', 'já contado nas saídas' )
				. '<span class="cok-meio-dir"><strong class="cok-val">' . self::m( $sm['receber_total'][ $mes ] ) . '</strong><span class="cok-chev">' . self::icone( 'seta' ) . '</span></span></summary><div class="cok-meios-mes cok-meios-sub">';
			foreach ( $sm['receber'] as $tid => $rc ) {
				$h .= '<details class="cok-det cok-meio-mes" data-k="r' . (int) $tid . '"><summary>'
					. self::meio_grupo_html( null, $rc['nome'] )
					. '<span class="cok-meio-dir"><strong class="cok-val">' . self::m( $rc['meses'][ $mes ] ) . '</strong><span class="cok-chev">' . self::icone( 'seta' ) . '</span></span></summary>'
					. self::lista_curta( $sm['itens'][ 'receber|t' . (int) $tid . '|' . $mes ] ?? array(), $mes, false ) . '</details>';
			}
			$h .= '</div></details></div>';
		}

		// Saldos nos bancos hoje, agrupados em um cartão branco.
		$saldos = Carteiraok_Carteira::saldos( $cid );
		if ( $saldos ) {
			$total = 0;
			$h    .= '<h3>Nos bancos hoje</h3><div class="cok-cartao"><ul class="cok-itens cok-saldos">';
			foreach ( $saldos as $s ) {
				$total += $s[1];
				$h     .= '<li><span class="cok-meio-nome"><span class="cok-linha-ic">' . self::icone_meio( $s[0], 30 ) . '</span><span class="cok-meio-tit">' . esc_html( $s[0]->apelido . ( $s[0]->final4 ? ' •' . $s[0]->final4 : '' ) ) . '</span></span><strong class="cok-val' . ( $s[1] < 0 ? ' cok-neg' : '' ) . '">' . self::m( $s[1] ) . '</strong></li>';
			}
			$h .= '</ul>';
			if ( count( $saldos ) > 1 ) {
				$h .= '<div class="cok-total-linha"><span>Saldo total</span><strong class="cok-val' . ( $total < 0 ? ' cok-neg' : '' ) . '">' . self::m( $total ) . '</strong></div>';
			}
			$h .= '</div>';
		}
		$h .= self::caixa_transferencias( $cid, $mes );
		$h .= '<p class="cok-nota cok-rodape-mes">Para onde foi o dinheiro: <a href="' . esc_url( self::url( array( 'aba' => 'destino', 'de' => substr( $mes, 0, 7 ), 'ate' => substr( $mes, 0, 7 ) ) ) ) . '">Para onde vai</a>.</p>';
		return $h . self::folha_lanc( $mes ) . '</div>';
	}

	/**
	 * Topo do Mês no estilo assinatura da marca: cartão azul degradê com Sobrou (ou Faltou) grande,
	 * barrinha de uso das entradas, Entrou e Saiu integrados e, logo abaixo, o cartão Comprometido nos cartões.
	 */
	private static function topo_mes( $cid, $mes, array $r ) {
		$sobra = (int) $r['sobra'];
		$pos   = $sobra >= 0;
		$nome  = mb_strtolower( strtok( self::nome_mes_longo( $mes ), ' ' ) );
		$fmt   = number_format( abs( $sobra ) / 100, 2, ',', '.' );
		$parte = explode( ',', $fmt );
		$reais = $parte[0] ?? '0';
		$cents = $parte[1] ?? '00';
		$ent   = (int) $r['entrada'];
		$sai   = (int) $r['saida'];
		$pct   = $ent > 0 ? min( 100, (int) round( ( $sai / $ent ) * 100 ) ) : 0;

		$h  = '<section class="cok-heroi cok-heroi-marca' . ( $pos ? '' : ' cok-heroi-neg' ) . '" aria-label="Resumo do mês">';
		$h .= '<div class="cok-heroi-topo">'
			. '<p class="cok-heroi-rotulo">' . ( $pos ? 'Sobrou' : 'Faltou' ) . ' em ' . esc_html( $nome ) . '</p>'
			. '<span class="cok-heroi-selo">' . ( $pos ? 'No azul' : 'Acima das entradas' ) . '</span>'
			. '</div>';
		$h .= '<p class="cok-heroi-valor cok-val">'
			. '<span class="cok-heroi-rs">R$</span>'
			. '<strong>' . esc_html( $reais ) . '</strong>'
			. '<span class="cok-heroi-cent">,' . esc_html( $cents ) . '</span>'
			. '</p>';
		if ( $r['investimento'] ) {
			$h .= '<p class="cok-heroi-extra">Depois de investir <span class="cok-val">' . self::m( $r['investimento'] ) . '</span>: <strong class="cok-val">' . self::m( $r['sobra_pos_invest'] ) . '</strong></p>';
		}
		if ( $ent > 0 ) {
			$folga = max( 0, 100 - $pct );
			$h    .= '<div class="cok-heroi-progresso">'
				. '<div class="cok-heroi-trilho"><i style="width:' . (int) $pct . '%"></i></div>'
				. '<div class="cok-heroi-leg"><span>' . (int) $pct . '% das entradas usadas</span><span>' . ( $pos ? 'Folga de ' . (int) $folga . '%' : 'Passou das entradas' ) . '</span></div>'
				. '</div>';
		}
		$h .= '<div class="cok-heroi-par">'
			. '<div><span><i class="cok-ponto cok-ponto-entra" aria-hidden="true"></i> Entrou</span><strong class="cok-val">' . self::m( $ent ) . '</strong></div>'
			. '<div><span><i class="cok-ponto cok-ponto-sai" aria-hidden="true"></i> Saiu</span><strong class="cok-val">' . self::m( $sai ) . '</strong></div>'
			. '</div></section>';

		$fa = Carteiraok_Lancamentos::faturas( $cid, Carteiraok_Util::somar_meses( $mes, 1 ), 6 );
		$comprometido = 0;
		foreach ( $fa as $c ) {
			$comprometido += array_sum( $c['meses'] );
		}
		if ( $comprometido ) {
			$h .= '<a class="cok-comprometido-cartao" href="' . esc_url( self::url( array( 'aba' => 'cartoes' ) ) ) . '">'
				. '<span class="cok-comp-ic">' . self::icone( 'cartoes' ) . '</span>'
				. '<span class="cok-comp-txt"><small>Comprometido nos cartões</small>Próximos 6 meses</span>'
				. '<strong class="cok-val">' . self::m( $comprometido ) . '</strong>'
				. '<span class="cok-comp-seta">' . self::icone( 'seta' ) . '</span></a>';
		}
		$orc = Carteiraok_Orcamento::situacao( $cid, $mes );
		if ( $orc['itens'] ) {
			$h .= '<a class="cok-comprometido-cartao" href="' . esc_url( self::url( array( 'aba' => 'orcamento', 'mes' => substr( $mes, 0, 7 ) ) ) ) . '">'
				. '<span class="cok-comp-ic" aria-hidden="true">🎯</span>'
				. '<span class="cok-comp-txt"><small>Orçamento: ' . (int) $orc['pct'] . '% usado</small>' . ( $orc['resta'] >= 0 ? 'Ainda pode gastar' : 'Vai passar do limite em' ) . '</span>'
				. '<strong class="cok-val' . ( $orc['resta'] < 0 ? ' cok-orc-neg' : '' ) . '">' . self::m( abs( $orc['resta'] ) ) . '</strong>'
				. '<span class="cok-comp-seta">' . self::icone( 'seta' ) . '</span></a>';
		}
		return $h;
	}

	/** Lista enxuta de lançamentos (dentro do total de um cartão ou de quem vai devolver); cada linha abre a folha de ações. */
	private static function lista_curta( array $ls, $mes, $com_grupo ) {
		if ( ! $ls ) {
			return '<p class="cok-nota">Nada lançado.</p>';
		}
		$h = '<ul class="cok-itens cok-lista-curta">';
		foreach ( array_reverse( $ls ) as $l ) {
			$h .= self::linha_lanc( $l, $mes, array( gmdate( 'd/m', strtotime( $l->data ) ), $com_grupo ? $l->grupo_pai : '', $l->parcelas ? (int) $l->parcela . '/' . (int) $l->parcelas : '', 'previsto' === $l->status ? 'previsto' : '', ! empty( $l->reembolsavel ) && $com_grupo ? 'a receber' : '' ) );
		}
		return $h . '</ul>';
	}

	/** Carteira da tela que está sendo montada (as linhas do Mês não trazem carteira_id). */
	private static $cid_tela = 0;

	/** Meios da carteira por id (para o ícone de cada linha), lidos uma vez por tela. */
	private static function mapa_meios( $cid ) {
		static $mapa = array();
		if ( ! isset( $mapa[ $cid ] ) ) {
			$mapa[ $cid ] = array();
			foreach ( Carteiraok_Carteira::meios( $cid, false ) as $m ) {
				$mapa[ $cid ][ (int) $m->id ] = $m;
			}
		}
		return $mapa[ $cid ];
	}

	/**
	 * Linha limpa de lançamento: ícone do banco/cartão, nome com detalhes miúdos e valor.
	 * Sem JavaScript é um link para Editar; com ele, abre a folha de baixo (Editar · Pago ✓ · Apagar).
	 */
	private static function linha_lanc( $l, $mes, array $det ) {
		$meios = self::mapa_meios( self::$cid_tela );
		$meio  = ! empty( $l->meio_id ) && isset( $meios[ (int) $l->meio_id ] ) ? $meios[ (int) $l->meio_id ] : null;
		$desc  = $l->descricao ? $l->descricao : 'Lançamento';
		$v     = (int) $l->valor_centavos;
		$prev  = 'previsto' === $l->status;
		$editar = self::url( array( 'aba' => 'editar', 'id' => (int) $l->id ) );
		$dados = array(
			'id'      => (int) $l->id,
			'desc'    => $desc,
			'det'     => implode( ' · ', array_unique( array_filter( array_merge( $det, array( $meio ? $meio->apelido . ( $meio->final4 ? ' •' . $meio->final4 : '' ) : '' ) ) ) ) ),
			'valor'   => Carteiraok_Util::moeda( $v ),
			'tipo'    => (string) $l->tipo,
			'pagar'   => $prev && ! ( $meio && 'cartao' === $meio->tipo ) ? ( 'entrada' === $l->tipo ? 'Recebi ✓' : 'Pago ✓' ) : '',
			'alcance' => $prev && ! empty( $l->recorrente_id ) && ! ( (float) ( $l->fixa_pct ?? 0 ) > 0 ),
			'parcelas' => ! empty( $l->compra_id ) && (int) $l->parcelas > 1 ? (int) $l->parcelas : 0,
			'editar'  => $editar,
			'meio'    => $meio ? (int) $meio->id : 0,
		);
		$icone = $meio ? self::icone_meio( $meio, 32 ) : '<span class="cok-linha-letra" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( $desc, 0, 1 ) ) ) . '</span>';
		// Arrastar a linha para a esquerda mostra Pagar (só conta prevista fora do cartão) e Apagar; para a direita fecha.
		$acoes = '<span class="cok-linha-acoes" aria-hidden="true">'
			. ( $dados['pagar'] ? '<button type="button" tabindex="-1" class="cok-sw cok-sw-pagar" data-modo="pagar">' . ( 'entrada' === $l->tipo ? 'Recebi' : 'Pagar' ) . '</button>' : '' )
			. '<button type="button" tabindex="-1" class="cok-sw cok-sw-apagar" data-modo="apagar">Apagar</button></span>';
		return '<li class="cok-linha' . ( $prev ? ' cok-linha-prevista' : '' ) . '" data-lanc="' . esc_attr( wp_json_encode( $dados ) ) . '">' . $acoes . '<a class="cok-linha-a" href="' . esc_url( $editar ) . '">'
			. '<span class="cok-linha-ic">' . $icone . '</span>'
			. '<span class="cok-linha-txt"><strong>' . esc_html( $desc ) . '</strong><small>' . esc_html( implode( ' · ', array_filter( $det ) ) ) . '</small></span>'
			. '<span class="cok-linha-v cok-val' . ( 'entrada' === $l->tipo || $v < 0 ? ' cok-pos' : '' ) . '">' . ( 'entrada' === $l->tipo ? '+ ' : '' ) . self::m( $v ) . '</span></a></li>';
	}

	/**
	 * Folha de baixo com as ações de um lançamento. Os formulários funcionam sozinhos (admin-post),
	 * e o JS manda pelo admin-ajax (carteiraok_rapido) para não recarregar a página.
	 */
	private static function folha_lanc( $mes ) {
		$volta = esc_attr( substr( $mes, 0, 7 ) );
		$h  = '<dialog class="cok-folha-lanc" data-modo="tudo" aria-labelledby="cok-fl-titulo" data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'carteiraok_rapido' ) ) . '">';
		$h .= '<span class="cok-folha-alca" aria-hidden="true"></span>';
		$h .= '<div class="cok-fl-topo" tabindex="-1" autofocus><div><strong id="cok-fl-titulo"></strong><small class="cok-fl-det"></small></div><span class="cok-fl-valor"></span></div>';

		// Pagar: por onde saiu o dinheiro (bancos, dinheiro e cartões da carteira) + valor certo, se mudou.
		$meios = array_filter( self::mapa_meios( self::$cid_tela ), function ( $m ) {
			return (int) $m->ativo;
		} );
		$h .= self::form_inicio( 'pagar', 'cok-fl-pagar' ) . '<input type="hidden" name="id" value=""><input type="hidden" name="volta" value="' . $volta . '">';
		$h .= '<fieldset class="cok-fl-meios"><legend>Pagou por onde?</legend>';
		foreach ( $meios as $m ) {
			$h .= '<label class="cok-fl-meio"><input type="radio" name="meio_id" value="' . (int) $m->id . '">' . self::icone_meio( $m, 28 ) . '<span>' . esc_html( $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' ) ) . '</span></label>';
		}
		$h .= '<label class="cok-fl-meio"><input type="radio" name="meio_id" value="0"><span class="cok-linha-letra" aria-hidden="true">?</span><span>Não sei / outro</span></label></fieldset>';
		$h .= '<label class="cok-fl-campo">Valor pago <small>(deixe vazio se foi o previsto)</small><input type="text" name="valor" inputmode="decimal" placeholder="ex.: 182,40" autocomplete="off"></label>'
			. '<span class="cok-fl-alcance" hidden><label><input type="radio" name="alcance" value="este" checked> só este mês</label><label><input type="radio" name="alcance" value="diante"> daqui pra frente</label></span>'
			. '<button class="cok-botao cok-fl-bt-pagar">Confirmar pagamento</button></form>';

		$h .= '<button type="button" class="cok-fl-acao cok-fl-ir-pagar">Pagar<span aria-hidden="true">›</span></button>';
		$h .= '<a class="cok-fl-acao cok-fl-editar" href="#">Editar<span aria-hidden="true">›</span></a>';

		// Apagar: pede confirmação na própria folha.
		$h .= self::form_inicio( 'apagar', 'cok-fl-apagar' ) . '<input type="hidden" name="id" value=""><input type="hidden" name="volta" value="' . $volta . '">'
			. '<button type="button" class="cok-fl-acao cok-fl-bt-apagar">Apagar</button>'
			. '<div class="cok-fl-certeza"><p><strong>Apagar este lançamento?</strong> Não dá para desfazer.</p>'
			. '<label class="cok-fl-todas" hidden><input type="checkbox" name="todas" value="1"> Apagar todas as <span></span> parcelas da compra</label>'
			. '<button class="cok-botao cok-fl-bt-sim">Sim, apagar</button></div></form>';
		$h .= '<button type="button" class="cok-fl-fechar">Cancelar</button>';
		return $h . '</dialog>';
	}

	/* ---------------- Envio de arquivo para a IA ---------------- */

	private static function caixa_envio( $cid ) {
		$h = '<div class="cok-envio"><h3>📄 Mande a fatura, a nota ou o extrato</h3>';
		if ( ! Carteiraok_IA::ativa() ) {
			return $h . '<p class="cok-nota">A leitura automática ainda está sendo ligada. Por enquanto, lance à mão logo abaixo.</p></div>';
		}
		$h .= '<form class="cok-form cok-form-envio" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="carteiraok_acao"><input type="hidden" name="faz" value="ler">'
			. wp_nonce_field( 'carteiraok_ler', '_cok', true, false )
			. '<label class="cok-arquivo"><input type="file" name="arquivo" accept="application/pdf,image/*" required><span>Escolher PDF ou foto</span></label>'
			. '<label>Quer avisar algo? (opcional) <input type="text" name="observacao" maxlength="300" placeholder="ex.: tudo desta fatura é da Fawkes"></label>'
			. '<p><button class="cok-botao" data-lendo="Enviando…">Ler com a IA</button></p>'
			. '<p class="cok-nota">A IA lê e você confere antes de gravar. O arquivo não fica guardado: depois de lido, sobram só os lançamentos. Fatura com senha? Use "Imprimir → Salvar como PDF" ou mande um print.</p></form>';
		$pend = Carteiraok_Leitura::pendentes( $cid );
		if ( $pend ) {
			$nomes = array( 'fatura_cartao' => 'Fatura de cartão', 'nota_fiscal' => 'Nota fiscal', 'comprovante' => 'Comprovante', 'extrato_bancario' => 'Extrato', 'outro' => 'Documento' );
			$h    .= '<p><strong>Esperando você conferir:</strong></p><ul class="cok-itens">';
			foreach ( $pend as $d ) {
				$r  = json_decode( (string) $d->resumo, true );
				if ( 'lendo' === $d->status ) {
					$h .= '<li><span>Arquivo enviado · lendo…</span><a class="cok-mini" href="' . esc_url( self::url( array( 'aba' => 'conferir', 'doc' => (int) $d->id ) ) ) . '">Ver</a></li>';
					continue;
				}
				$h .= '<li><span>' . esc_html( ( $nomes[ $d->tipo ] ?? 'Documento' ) . ( ! empty( $r['emissor'] ) ? ' · ' . $r['emissor'] : '' ) . ' · ' . count( (array) ( $r['itens'] ?? array() ) ) . ' itens' ) . '</span><a class="cok-mini" href="' . esc_url( self::url( array( 'aba' => 'conferir', 'doc' => (int) $d->id ) ) ) . '">Conferir</a></li>';
			}
			$h .= '</ul>';
		}
		return $h . '</div>';
	}

	private static function aba_conferir( $cid, $doc_id, $meio, $comp, $ajuste = null ) {
		$doc = Carteiraok_Leitura::documento( $cid, $doc_id );
		if ( $doc && 'lendo' === $doc->status ) {
			$seg = max( 0, strtotime( Carteiraok_Util::agora() ) - strtotime( $doc->criado_em ) );
			if ( $seg > 180 ) {
				global $wpdb;
				$wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array( 'status' => 'erro', 'resumo' => wp_json_encode( array( 'erro' => 'A leitura não terminou. Tente de novo; se continuar, mande só as páginas com os lançamentos.' ) ) ), array( 'id' => (int) $doc->id ) );
				$doc = Carteiraok_Leitura::documento( $cid, $doc_id );
			} else {
				return '<div class="cok-lendo" data-recarregar="4"><span class="cok-giro" aria-hidden="true"></span><p><strong>Lendo seu arquivo…</strong></p><p class="cok-nota">Uma fatura longa leva de 30 segundos a 1 minuto e meio. Esta tela atualiza sozinha — pode deixar aberta.</p></div>';
			}
		}
		if ( $doc && 'erro' === $doc->status ) {
			$msg = is_array( $doc->dados ) && ! empty( $doc->dados['erro'] ) ? $doc->dados['erro'] : 'Não consegui ler este arquivo.';
			return '<div class="cok-caixa cok-erro"><p>' . esc_html( $msg ) . '</p></div><p><a class="cok-botao" href="' . esc_url( self::url( array( 'aba' => 'lancar' ) ) ) . '">Enviar de novo</a></p>';
		}
		if ( ! $doc || 'lido' !== $doc->status || ! is_array( $doc->dados ) ) {
			return '<p class="cok-nota">Este envio não está mais esperando conferência. <a href="' . esc_url( self::url( array( 'aba' => 'lancar' ) ) ) . '">Voltar</a>.</p>';
		}
		$d    = $doc->dados;
		$comp = preg_match( '/^\d{4}-\d{2}$/', $comp ) ? $comp . '-01' : null;
		$conf = Carteiraok_Leitura::linhas_conferencia( $cid, $doc, $meio, $comp, $ajuste );
		$mes_c = function ( $m ) {
			$n = array( 1 => 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez' );
			return $n[ (int) substr( (string) $m, 5, 2 ) ] . '/' . substr( (string) $m, 2, 2 );
		};
		// Compra no cartão (fora da fatura): mês da fatura em que cai, com ajuste se o cartão fechar diferente.
		$base_cartao = '';
		foreach ( $conf['linhas'] as $l ) {
			if ( $l['no_cartao'] && $l['competencia'] && ! $base_cartao ) {
				$base_cartao = Carteiraok_Util::somar_meses( $l['competencia'], -(int) $conf['ajuste'] );
			}
		}
		if ( 'fatura_cartao' === $d['tipo_documento'] ) {
			$base_cartao = '';
		}
		$nomes = array( 'fatura_cartao' => 'Fatura de cartão', 'nota_fiscal' => 'Nota fiscal', 'comprovante' => 'Comprovante', 'extrato_bancario' => 'Extrato bancário', 'outro' => 'Documento' );
		$rot_tipo = array( 'pagamento_fatura' => 'pagamento de fatura (não é gasto)', 'transferencia' => 'transferência entre contas (não é gasto)', 'estorno' => 'estorno: desconta do gasto', 'encargo' => 'juros/tarifa', 'entrada' => 'entrada' );

		$h  = '<h3>' . esc_html( ( $nomes[ $d['tipo_documento'] ] ?? 'Documento' ) . ( $d['emissor'] ? ' · ' . $d['emissor'] : '' ) . ( $d['final_cartao'] ? ' •' . $d['final_cartao'] : '' ) ) . '</h3>';
		$h .= '<p class="cok-nota">A IA achou ' . count( $conf['linhas'] ) . ' itens. Confira e grave só os marcados.</p>';
		$h .= self::caixa_conferencia( $conf['somas'] );
		if ( $d['aviso'] ) {
			$h .= '<div class="cok-caixa cok-erro"><p>' . esc_html( $d['aviso'] ) . '</p></div>';
		}

		// Cartão/banco e mês da fatura: trocar refaz as sugestões (GET).
		$h .= '<form class="cok-form cok-form-linha" method="get" action="' . esc_url( self::url() ) . '"><input type="hidden" name="aba" value="conferir"><input type="hidden" name="doc" value="' . (int) $doc_id . '">';
		$h .= '<label>Pago com ' . self::select_meios( $cid, 'meio', (int) $conf['meio_id'] ) . '</label>';
		if ( 'fatura_cartao' === $d['tipo_documento'] ) {
			$h .= '<label>Fatura de <input type="month" name="comp" value="' . esc_attr( $conf['competencia'] ? substr( $conf['competencia'], 0, 7 ) : '' ) . '"></label>';
		}
		if ( $base_cartao ) {
			$parc = false;
			foreach ( $conf['linhas'] as $l ) {
				$parc = $parc || ( $l['no_cartao'] && Carteiraok_Leitura::multiplo( $l, $d ) > 1 );
			}
			$h .= '<label>' . ( $parc ? '1ª parcela na fatura de' : 'Cai na fatura de' ) . ' <select name="ajuste">';
			for ( $a = -2; $a <= 2; $a++ ) {
				$h .= '<option value="' . $a . '"' . selected( (int) $conf['ajuste'], $a, false ) . '>' . esc_html( $mes_c( Carteiraok_Util::somar_meses( $base_cartao, $a ) ) . ( 0 === $a ? ' (pelo fechamento do cartão)' : '' ) ) . '</option>';
			}
			$h .= '</select></label>';
		}
		$h .= '<button class="cok-mini">Atualizar</button></form>';
		if ( $base_cartao ) {
			$h .= '<p class="cok-nota">A fatura é calculada pelo dia de fechamento do cartão. Se a sua fechar diferente, escolha o mês certo acima e toque em Atualizar.</p>';
		}
		if ( $conf['dividido'] ) {
			$h .= '<p class="cok-nota">💳 Compra paga de mais de um jeito: cada parte vira um lançamento no seu cartão ou conta (escolha em cada item abaixo). A soma das partes confere com o total.</p>';
		}
		if ( ! $conf['meio_id'] && in_array( $d['tipo_documento'], array( 'fatura_cartao', 'extrato_bancario' ), true ) ) {
			$h .= '<p class="cok-nota cok-neg">Escolha o cartão ou banco e toque em Atualizar: sem isso as parcelas não caem na fatura certa e não dá para evitar lançamento repetido. Se ele não existe, cadastre em <a href="' . esc_url( self::url( array( 'aba' => 'cadastros' ) ) ) . '">Cadastros</a>.</p>';
		}

		$h .= self::form_inicio( 'gravar_leitura', 'cok-conferir' );
		$h .= '<input type="hidden" name="doc" value="' . (int) $doc_id . '"><input type="hidden" name="meio" value="' . (int) $conf['meio_id'] . '"><input type="hidden" name="comp" value="' . esc_attr( $conf['competencia'] ? substr( $conf['competencia'], 0, 7 ) : '' ) . '"><input type="hidden" name="ajuste" value="' . (int) $conf['ajuste'] . '">';
		$h .= self::de_quem_todos( $cid, $conf['cartoes'] );
		$varios = count( $conf['cartoes'] ) > 1;
		$h .= '<ul class="cok-lista cok-lista-conferir">';
		foreach ( $conf['linhas'] as $n => $l ) {
			$pfx = 'l[' . (int) $n . ']';
			$tags = '';
			$cartao = (string) ( $l['cartao'] ?? '' );
			if ( $varios && '' !== $cartao ) {
				$tags .= ' <span class="cok-tag">•' . esc_html( $cartao ) . ( '' !== $conf['cartoes'][ $cartao ]['portador'] ? ' ' . esc_html( $conf['cartoes'][ $cartao ]['portador'] ) : '' ) . '</span>';
			}
			if ( $l['parcelas'] ) {
				$tags .= ' <span class="cok-tag">' . (int) $l['parcela'] . '/' . (int) $l['parcelas'] . '</span>';
			}
			if ( isset( $rot_tipo[ $l['tipo'] ] ) ) {
				$tags .= ' <span class="cok-tag">' . esc_html( $rot_tipo[ $l['tipo'] ] ) . '</span>';
			}
			if ( $l['existe']['id'] ) {
				$tags .= ' <span class="cok-tag cok-tag-previsto">' . ( $l['existe']['previsto'] ? 'já previsto: será confirmado' : 'já lançado' ) . '</span>';
			}
			if ( $base_cartao && $l['no_cartao'] && $l['competencia'] ) {
				$mult  = Carteiraok_Leitura::multiplo( $l, $d );
				$tags .= ' <span class="cok-tag">' . esc_html( $mult > 1 ? $mult . 'x · fatura de ' . $mes_c( $l['competencia'] ) . ' a ' . $mes_c( Carteiraok_Util::somar_meses( $l['competencia'], $mult - 1 ) ) : 'fatura de ' . $mes_c( $l['competencia'] ) ) . '</span>';
			}
			if ( $l['aprendido'] ) {
				$tags .= ' <span class="cok-tag">como da última vez</span>';
			}
			if ( '' !== $l['suspeito'] ) {
				$tags .= ' <span class="cok-tag cok-tag-repetido">⚠ ' . esc_html( $l['suspeito'] ) . '</span>';
			}
			$ja_lancado = $l['existe']['id'] && ! $l['existe']['previsto'] && '' === $l['suspeito'];
			$h .= '<li class="cok-conf-item' . ( $l['incluir'] ? '' : ' cok-desmarcado' ) . ( '' !== $l['suspeito'] ? ' cok-conf-repetido' : '' ) . '" data-cartao="' . esc_attr( $cartao ) . '" data-tipo="' . esc_attr( $l['tipo'] ) . '" data-sinal="' . (int) Carteiraok_Leitura::sinal( $l['tipo'] ) . '" data-mult="' . (int) Carteiraok_Leitura::multiplo( $l, $d ) . '" data-ja="' . ( $ja_lancado ? '1' : '0' ) . '">';
			$h .= '<label class="cok-check cok-conf-incluir"><input type="checkbox" name="' . esc_attr( $pfx ) . '[incluir]" value="1"' . checked( $l['incluir'], true, false ) . '> <span>' . esc_html( gmdate( 'd/m', strtotime( $l['data'] ) ) ) . $tags . '</span></label>';
			$h .= '<div class="cok-conf-campos">';
			$h .= '<input type="text" name="' . esc_attr( $pfx ) . '[descricao]" value="' . esc_attr( $l['descricao'] ) . '" maxlength="160" aria-label="Descrição">';
			$h .= '<input type="text" name="' . esc_attr( $pfx ) . '[valor]" value="' . esc_attr( ( 'estorno' === $l['tipo'] ? '-' : '' ) . number_format( $l['valor'] / 100, 2, ',', '.' ) ) . '" inputmode="decimal" class="cok-conf-valor" aria-label="Valor">';
			$h .= self::select_grupos( $cid, $pfx . '[grupo_id]', (int) $l['grupo_sugerido'] );
			$h .= self::select_titulares( $cid, $pfx . '[titular_id]', (int) $l['titular_sugerido'] );
			if ( $conf['dividido'] ) {
				$formas = array( 'credito' => 'cartão de crédito', 'debito' => 'débito', 'pix' => 'Pix', 'boleto' => 'boleto', 'dinheiro' => 'dinheiro', 'outro' => 'outro' );
				$h     .= '<label class="cok-conf-meio">' . esc_html( ( $formas[ $l['pagamento'] ?? '' ] ?? 'Pago' ) . ':' ) . ' ' . self::select_meios( $cid, $pfx . '[meio_id]', (int) $l['meio_item'] ) . '</label>';
			}
			$h .= '<div class="cok-conf-extras">';
			if ( $l['parcelas'] && $l['parcela'] < $l['parcelas'] && ! $l['existe']['id'] && 'estorno' !== $l['tipo'] ) {
				$falta = (int) $l['parcelas'] - (int) $l['parcela'];
				$prox  = ( (int) $l['parcela'] + 1 ) . '/' . (int) $l['parcelas'] . ( $falta > 1 ? ' a ' . (int) $l['parcelas'] . '/' . (int) $l['parcelas'] : '' );
				$h    .= '<label class="cok-check-mini"><input type="checkbox" name="' . esc_attr( $pfx ) . '[futuras]" value="1" checked> lançar também ' . ( 1 === $falta ? 'a próxima parcela' : 'as próximas ' . $falta . ' parcelas' ) . ' (' . esc_html( $prox ) . ') nos meses seguintes</label>';
			}
			$h .= '<label class="cok-check-mini"><input type="checkbox" name="' . esc_attr( $pfx ) . '[reembolsavel]" value="1"' . checked( ! empty( $l['reembolsa'] ), true, false ) . '> vou receber de volta</label>';
			$h .= '</div></div></li>';
		}
		$h .= '</ul>' . self::caixa_conferencia( $conf['somas'], true ) . '<p class="cok-acoes-conferir"><button class="cok-botao">Gravar os marcados</button></p></form>';
		$h .= self::form_inicio( 'descartar', 'cok-inline' ) . '<input type="hidden" name="doc" value="' . (int) $doc_id . '"><button class="cok-mini cok-perigo" data-confirma="Descartar esta leitura? Nada será lançado.">Descartar leitura</button></form>';
		return $h;
	}

	/**
	 * Conferência com o PDF: total do documento, soma dos marcados (muda na hora ao marcar/desmarcar, pelo JS) e a diferença.
	 * $curta: versão de uma linha, repetida em cima do botão Gravar.
	 */
	private static function caixa_conferencia( array $s, $curta = false ) {
		$dif = (int) $s['diferenca'];
		$ok  = ! empty( $s['bateu'] );
		$h   = '<div class="cok-conferencia' . ( $curta ? ' cok-conferencia-curta' : '' ) . ( $s['confere'] ? ( $ok ? ' cok-bateu' : ' cok-nao-bateu' ) : '' ) . '" data-total="' . (int) $s['total'] . '" data-tol="' . (int) $s['tolerancia'] . '" data-confere="' . ( $s['confere'] ? '1' : '0' ) . '">';
		if ( $s['confere'] ) {
			$h .= '<div><span>' . esc_html( $s['rotulo'] ) . '</span><strong>' . self::m( $s['total'] ) . '</strong></div>';
		}
		$h .= '<div><span>Soma dos marcados</span><strong data-soma="marcados">' . self::m( $s['marcados'] ) . '</strong></div>';
		$h .= '<div' . ( $s['ja'] ? '' : ' hidden' ) . '><span>Já lançados antes</span><strong data-soma="ja">' . self::m( $s['ja'] ) . '</strong></div>';
		if ( $s['confere'] ) {
			$h .= '<div><span>Diferença</span><strong data-soma="dif">' . self::m( $dif ) . '</strong></div>';
			$h .= '<p class="cok-conferencia-msg" data-soma="msg">' . esc_html( self::msg_conferencia( $dif, $ok ) ) . '</p>';
		}
		if ( ! $curta && $s['repetidos'] ) {
			$h .= '<p class="cok-conferencia-msg">' . (int) $s['repetidos'] . ( 1 === (int) $s['repetidos'] ? ' item parece repetido e veio desmarcado' : ' itens parecem repetidos e vieram desmarcados' ) . ' (marcados com ⚠ na lista). Se for compra de verdade, é só marcar.</p>';
		}
		return $h . '</div>';
	}

	/** Mesmo texto que o JS mostra (carteiraok.js, conferência). */
	private static function msg_conferencia( $dif, $ok ) {
		if ( $ok ) {
			return '✓ Bateu com o total do documento.';
		}
		return $dif > 0
			? 'Faltam ' . Carteiraok_Util::moeda( $dif ) . ' para chegar ao total: veja se ficou de fora alguma linha (ou um item desmarcado que é de verdade).'
			: 'Passou ' . Carteiraok_Util::moeda( -$dif ) . ' do total: veja se há algum item repetido marcado.';
	}

	/**
	 * "De quem é" para vários itens de uma vez (a tela troca os campos de cada item; dá para ajustar um a um depois).
	 * Fatura com cartão adicional: uma escolha por cartão; senão, uma para todos.
	 */
	private static function de_quem_todos( $cid, array $cartoes ) {
		$lista = Carteiraok_Carteira::titulares( $cid );
		if ( count( $lista ) < 2 ) {
			return '';
		}
		$grupos = count( $cartoes ) > 1 ? $cartoes : array( '*' => array( 'portador' => '', 'titular_id' => 0 ) );
		$h      = '<div class="cok-de-quem"><p class="cok-nota"><strong>De quem é:</strong> troque aqui para todos de uma vez; depois ajuste item por item, se precisar.</p>';
		foreach ( $grupos as $f => $c ) {
			$rot = '*' === $f ? 'Todos os itens' : 'Cartão •' . $f . ( '' !== $c['portador'] ? ' (' . $c['portador'] . ')' : '' );
			$h  .= '<label>' . esc_html( $rot ) . ' <select class="cok-de-quem-todos" data-cartao="' . esc_attr( (string) $f ) . '"><option value="">— escolher —</option>';
			foreach ( $lista as $t ) {
				$h .= '<option value="' . (int) $t->id . '"' . selected( (int) $c['titular_id'], (int) $t->id, false ) . '>' . esc_html( $t->nome ) . '</option>';
			}
			$h .= '</select></label>';
		}
		return $h . '</div>';
	}

	/* ---------------- Editar lançamento ---------------- */

	private static function aba_editar( $cid, $id, $do_historico = false ) {
		$l = Carteiraok_Lancamentos::um( $cid, $id );
		if ( ! $l ) {
			return '<p class="cok-nota">Lançamento não encontrado.</p>';
		}
		$volta = substr( $l->competencia, 0, 7 );
		$h     = '<h3>Editar lançamento' . ( $l->parcelas ? ' <span class="cok-tag">parcela ' . (int) $l->parcela . '/' . (int) $l->parcelas . '</span>' : '' ) . '</h3>';
		$emp   = self::frase_emprestimo( $cid, (int) $l->emprestimo_id );
		if ( $emp ) {
			$h .= '<p class="cok-nota">' . ( 'entrada' === $l->tipo ? 'Dinheiro que entrou de um empréstimo' : 'Parcela de um empréstimo' ) . ': ' . esc_html( $emp ) . '.</p>';
		}
		$h    .= self::form_inicio( 'editar', 'cok-form' ) . '<input type="hidden" name="id" value="' . (int) $l->id . '"><input type="hidden" name="volta" value="' . esc_attr( $volta ) . '">' . ( $do_historico ? '<input type="hidden" name="volta_historico" value="1">' : '' );
		if ( ! $l->compra_id ) {
			$h .= '<div class="cok-tipos">';
			foreach ( array( 'saida' => 'Saída', 'entrada' => 'Entrada', 'investimento' => 'Investimento' ) as $k => $r ) {
				$h .= '<label><input type="radio" name="tipo" value="' . esc_attr( $k ) . '"' . checked( $l->tipo, $k, false ) . '> <span>' . esc_html( $r ) . '</span></label>';
			}
			$h .= '</div>';
		} else {
			$h .= '<input type="hidden" name="tipo" value="' . esc_attr( $l->tipo ) . '">';
		}
		$valor_txt = number_format( $l->valor_centavos / 100, 2, ',', '.' );
		$fixa = Carteiraok_Lancamentos::de_fixa_ativa( $cid, $l );
		$pct  = $fixa && Carteiraok_Lancamentos::percentual_da_fixa( $cid, $l ) > 0;
		// Numa fixa, mudar valor, nome, grupo, de quem é ou meio pergunta: só este mês ou daqui pra frente.
		// No dízimo (fixa em %) o valor é calculado: mudar o valor vale só para o mês.
		$orig = function ( $html, $valor ) use ( $fixa ) {
			return $fixa ? preg_replace( '/^<(select|input) /', '<$1 data-original="' . esc_attr( (string) $valor ) . '" ', $html, 1 ) : $html;
		};
		$h .= '<label>Valor' . ( $l->parcelas ? ' desta parcela' : '' ) . ' <input type="text" name="valor" inputmode="decimal" required value="' . esc_attr( $valor_txt ) . '"' . ( $fixa && ! $pct ? ' data-original="' . esc_attr( $valor_txt ) . '"' : '' ) . '></label>';
		if ( $l->compra_id ) {
			$h .= '<label>Se mudar o valor, vale para <select name="valor_alcance"><option value="todas">todas as parcelas</option><option value="diante">esta e as próximas</option><option value="esta" selected>só esta parcela</option></select></label>';
		}
		if ( $fixa ) {
			$h .= '<fieldset class="cok-escolha cok-alcance" hidden><legend>Esta é uma fixa. A mudança vale para:</legend>'
				. '<label class="cok-check"><input type="radio" name="alcance" value="este" checked> <span><strong>Só este mês</strong></span></label>'
				. '<label class="cok-check"><input type="radio" name="alcance" value="diante"> <span><strong>Deste mês em diante</strong> — muda a fixa e os próximos meses' . ( $pct ? ' (o valor continua sendo o % das entradas)' : '' ) . '</span></label></fieldset>';
		}
		$h .= '<label>Descrição ' . $orig( '<input type="text" name="descricao" maxlength="160" value="' . esc_attr( $l->descricao ) . '">', $l->descricao ) . '</label>';
		if ( ! $l->compra_id ) {
			$h .= '<label>Data <input type="date" name="data" required value="' . esc_attr( $l->data ) . '"></label>';
		}
		$h .= '<label>Grupo ' . $orig( self::select_grupos( $cid, 'grupo_id', (int) $l->grupo_id ), $l->grupo_id ? (int) $l->grupo_id : '' ) . '</label>';
		$h .= '<label>De quem é ' . $orig( self::select_titulares( $cid, 'titular_id', (int) $l->titular_id ), $l->titular_id ? (int) $l->titular_id : '' ) . '</label>';
		if ( ! $l->compra_id ) {
			$h .= '<label>' . ( 'entrada' === $l->tipo ? 'Caiu em' : 'Pago com' ) . ' ' . $orig( self::select_meios( $cid, 'meio_id', (int) $l->meio_id ), $l->meio_id ? (int) $l->meio_id : '' ) . '</label>';
		}
		if ( $l->compra_id ) {
			$h .= self::campos_da_compra( $cid, $l );
		}
		$h .= '<label class="cok-check"><input type="checkbox" name="reembolsavel" value="1"' . checked( (int) $l->reembolsavel, 1, false ) . '> Vou receber esse valor de volta</label>';
		if ( $l->compra_id ) {
			$h .= '<label class="cok-check"><input type="checkbox" name="todas" value="1" checked> Aplicar descrição, grupo e "de quem é" a todas as parcelas desta compra</label>';
		}
		$h .= '<p><button class="cok-botao">Salvar</button> <a class="cok-botao cok-claro" href="' . esc_url( self::url( $do_historico ? array( 'aba' => 'historico' ) : array( 'aba' => 'mes', 'mes' => $volta ) ) ) . '">Cancelar</a></p></form>';
		if ( ! $l->compra_id && 'saida' === $l->tipo && (int) $l->valor_centavos > 0 && ! $l->emprestimo_id && ! $l->recorrente_id ) {
			// Compra à vista que na verdade foi parcelada (o Apple Pay não manda as parcelas).
			$op = '';
			for ( $n = 2; $n <= 24; $n++ ) {
				$op .= '<option value="' . $n . '"' . selected( 3, $n, false ) . '>' . $n . 'x de ' . esc_html( Carteiraok_Util::moeda( intdiv( (int) $l->valor_centavos, $n ) ) ) . '</option>';
			}
			$h .= '<details class="cok-parcelar"><summary>Foi parcelado? Parcelar esta compra</summary>' . self::form_inicio( 'parcelar', 'cok-form' )
				. '<input type="hidden" name="id" value="' . (int) $l->id . '"><input type="hidden" name="volta" value="' . esc_attr( $volta ) . '">' . ( $do_historico ? '<input type="hidden" name="volta_historico" value="1">' : '' )
				. '<label>Em quantas vezes <select name="parcelas">' . $op . '</select></label>'
				. '<p class="cok-nota">O total de ' . esc_html( Carteiraok_Util::moeda( (int) $l->valor_centavos ) ) . ' vira parcelas iguais' . ( $l->meio_id ? ', uma em cada fatura a partir desta' : '' ) . '.</p><button class="cok-botao">Parcelar</button></form></details>';
		}
		$h .= '<details class="cok-perigo"><summary>Apagar este lançamento</summary>' . self::form_inicio( 'apagar', 'cok-form' )
			. '<input type="hidden" name="id" value="' . (int) $l->id . '"><input type="hidden" name="volta" value="' . esc_attr( $volta ) . '">' . ( $do_historico ? '<input type="hidden" name="volta_historico" value="1">' : '' )
			. ( $l->compra_id ? '<label class="cok-check"><input type="checkbox" name="todas" value="1" checked> Apagar todas as parcelas da compra</label>' : '' )
			. ( $emp ? '<label class="cok-check"><input type="checkbox" name="emprestimo" value="1"> Apagar o empréstimo inteiro (o que entrou e todas as parcelas)</label>' : '' )
			. '<p class="cok-nota">Não dá para desfazer.</p><button class="cok-botao cok-vermelho">Sim, apagar</button></form></details>';
		return $h;
	}

	/** Depois de salvar uma compra parcelada: onde ficaram as parcelas ('' se não é parcelada). */
	private static function resumo_da_compra( $cid, $id ) {
		$l = Carteiraok_Lancamentos::um( $cid, $id );
		if ( ! $l || ! $l->compra_id ) {
			return '';
		}
		$linhas = Carteiraok_Lancamentos::da_compra( $cid, (int) $l->compra_id );
		$ult    = end( $linhas );
		$meio   = self::mapa_meios( $cid )[ (int) $l->meio_id ] ?? null;
		$n      = count( $linhas );
		return 'Salvo. ' . $n . ( 1 === $n ? ' parcela' : ' parcelas' ) . ( $meio ? ' em ' . $meio->apelido . ( $meio->final4 ? ' •' . $meio->final4 : '' ) : '' )
			. ( $meio && 'cartao' === $meio->tipo ? ', fatura de ' : ', de ' ) . self::rotulo_mes( $linhas[0]->competencia ) . ( $n > 1 ? ' a ' . self::rotulo_mes( $ult->competencia ) : '' ) . '.';
	}

	/** Editar compra parcelada: conta ou cartão, data, número de parcelas e intervalo valem para a compra toda. */
	private static function campos_da_compra( $cid, $l ) {
		$linhas = Carteiraok_Lancamentos::da_compra( $cid, (int) $l->compra_id );
		$um     = $linhas[0];
		$mapa   = self::mapa_meios( $cid );
		$meio   = $mapa[ (int) $um->meio_id ] ?? null;
		$cartao = $meio && 'cartao' === $meio->tipo;
		list( $qtd, $unid ) = Carteiraok_Lancamentos::intervalo_da_compra( $cartao ? array() : $linhas );
		$h  = '<fieldset class="cok-escolha cok-compra-toda"><legend>Vale para a compra toda (todas as parcelas)</legend>';
		$h .= '<label>Pago com ' . self::select_meios( $cid, 'meio_id', (int) $um->meio_id ) . '</label>';
		$outra = 'Data da ' . ( (int) $um->parcela > 1 ? 'parcela ' . (int) $um->parcela : '1ª parcela' );
		$h .= '<label><span class="cok-compra-data" data-cartao="Data da compra" data-outro="' . esc_attr( $outra ) . '">' . esc_html( $cartao ? 'Data da compra' : $outra ) . '</span> <input type="date" name="data" required value="' . esc_attr( $um->data ) . '"></label>';
		$h .= '<label>Total de parcelas <input type="number" name="parcelas" min="' . max( 1, (int) $um->parcela ) . '" max="120" inputmode="numeric" required value="' . (int) $l->parcelas . '"></label>';
		$h .= '<div class="cok-compra-intervalo"' . ( $cartao ? ' hidden' : '' ) . '><label>Uma parcela a cada <span class="cok-intervalo-linha"><input type="number" name="intervalo_qtd" min="1" max="3660" inputmode="numeric" value="' . (int) $qtd . '"><select name="intervalo_unid">';
		foreach ( array( 'dia' => 'dia(s)', 'semana' => 'semana(s)', 'mes' => 'mês(es)', 'ano' => 'ano(s)' ) as $k => $r ) {
			$h .= '<option value="' . $k . '"' . selected( $unid, $k, false ) . '>' . $r . '</option>';
		}
		return $h . '</select></span></label></div><p class="cok-nota cok-compra-cartao"' . ( $cartao ? '' : ' hidden' ) . '>No cartão cai uma parcela por fatura, a partir da data da compra.</p></fieldset>';
	}

	/* ---------------- Aba Lançar ---------------- */

	/** Os quatro tipos no alto do Lançar. Empréstimo tem formulário próprio (o JS troca um pelo outro). */
	private static function tipos_do_lancar( $tipo, $nome ) {
		$h = '<div class="cok-tipos cok-tipos-4">';
		foreach ( array( 'saida' => 'Saída', 'entrada' => 'Entrada', 'investimento' => 'Investimento', 'emprestimo' => 'Empréstimo' ) as $k => $r ) {
			$h .= '<label><input type="radio" name="' . $nome . '" value="' . $k . '"' . checked( $tipo, $k, false ) . '> <span>' . $r . '</span></label>';
		}
		return $h . '</div>';
	}

	/** Lançar › Empréstimo: quanto entra e em que conta + como paga (as parcelas somam mais que a entrada: juros). */
	private static function form_emprestimo( $cid, $aberto ) {
		$hoje  = Carteiraok_Util::agora( 'Y-m-d' );
		$grupo = 0;
		foreach ( Carteiraok_Carteira::grupos( $cid, 'saida' ) as $g ) {
			foreach ( array_merge( $g->filhos, $g->filhos ? array() : array( $g ) ) as $f ) {
				if ( ! $grupo && 0 === stripos( remove_accents( $f->nome ), 'emprestimo' ) ) {
					$grupo = (int) $f->id;
				}
			}
		}
		$mes  = Carteiraok_Util::somar_meses( substr( $hoje, 0, 7 ) . '-01', 1 );
		$prox = substr( $mes, 0, 8 ) . sprintf( '%02d', min( (int) substr( $hoje, 8, 2 ), (int) gmdate( 't', strtotime( $mes . ' 12:00:00' ) ) ) );
		$h  = self::form_inicio( 'emprestimo', 'cok-form cok-form-emprestimo' . ( $aberto ? '' : ' cok-oculto' ) );
		$h .= self::tipos_do_lancar( 'emprestimo', 'tela' );
		$h .= '<label class="cok-valor-grande"><span>Quanto vou receber</span><span class="cok-valor-linha"><small>R$</small><input type="text" name="valor" inputmode="decimal" required placeholder="0,00"></span></label>';
		$h .= '<label>Cai em qual conta ' . str_replace( 'class="cok-meios"', 'class="cok-meios" required', self::select_meios( $cid, 'meio_entrada', 0, true ) ) . '</label>';
		$h .= '<label>Data em que o dinheiro entra <input type="date" name="data" required value="' . esc_attr( $hoje ) . '"></label>';
		$h .= '<h4 class="cok-emp-tit">Como vou pagar</h4>';
		$h .= '<div class="cok-emp-dupla"><label>Parcelas <input type="number" name="parcelas" min="1" max="120" inputmode="numeric" required placeholder="12"></label>'
			. '<label>Valor de cada uma <input type="text" name="valor_parcela" inputmode="decimal" required placeholder="1.200,00"></label></div>';
		$h .= '<div class="cok-emp-conta" aria-live="polite" hidden></div>';
		$h .= '<label>Pago com ' . str_replace( 'class="cok-meios"', 'class="cok-emp-paga"', self::select_meios( $cid, 'meio_id' ) ) . '</label>';
		$h .= '<label><span class="cok-emp-data">Data da 1ª parcela</span> <input type="date" name="data_parcela" required value="' . esc_attr( $prox ) . '"></label>';
		$h .= '<div class="cok-emp-int"><label>Uma parcela a cada <span class="cok-intervalo-linha"><input type="number" name="intervalo_qtd" min="1" max="365" inputmode="numeric" value="1"><select name="intervalo_unid">'
			. '<option value="dia">dia(s)</option><option value="semana">semana(s)</option><option value="mes" selected>mês(es)</option><option value="ano">ano(s)</option></select></span></label></div>';
		$h .= '<label>Descrição <input type="text" name="descricao" maxlength="160" placeholder="ex.: Empréstimo Bradesco"></label>';
		$h .= '<label>De quem é ' . self::select_titulares( $cid, 'titular_id' ) . '</label>';
		$h .= '<label>Grupo das parcelas ' . self::select_grupos( $cid, 'grupo_id', $grupo ) . '</label>';
		$h .= '<label class="cok-check"><input type="checkbox" name="reembolsavel" value="1"> Vou receber as parcelas de volta (empréstimo da empresa ou de outra pessoa)</label>';
		return $h . '<p class="cok-lancar-fim"><button class="cok-botao cok-botao-cheio">Lançar empréstimo</button></p></form>';
	}

	/** Frase com os números de um empréstimo ('' se não houver). */
	private static function frase_emprestimo( $cid, $emprestimo_id ) {
		$r = $emprestimo_id ? Carteiraok_Lancamentos::resumo_emprestimo( $cid, $emprestimo_id ) : null;
		if ( ! $r || ! (int) $r->n ) {
			return '';
		}
		$v     = function ( $c ) {
			return 'R$ ' . number_format( $c / 100, 2, ',', '.' );
		};
		$juros = (int) $r->pagar - (int) $r->entrou;
		return ( (int) $r->entrou ? 'entrou ' . $v( (int) $r->entrou ) . ', ' : '' ) . 'a pagar ' . $v( (int) $r->pagar ) . ' em ' . (int) $r->n . ( 1 === (int) $r->n ? ' parcela (' : ' parcelas (' )
			. self::rotulo_mes( $r->de ) . ( $r->ate !== $r->de ? ' a ' . self::rotulo_mes( $r->ate ) : '' ) . ')'
			. ( (int) $r->entrou && $juros > 0 ? ', juros de ' . $v( $juros ) : '' );
	}

	private static function aba_lancar( $cid ) {
		// Vindo da aba Ano ("Lançar aqui"): já chega com tipo, grupo e mês.
		$g     = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		$tipo  = isset( $g['tipo'] ) && in_array( $g['tipo'], Carteiraok_Lancamentos::TIPOS, true ) ? $g['tipo'] : 'saida';
		$grupo = isset( $g['grupo'] ) ? (int) Carteiraok_Carteira::da_carteira( 'grupos', (int) $g['grupo'], $cid ) : 0;
		$data  = Carteiraok_Util::agora( 'Y-m-d' );
		if ( isset( $g['data'] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $g['data'] ) ) {
			$data = $g['data'];
		}
		$h = self::caixa_envio( $cid );
		$h .= '<div class="cok-cartao cok-cartao-form">';
		$h .= '<h3 class="cok-form-tit">Ou lance à mão</h3>';
		$emp = 'emprestimo' === ( $g['tipo'] ?? '' );
		$h .= self::form_inicio( 'lancar', 'cok-form cok-form-lancar' . ( $emp ? ' cok-oculto' : '' ) );
		$h .= self::tipos_do_lancar( $tipo, 'tipo' );
		$h .= '<label class="cok-valor-grande"><span>Valor</span><span class="cok-valor-linha"><small>R$</small><input type="text" name="valor" inputmode="decimal" required placeholder="0,00" autofocus></span></label>';
		$h .= '<label>Descrição <input type="text" name="descricao" maxlength="160" placeholder="ex.: Posto Shell, Feira, Pró-labore"></label>';
		$h .= '<label>Data <input type="date" name="data" value="' . esc_attr( $data ) . '" required></label>';
		$h .= '<p class="cok-aviso-antigo" role="alert" hidden></p>';
		$h .= '<label>Grupo ' . self::select_grupos( $cid, 'grupo_id', $grupo ) . '</label>';
		$h .= '<label>De quem é ' . self::select_titulares( $cid, 'titular_id' ) . '</label>';
		$h .= '<label>Pago com ' . self::select_meios( $cid, 'meio_id' ) . '</label>';
		$h .= '<div data-so-tipo="saida"><div class="cok-parcelado"><label>Em quantas parcelas? <input type="number" name="parcelas" min="1" max="120" value="1" inputmode="numeric"></label>'
			. '<div class="cok-parc-mais" hidden><label>O valor acima é <select name="valor_e"><option value="total">o total da compra</option><option value="parcela">o de cada parcela</option></select></label>'
			. '<p class="cok-nota cok-parc-cartao">No cartão, cada parcela cai numa fatura.</p><p class="cok-nota cok-parc-outro">A data acima é a da 1ª parcela; as outras seguem o intervalo escolhido abaixo e você marca cada uma como paga.</p></div></div></div>';
		// Com parcelas, o "Repete?" dá lugar ao intervalo entre as parcelas (o JS troca um pelo outro).
		$h .= '<div class="cok-intervalo" hidden><label>De quanto em quanto tempo? <select name="intervalo">'
			. '<option value="dia">A cada dia</option><option value="semana">Toda semana</option><option value="mes" selected>Todo mês</option><option value="ano">Todo ano</option><option value="custom">Personalizado…</option></select></label>'
			. '<div class="cok-intervalo-custom" hidden><label>A cada <span class="cok-intervalo-linha"><input type="number" name="intervalo_qtd" min="1" max="365" value="1" inputmode="numeric">'
			. '<select name="intervalo_unid"><option value="dia">dia(s)</option><option value="semana">semana(s)</option><option value="mes" selected>mês(es)</option><option value="ano">ano(s)</option></select></span></label></div>'
			. '<p class="cok-ultima-parc" aria-live="polite"></p></div>';
		$h .= '<div class="cok-repete-tudo"><label>Repete? ' . self::select_frequencia( '', true ) . '</label>' . self::bloco_repete_custom();
		$h .= '<div class="cok-so-repete" hidden>' . self::escolha_automatico( 0 )
			. self::campo_fim( '' )
			. '<p class="cok-nota">Vai também para a aba <strong>Fixas</strong>: nos próximos meses aparece sozinho no mesmo dia da data acima. Para mudar ou parar, é lá.</p></div></div>';
		$h .= '<label class="cok-check"><input type="checkbox" name="reembolsavel" value="1"> Vou receber esse valor de volta (gasto da empresa ou de outra pessoa)</label>';
		$h .= '<p class="cok-lancar-fim"><button class="cok-botao cok-botao-cheio">Lançar</button> <label class="cok-check cok-inline-label"><input type="checkbox" name="outro" value="1" checked> lançar outro em seguida</label></p></form>' . self::form_emprestimo( $cid, $emp ) . '</div>';
		$h .= '<p class="cok-hist-atalho"><a href="' . esc_url( self::url( array( 'aba' => 'historico' ) ) ) . '">Ver os últimos lançamentos ›</a></p>';
		return $h;
	}

	/* ---------------- Aba Histórico (últimos lançamentos pela hora do registro) ---------------- */

	private static function aba_historico( $cid, array $g ) {
		self::$cid_tela = (int) $cid;
		$busca   = isset( $g['busca'] ) && is_string( $g['busca'] ) ? mb_substr( sanitize_text_field( $g['busca'] ), 0, 60 ) : '';
		$entrada = isset( $g['entrou'] ) && is_string( $g['entrou'] ) && isset( Carteiraok_Historico::ENTRADAS[ $g['entrou'] ] ) ? $g['entrou'] : '';
		$pagina  = max( 1, (int) ( $g['pag'] ?? 1 ) );
		$r       = Carteiraok_Historico::pagina( $cid, $pagina, $busca, $entrada );

		$h  = '<h2 class="cok-hist-tit">Últimos lançamentos</h2><p class="cok-nota">Do mais novo para o mais antigo, pela data e hora em que foram registrados. Toque em um para ver os detalhes.</p>';
		// Formulário GET: leva junto os parâmetros do endereço da página (links sem "bonito" têm ?page_id=).
		$h .= '<form class="cok-hist-filtros" method="get" action="' . esc_url( self::url() ) . '">';
		parse_str( (string) wp_parse_url( self::url(), PHP_URL_QUERY ), $fixos );
		foreach ( $fixos + array( 'aba' => 'historico' ) as $k => $v ) {
			$h .= '<input type="hidden" name="' . esc_attr( $k ) . '" value="' . esc_attr( $v ) . '">';
		}
		$h .= '<input type="search" name="busca" value="' . esc_attr( $busca ) . '" placeholder="Procurar pelo nome" aria-label="Procurar pelo nome">';
		$h .= '<select name="entrou" aria-label="Por onde entrou"><option value="">Por onde entrou: todos</option>';
		foreach ( Carteiraok_Historico::ENTRADAS as $k => $e ) {
			$h .= '<option value="' . esc_attr( $k ) . '"' . selected( $entrada, $k, false ) . '>' . esc_html( $e[0] ) . '</option>';
		}
		$h .= '</select><button class="cok-botao">Procurar</button>'
			. ( $busca || $entrada ? '<a href="' . esc_url( self::url( array( 'aba' => 'historico' ) ) ) . '">Limpar</a>' : '' ) . '</form>';

		if ( ! $r['lotes'] ) {
			return $h . '<p class="cok-nota">' . ( $busca || $entrada ? 'Nada encontrado com esse filtro.' : ( $pagina > 1 ? 'Não há mais registros.' : 'Nada lançado ainda.' ) ) . '</p>';
		}
		$dia = '';
		foreach ( $r['lotes'] as $lote ) {
			$d = substr( $lote->em, 0, 10 );
			if ( $d !== $dia ) {
				$h  .= ( $dia ? '</div>' : '' ) . '<h3>' . esc_html( self::dia_do_registro( $d ) ) . '</h3><div class="cok-cartao cok-hist">';
				$dia = $d;
			}
			$h .= count( $lote->registros ) > 1 ? self::hist_lote( $lote ) : self::hist_registro( $lote->registros[0], true );
		}
		$h .= '</div>';

		$args = array_filter( array( 'aba' => 'historico', 'busca' => rawurlencode( $busca ), 'entrou' => $entrada ) );
		$nav  = ( $pagina > 1 ? '<a class="cok-botao cok-claro" href="' . esc_url( self::url( $args + array( 'pag' => $pagina - 1 ) ) ) . '">‹ Mais novos</a>' : '<span></span>' )
			. ( $r['mais'] ? '<a class="cok-botao cok-claro" href="' . esc_url( self::url( $args + array( 'pag' => $pagina + 1 ) ) ) . '">Mais antigos ›</a>' : '' );
		return $h . '<nav class="cok-hist-pag" aria-label="Páginas do histórico">' . $nav . '</nav>';
	}

	private static function dia_do_registro( $dia ) {
		$hoje  = Carteiraok_Util::agora( 'Y-m-d' );
		$texto = gmdate( 'd/m/Y', strtotime( $dia ) );
		if ( $dia === $hoje ) {
			return 'Registrados hoje, ' . $texto;
		}
		return ( gmdate( 'Y-m-d', strtotime( $hoje . ' 12:00:00 -1 day' ) ) === $dia ? 'Registrados ontem, ' : 'Registrados em ' ) . $texto;
	}

	/** Várias coisas que entraram juntas (fatura, extrato, nota, fixas): uma linha que abre a lista. */
	private static function hist_lote( $lote ) {
		$meios = array();
		$mapa  = self::mapa_meios( self::$cid_tela );
		$l1    = null;
		foreach ( $lote->registros as $r ) {
			foreach ( $r->linhas as $l ) {
				$l1 = $l1 ? $l1 : $l;
				if ( ! empty( $l->meio_id ) && isset( $mapa[ (int) $l->meio_id ] ) ) {
					$meios[ (int) $l->meio_id ] = $mapa[ (int) $l->meio_id ];
				}
			}
		}
		$n    = count( $lote->registros );
		$meio = 1 === count( $meios ) ? reset( $meios ) : null;
		$tit  = array( 'fatura' => 'Fatura do cartão', 'extrato' => 'Extrato do banco', 'fixa' => 'Contas fixas' )[ $lote->origem ] ?? 'Foto ou arquivo';
		if ( $meio && 'fixa' !== $lote->origem ) {
			$tit .= ' ' . $meio->apelido . ( $meio->final4 ? ' •' . $meio->final4 : '' );
		}
		$det = substr( $lote->em, 11, 5 ) . ' · ' . ( 'fixa' === $lote->origem ? 'geradas sozinhas pelo Carteiraok' : Carteiraok_Historico::por_onde( $lote->origem, $l1 ) . ' · ' . Carteiraok_Historico::quem( $lote->autor, $lote->origem ) );
		$h   = '<details class="cok-hist-item cok-hist-lote"><summary><span class="cok-linha-ic">' . ( $meio && 'fixa' !== $lote->origem ? self::icone_meio( $meio, 36 ) : '<span class="cok-linha-letra" aria-hidden="true">' . ( 'fixa' === $lote->origem ? '🔁' : '📄' ) . '</span>' ) . '</span>'
			. '<span class="cok-hist-txt"><strong>' . esc_html( $tit ) . '</strong><small>' . esc_html( $det ) . '</small></span>'
			. '<span class="cok-hist-v">' . $n . ' itens</span></summary><div class="cok-hist-dentro">';
		foreach ( array_reverse( $lote->registros ) as $r ) {
			$h .= self::hist_registro( $r, false );
		}
		if ( in_array( $lote->origem, array( 'fatura', 'extrato' ), true ) ) {
			$ids = array();
			foreach ( $lote->registros as $r ) {
				foreach ( $r->linhas as $l ) {
					$ids[] = (int) $l->id;
				}
			}
			$linhas = count( $ids );
			$h .= '<details class="cok-parcelar"><summary>Trocar o cartão de todos os itens</summary>' . self::form_inicio( 'meio_lote', 'cok-form' )
				. '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', $ids ) ) . '">'
				. '<label>Cartão ou conta ' . self::select_meios( self::$cid_tela, 'meio_id', $meio ? (int) $meio->id : 0 ) . '</label>'
				. '<p class="cok-nota">Muda só o cartão (ou a conta) dos ' . $linhas . ' lançamentos deste envio, com todas as parcelas. A fatura de cada um continua a mesma.</p>'
				. '<button class="cok-botao">Trocar de todos</button></form></details>';
			$h .= '<details class="cok-perigo"><summary>Apagar tudo desta ' . ( 'fatura' === $lote->origem ? 'fatura' : 'leitura do extrato' ) . '</summary>' . self::form_inicio( 'apagar_lote', 'cok-form' )
				. '<input type="hidden" name="ids" value="' . esc_attr( implode( ',', $ids ) ) . '">'
				. '<p class="cok-nota">Apaga os ' . (int) $n . ' itens deste envio (' . $linhas . ' lançamentos, contando as parcelas). Compras lançadas à mão, pelo celular ou pelo WhatsApp não são apagadas. Não dá para desfazer; depois você pode mandar o mesmo arquivo de novo.</p>'
				. '<button class="cok-botao cok-vermelho">Sim, apagar tudo</button></form></details>';
		}
		return $h . '</div></details>';
	}

	/** Um registro (lançamento, compra parcelada, conta fixa, transferência ou pagamento de fatura). */
	private static function hist_registro( $r, $com_hora ) {
		if ( empty( $r->linhas ) ) {
			return '';
		}
		$l     = $r->linhas[0];
		$mapa  = self::mapa_meios( self::$cid_tela );
		$data  = gmdate( 'd/m/Y', strtotime( $l->data ) );
		$icone = '';
		$links = array();
		$v     = (int) $l->valor_centavos;
		$extra = array(); // detalhes que só aparecem ao abrir
		$sinal = '';

		if ( 'transferencia' === $r->classe ) {
			$tipo  = 'Transferência';
			$desc  = $l->descricao ? $l->descricao : 'Transferência entre contas';
			$conta = ( $l->de_nome ? $l->de_nome : 'conta apagada' ) . ' → ' . ( $l->para_nome ? $l->para_nome : 'conta apagada' );
			$resumo = array( $tipo, $data, $conta );
			$campos = array( 'Tipo' => $tipo, 'Data' => $data, 'Contas' => $conta );
			$icone  = '⇄';
			$links[ self::url( array( 'aba' => 'mes', 'mes' => substr( $l->data, 0, 7 ) ) ) ] = 'Ver no mês';
		} elseif ( 'pagamento' === $r->classe ) {
			$tipo   = 'Pagamento de fatura';
			$cartao = ( $l->cartao_nome ? $l->cartao_nome : 'cartão apagado' ) . ( $l->cartao_final4 ? ' •' . $l->cartao_final4 : '' );
			$desc   = 'Fatura ' . $cartao . ' paga';
			$resumo = array( $tipo, $data, $l->banco_nome );
			$campos = array( 'Tipo' => $tipo, 'Data do pagamento' => $data, 'Cartão' => $cartao, 'Fatura de' => self::nome_mes_longo( $l->competencia ), 'Pago com' => $l->banco_nome ? $l->banco_nome : 'não registrado' );
			$icone  = '✓';
			$links[ self::url( array( 'aba' => 'cartoes', 'cartao' => (int) $l->cartao_id, 'mes' => substr( $l->competencia, 0, 7 ) ) ) ] = 'Ver a fatura';
		} else {
			$meio   = ! empty( $l->meio_id ) && isset( $mapa[ (int) $l->meio_id ] ) ? $mapa[ (int) $l->meio_id ] : null;
			$desc   = $l->descricao ? $l->descricao : 'Lançamento';
			$tipo   = $v < 0 ? 'Estorno' : ( array( 'entrada' => 'Receita', 'investimento' => 'Investimento' )[ $l->tipo ] ?? 'Despesa' );
			$sinal  = 'entrada' === $l->tipo ? '+ ' : '';
			$conta  = $meio ? $meio->apelido . ( $meio->final4 ? ' •' . $meio->final4 : '' ) : '';
			$grupo  = $l->grupo ? ( $l->grupo_pai ? $l->grupo_pai . ' › ' : '' ) . $l->grupo : '';
			$ult    = end( $r->linhas );
			$qtd    = count( $r->linhas );
			$vezes  = '';
			if ( $r->fixa ) {
				$vezes = $qtd > 1 ? 'conta fixa, ' . $qtd . ' vezes (' . self::rotulo_mes( $l->competencia ) . ' a ' . self::rotulo_mes( $ult->competencia ) . ')' : 'conta fixa';
			} elseif ( $l->parcelas ) {
				// Valor da parcela: o da última, porque a sobra de centavos fica na primeira.
				$vezes = $qtd > 1
					? ( $qtd === (int) $l->parcelas ? $qtd . 'x' : 'parcelas ' . (int) $l->parcela . ' a ' . (int) $ult->parcela . ' de ' . (int) $l->parcelas ) . ' de ' . Carteiraok_Util::moeda( $ult->valor_centavos )
					: 'parcela ' . (int) $l->parcela . '/' . (int) $l->parcelas;
				$v = (int) array_sum( array_map( function ( $x ) {
					return (int) $x->valor_centavos;
				}, $r->linhas ) );
			}
			$resumo = array( $tipo, $data, $conta ? $conta : 'sem conta', $grupo ? $l->grupo : 'sem categoria', $vezes );
			$campos = array(
				'Tipo'            => $tipo,
				$r->fixa ? 'Primeira data' : ( $l->parcelas && ( ! $meio || 'cartao' !== $meio->tipo ) ? 'Data da 1ª parcela' : 'Data da compra' ) => $data,
				'Conta ou cartão' => $conta ? $conta : 'sem conta',
				'Categoria'       => $grupo ? $grupo : 'sem categoria',
				'De quem é'       => $l->titular ? $l->titular : 'não informado',
				'Parcelas'        => $l->parcelas ? $vezes : '',
				'Repete'          => $r->fixa ? $vezes : '',
				( $meio && 'cartao' === $meio->tipo ? 'Fatura de' : 'Conta no mês de' ) => self::nome_mes_longo( $l->competencia ) . ( $qtd > 1 ? ' a ' . self::nome_mes_longo( $ult->competencia ) : '' ),
				'Situação'        => 1 === $qtd ? ( 'previsto' === $l->status ? 'previsto (ainda não confirmado)' : 'confirmado' ) : self::hist_situacao( $r->linhas ),
				'Receber de volta' => (int) $l->reembolsavel ? 'sim' : '',
				'Lugar'           => (string) $l->local_nome,
			);
			if ( 'entrada' === $l->tipo && ! $l->parcelas && ! $r->fixa ) {
				$campos = array( 'Tipo' => $tipo, 'Data' => $data ) + array_diff_key( $campos, array( 'Data da compra' => 1 ) );
			}
			$icone = $meio ? self::icone_meio( $meio, 36 ) : '';
			$links[ self::url( array( 'aba' => 'editar', 'id' => (int) $l->id, 'de' => 'historico' ) ) ] = $qtd > 1 && $r->fixa ? 'Abrir e editar (1º mês)' : 'Abrir e editar';
			$links[ $meio && 'cartao' === $meio->tipo
				? self::url( array( 'aba' => 'cartoes', 'cartao' => (int) $meio->id, 'mes' => substr( $l->competencia, 0, 7 ) ) )
				: self::url( array( 'aba' => 'mes', 'mes' => substr( $l->competencia, 0, 7 ) ) ) ] = $meio && 'cartao' === $meio->tipo ? 'Ver na fatura' : 'Ver no mês';
			$mudou = max( array_map( function ( $x ) {
				return (string) $x->atualizado_em;
			}, $r->linhas ) );
			if ( strtotime( $mudou ) - strtotime( $r->em ) > 60 ) {
				$extra['Última mudança'] = self::data_hora( $mudou );
			}
		}
		if ( '' === $icone || in_array( $icone, array( '⇄', '✓' ), true ) ) {
			$icone = '<span class="cok-linha-letra" aria-hidden="true">' . esc_html( '' !== $icone ? $icone : mb_strtoupper( mb_substr( $desc, 0, 1 ) ) ) . '</span>';
		}
		$onde = Carteiraok_Historico::por_onde( $r->origem, $l );
		$quem = Carteiraok_Historico::quem( $r->autor, $r->origem );
		$h    = '<details class="cok-hist-item"><summary><span class="cok-linha-ic">' . $icone . '</span><span class="cok-hist-txt"><strong>' . esc_html( $desc ) . '</strong>'
			. ( $com_hora ? '<small>' . esc_html( substr( $r->em, 11, 5 ) . ' · ' . $onde . ' · ' . $quem ) . '</small>' : '' )
			. '<small>' . preg_replace( '/R\$[\s\x{00A0}]?-?[\d.,]+/u', '<span class="cok-val">$0</span>', esc_html( implode( ' · ', array_filter( $resumo ) ) ) ) . '</small></span>'
			. '<span class="cok-hist-v cok-val' . ( $sinal || $v < 0 ? ' cok-pos' : '' ) . '">' . $sinal . self::m( $v ) . '</span></summary><dl class="cok-hist-det">';
		$campos = array( 'Registrado em' => self::data_hora( $r->em, true ), 'Quem lançou' => $quem, 'Por onde entrou' => $onde ) + $campos + $extra;
		foreach ( array_filter( $campos, 'strlen' ) as $k => $t ) {
			$h .= '<dt>' . esc_html( $k ) . '</dt><dd>' . preg_replace( '/R\$[\s\x{00A0}]?-?[\d.,]+/u', '<span class="cok-val">$0</span>', esc_html( $t ) ) . '</dd>';
		}
		$h .= '</dl><p class="cok-hist-links">';
		foreach ( $links as $u => $t ) {
			$h .= '<a href="' . esc_url( $u ) . '">' . esc_html( $t ) . '</a>';
		}
		return $h . '</p></details>';
	}

	private static function data_hora( $em, $segundos = false ) {
		return gmdate( 'd/m/Y', strtotime( $em ) ) . ' às ' . substr( $em, 11, $segundos ? 8 : 5 );
	}

	/** "2 confirmados e 10 previstos". */
	private static function hist_situacao( array $linhas ) {
		$prev = count( array_filter( $linhas, function ( $x ) {
			return 'previsto' === $x->status;
		} ) );
		$conf = count( $linhas ) - $prev;
		return implode( ' e ', array_filter( array( $conf ? $conf . ( 1 === $conf ? ' confirmado' : ' confirmados' ) : '', $prev ? $prev . ( 1 === $prev ? ' previsto' : ' previstos' ) : '' ) ) );
	}

	/* ---------------- Aba Ano (a grade da planilha) ---------------- */

	/** Primeiro mês da visão corrida da aba Ano: ?inicio=AAAA-MM ou, sem ele, o mês passado. */
	private static function inicio_ano( $g ) {
		if ( isset( $g['inicio'] ) && preg_match( '/^\d{4}-\d{2}$/', (string) $g['inicio'] ) ) {
			return $g['inicio'] . '-01';
		}
		return Carteiraok_Util::somar_meses( Carteiraok_Util::agora( 'Y-m-01' ), -1 );
	}

	/**
	 * Aba Ano. Padrão: visão corrida de 13 meses (mês passado, o atual e mais 11), andando de mês em mês.
	 * Com $ano (?ano=AAAA): janeiro a dezembro daquele ano.
	 */
	private static function aba_ano( $cid, $ano, $inicio = null ) {
		$atual  = Carteiraok_Util::agora( 'Y-m-01' );
		$padrao = Carteiraok_Util::somar_meses( $atual, -1 );
		$meses  = null;
		if ( $inicio ) {
			$meses = array();
			for ( $i = 0; $i < 13; $i++ ) {
				$meses[] = Carteiraok_Util::somar_meses( $inicio, $i );
			}
		}
		$gr = Carteiraok_Lancamentos::grade_ano( $cid, $ano, $meses );
		$sm = Carteiraok_Lancamentos::saidas_por_meio( $cid, $gr['meses'] );
		$fim = end( $gr['meses'] );
		if ( $inicio ) {
			$volta = substr( $inicio, 0, 7 );
			$h     = '<div class="cok-navmes"><a href="' . esc_url( self::url( array( 'aba' => 'ano', 'inicio' => substr( Carteiraok_Util::somar_meses( $inicio, -1 ), 0, 7 ) ) ) ) . '" aria-label="Um mês antes">‹</a><strong>' . esc_html( self::rotulo_mes( $inicio ) . ' a ' . self::rotulo_mes( $fim ) ) . '</strong><a href="' . esc_url( self::url( array( 'aba' => 'ano', 'inicio' => substr( Carteiraok_Util::somar_meses( $inicio, 1 ), 0, 7 ) ) ) ) . '" aria-label="Um mês depois">›</a></div>';
			$y     = (int) substr( $atual, 0, 4 );
			$h    .= '<p class="cok-nota cok-centro">' . ( $inicio !== $padrao ? '<a href="' . esc_url( self::url( array( 'aba' => 'ano' ) ) ) . '">Voltar para hoje</a> · ' : '' ) . 'Ano inteiro: <a href="' . esc_url( self::url( array( 'aba' => 'ano', 'ano' => $y ) ) ) . '">' . $y . '</a> · <a href="' . esc_url( self::url( array( 'aba' => 'ano', 'ano' => $y + 1 ) ) ) . '">' . ( $y + 1 ) . '</a></p>';
		} else {
			$volta = (string) (int) $ano;
			$h     = '<div class="cok-navmes"><a href="' . esc_url( self::url( array( 'aba' => 'ano', 'ano' => $ano - 1 ) ) ) . '">‹</a><strong>' . (int) $ano . '</strong><a href="' . esc_url( self::url( array( 'aba' => 'ano', 'ano' => $ano + 1 ) ) ) . '">›</a></div>';
			$h    .= '<p class="cok-nota cok-centro"><a href="' . esc_url( self::url( array( 'aba' => 'ano' ) ) ) . '">Ver mês passado, este e os próximos 11</a></p>';
		}
		$h .= '<p class="cok-nota">Saídas: cada cartão numa linha (toque no nome para ver os grupos dele); o que não é cartão aparece pela natureza (grupo). Toque num valor para ver, mudar ou apagar o que está nele. Valores em reais.</p>';
		$h .= '<div class="cok-grade-rolagem"><table class="cok-grade"><thead><tr><th></th>';
		foreach ( $gr['meses'] as $m ) {
			$h .= '<th' . ( $m === $atual ? ' class="cok-mes-atual"' : '' ) . '>' . esc_html( self::rotulo_mes( $m, (bool) $inicio ) ) . '</th>';
		}
		$h .= '<th>Total</th></tr></thead><tbody>';

		$titulos = array( 'entrada' => 'ENTRADAS', 'saida' => 'SAÍDAS', 'investimento' => 'INVESTIMENTOS' );
		foreach ( $titulos as $tipo => $titulo ) {
			$h .= '<tr class="cok-g-titulo cok-g-' . esc_attr( $tipo ) . '"><th>' . esc_html( $titulo ) . '</th>';
			foreach ( $gr['meses'] as $m ) {
				$h .= '<td>' . self::curto( $gr['totais'][ $tipo ][ $m ] ) . '</td>';
			}
			$h .= '<td>' . self::curto( array_sum( $gr['totais'][ $tipo ] ) ) . '</td></tr>';
			if ( 'saida' === $tipo ) {
				// Cada cartão numa linha (abre nos grupos); o resto por grupo (abre nos subgrupos).
				foreach ( $sm['meios'] as $k => $o ) {
					$um  = reset( $o['filhos'] );
					$tem = count( $o['filhos'] ) > 1 || ( $o['meio'] && $o['filhos'] ) || ( $um && (int) $um['gid'] !== (int) $o['gid'] && $o['gid'] );
					$h  .= '<tr class="cok-g-grupo' . ( $tem ? ' cok-abre' : '' ) . '" data-grupo="' . esc_attr( $k ) . '"><th>' . ( $tem ? '<span class="cok-seta">▸</span> ' : '' ) . ( $o['meio'] ? self::icone_meio( $o['meio'], 18 ) . ' ' : '' ) . esc_html( $o['nome'] ) . '</th>';
					foreach ( $gr['meses'] as $m ) {
						$h .= self::celula( 'saida', $k, $m, $o['meses'][ $m ], $o['nome'], (int) $o['gid'] );
					}
					$h .= '<td>' . self::curto( array_sum( $o['meses'] ) ) . '</td></tr>';
					if ( ! $tem ) {
						continue;
					}
					foreach ( $o['filhos'] as $fk => $f ) {
						$h .= '<tr class="cok-g-sub" data-pai="' . esc_attr( $k ) . '" hidden><th>' . esc_html( $f['nome'] ) . '</th>';
						foreach ( $gr['meses'] as $m ) {
							$h .= self::celula( 'saida', $fk, $m, $f['meses'][ $m ], $o['nome'] . ' · ' . $f['nome'], (int) $f['gid'] );
						}
						$h .= '<td>' . self::curto( array_sum( $f['meses'] ) ) . '</td></tr>';
					}
				}
				continue;
			}
			foreach ( $gr['linhas'][ $tipo ] as $gid => $g ) {
				$tem = ! empty( $g['filhos'] );
				$h  .= '<tr class="cok-g-grupo' . ( $tem ? ' cok-abre' : '' ) . '" data-grupo="' . esc_attr( $tipo . $gid ) . '"><th>' . ( $tem ? '<span class="cok-seta">▸</span> ' : '' ) . esc_html( $g['nome'] ) . '</th>';
				foreach ( $gr['meses'] as $m ) {
					$h .= self::celula( $tipo, (string) (int) $gid, $m, $g['meses'][ $m ], $g['nome'], (int) $gid );
				}
				$h .= '<td>' . self::curto( array_sum( $g['meses'] ) ) . '</td></tr>';
				foreach ( $g['filhos'] as $fid => $f ) {
					$h .= '<tr class="cok-g-sub" data-pai="' . esc_attr( $tipo . $gid ) . '" hidden><th>' . esc_html( $f['nome'] ) . '</th>';
					foreach ( $gr['meses'] as $m ) {
						$h .= self::celula( $tipo, (string) (int) $fid, $m, $f['meses'][ $m ], $f['nome'], (int) $fid );
					}
					$h .= '<td>' . self::curto( array_sum( $f['meses'] ) ) . '</td></tr>';
				}
			}
		}
		// O que vai voltar: gastos marcados "vou receber de volta", por pessoa/empresa (já contados nas saídas).
		if ( $sm['receber'] ) {
			$h .= '<tr class="cok-g-titulo cok-g-receber cok-abre" data-grupo="receber"><th><span class="cok-seta">▸</span> A RECEBER DE VOLTA</th>';
			foreach ( $gr['meses'] as $m ) {
				$h .= self::celula( 'receber', 'todos', $m, $sm['receber_total'][ $m ], 'A receber de volta', 0 );
			}
			$h .= '<td>' . self::curto( array_sum( $sm['receber_total'] ) ) . '</td></tr>';
			foreach ( $sm['receber'] as $tid => $r ) {
				$h .= '<tr class="cok-g-sub" data-pai="receber" hidden><th>' . esc_html( $r['nome'] ) . '</th>';
				foreach ( $gr['meses'] as $m ) {
					$h .= self::celula( 'receber', 't' . (int) $tid, $m, $r['meses'][ $m ], 'A receber de ' . $r['nome'], 0 );
				}
				$h .= '<td>' . self::curto( array_sum( $r['meses'] ) ) . '</td></tr>';
			}
		}
		// Resultado e acumulado, como no fim da aba "Lançar" da planilha.
		$res   = array();
		$pos   = array();
		foreach ( $gr['meses'] as $m ) {
			$res[ $m ] = $gr['totais']['entrada'][ $m ] - $gr['totais']['saida'][ $m ];
			$pos[ $m ] = $res[ $m ] - $gr['totais']['investimento'][ $m ];
		}
		$linhas_fim = array(
			'Resultado antes de investir' => $res,
			'Resultado depois de investir' => $pos,
		);
		foreach ( $linhas_fim as $nome => $vals ) {
			$h .= '<tr class="cok-g-resultado"><th>' . esc_html( $nome ) . '</th>';
			foreach ( $gr['meses'] as $m ) {
				$h .= '<td class="' . ( $vals[ $m ] < 0 ? 'cok-neg' : '' ) . '">' . self::curto( $vals[ $m ] ) . '</td>';
			}
			$t  = array_sum( $vals );
			$h .= '<td class="' . ( $t < 0 ? 'cok-neg' : '' ) . '">' . self::curto( $t ) . '</td></tr>';
		}
		$h .= '<tr class="cok-g-resultado"><th>' . ( $inicio ? 'Acumulado no período' : 'Acumulado no ano' ) . '</th>';
		$acc = 0;
		foreach ( $gr['meses'] as $m ) {
			$acc += $pos[ $m ];
			$h   .= '<td class="' . ( $acc < 0 ? 'cok-neg' : '' ) . '">' . self::curto( $acc ) . '</td>';
		}
		$h .= '<td></td></tr>';
		$itens = $gr['itens'];
		foreach ( $itens as $k => $v ) {
			if ( 0 === strpos( $k, 'saida|' ) ) {
				unset( $itens[ $k ] ); // a grade de saídas agora é por cartão/banco
			}
		}
		$h .= '</tbody></table></div>';
		if ( $sm['receber'] ) {
			$h .= '<p class="cok-nota">"A receber de volta" já está dentro das saídas: é o que você pagou e vai voltar (marcado "vou receber de volta").</p>';
		}
		return $h . self::janela_ano( $cid, $volta, $itens + $sm['itens'] );
	}

	/** Célula da grade que abre a janela de mudar/apagar. */
	private static function celula( $tipo, $chave, $mes, $centavos, $nome, $gid = 0 ) {
		return '<td class="cok-cel" tabindex="0" role="button" data-c="' . esc_attr( $tipo . '|' . $chave . '|' . $mes ) . '" data-g="' . (int) $gid . '" data-nome="' . esc_attr( $nome . ' · ' . self::nome_mes_longo( $mes ) ) . '">' . self::curto( $centavos ) . '</td>';
	}

	/**
	 * Janela (dialog) da aba Ano: a lista de lançamentos da célula tocada, cada um com valor para mudar e Apagar.
	 * Os dados vão num JSON da própria página (só desta carteira); os formulários usam as ações "valor" e "apagar".
	 */
	private static function janela_ano( $cid, $ano, $itens ) {
		$dados = array();
		foreach ( $itens as $k => $ls ) {
			foreach ( $ls as $l ) {
				$dados[ $k ][] = array(
					'id'  => (int) $l->id,
					'd'   => $l->descricao ? $l->descricao : 'Lançamento',
					'dt'  => gmdate( 'd/m', strtotime( $l->data ) ),
					'v'   => number_format( $l->valor_centavos / 100, 2, ',', '.' ),
					'p'   => 'previsto' === $l->status ? 1 : 0,
					'pc'  => $l->parcelas ? (int) $l->parcela . '/' . (int) $l->parcelas : '',
					'cp'  => $l->compra_id ? 1 : 0,
					'fx'  => ( $l->recorrente_id && (int) $l->fixa_ativa && ! ( (float) $l->fixa_pct > 0 ) ) ? 1 : 0,
					'pct' => ( (float) $l->fixa_pct > 0 && 'fixa' === $l->origem ) ? rtrim( rtrim( number_format( (float) $l->fixa_pct, 2, ',', '' ), '0' ), ',' ) : '',
				);
			}
		}
		$h  = '<script type="application/json" id="cok-ano-itens">' . wp_json_encode( $dados, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . '</script>';
		$h .= '<dialog class="cok-janela" id="cok-janela-ano" data-acao="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-ano="' . esc_attr( (string) $ano ) . '"'
			. ' data-n-valor="' . esc_attr( wp_create_nonce( 'carteiraok_valor' ) ) . '" data-n-apagar="' . esc_attr( wp_create_nonce( 'carteiraok_apagar' ) ) . '"'
			. ' data-editar="' . esc_url( self::url( array( 'aba' => 'editar' ) ) ) . '" data-lancar="' . esc_url( self::url( array( 'aba' => 'lancar' ) ) ) . '">'
			. '<div class="cok-janela-topo"><strong class="cok-janela-titulo"></strong><button type="button" class="cok-janela-fechar" aria-label="Fechar">×</button></div>'
			. '<div class="cok-janela-corpo"></div></dialog>';
		return $h;
	}

	/* ---------------- Aba Para onde vai ---------------- */

	/** Saídas e investimentos por natureza (grupo e subgrupo) num mês, em vários meses ou num período. */
	private static function aba_destino( $cid, $de, $ate ) {
		$hoje = Carteiraok_Util::agora( 'Y-m' );
		$de   = preg_match( '/^\d{4}-\d{2}$/', $de ) ? $de : $hoje;
		$ate  = preg_match( '/^\d{4}-\d{2}$/', $ate ) ? $ate : $de;
		if ( $ate < $de ) {
			list( $de, $ate ) = array( $ate, $de );
		}
		$di   = $de . '-01';
		$df   = $ate . '-01';
		$n    = 0;
		for ( $m = $di; $m <= $df && $n < 240; $m = Carteiraok_Util::somar_meses( $m, 1 ) ) {
			$n++;
		}
		$ano    = substr( $hoje, 0, 4 );
		$atalho = array(
			'Este mês'         => array( $hoje, $hoje ),
			'Mês passado'      => array( substr( Carteiraok_Util::somar_meses( $hoje . '-01', -1 ), 0, 7 ), substr( Carteiraok_Util::somar_meses( $hoje . '-01', -1 ), 0, 7 ) ),
			'Últimos 3 meses'  => array( substr( Carteiraok_Util::somar_meses( $hoje . '-01', -2 ), 0, 7 ), $hoje ),
			'Últimos 12 meses' => array( substr( Carteiraok_Util::somar_meses( $hoje . '-01', -11 ), 0, 7 ), $hoje ),
			'Este ano'         => array( $ano . '-01', $ano . '-12' ),
			'Ano passado'      => array( ( $ano - 1 ) . '-01', ( $ano - 1 ) . '-12' ),
		);
		$h = '<p class="cok-nota">Para onde vai o dinheiro, pela natureza de cada gasto (os grupos). Escolha um mês, vários meses ou um período.</p><div class="cok-chips cok-periodos">';
		foreach ( $atalho as $rot => $p ) {
			$h .= '<a class="cok-chip' . ( $p[0] === $de && $p[1] === $ate ? ' ativa' : '' ) . '" href="' . esc_url( self::url( array( 'aba' => 'destino', 'de' => $p[0], 'ate' => $p[1] ) ) ) . '">' . esc_html( $rot ) . '</a>';
		}
		$h .= '</div><form class="cok-form cok-form-linha" method="get" action="' . esc_url( self::url() ) . '"><input type="hidden" name="aba" value="destino">'
			. '<label>De <input type="month" name="de" value="' . esc_attr( $de ) . '"></label><label>Até <input type="month" name="ate" value="' . esc_attr( $ate ) . '"></label><button class="cok-mini">Ver</button></form>';

		$d  = Carteiraok_Lancamentos::destino( $cid, $di, $df );
		$pe = $de === $ate ? self::nome_mes_longo( $di ) : self::rotulo_mes( $di ) . ' a ' . self::rotulo_mes( $df ) . ' (' . $n . ' meses)';
		if ( ! $d['saida']['total'] && ! $d['investimento']['total'] ) {
			return $h . '<p class="cok-nota">Nada lançado em ' . esc_html( $pe ) . '.</p>';
		}
		$h .= '<div class="cok-cartoes-resumo"><div class="cok-num cok-saiu"><span>Saiu em ' . esc_html( $pe ) . '</span><strong>' . self::m( $d['saida']['total'] ) . '</strong></div>';
		if ( $n > 1 ) {
			$h .= '<div class="cok-num"><span>Média por mês</span><strong>' . self::m( (int) round( $d['saida']['total'] / $n ) ) . '</strong></div>';
		}
		if ( $d['investimento']['total'] ) {
			$h .= '<div class="cok-num"><span>Investido</span><strong>' . self::m( $d['investimento']['total'] ) . '</strong></div>';
		}
		$h .= '</div>';
		foreach ( array( 'saida' => 'Gastos por natureza', 'investimento' => 'Investimentos' ) as $tipo => $tit ) {
			$t = $d[ $tipo ];
			if ( ! $t['grupos'] ) {
				continue;
			}
			$max = max( 1, max( array_map( function ( $g ) {
				return $g['total'];
			}, $t['grupos'] ) ) );
			$h .= '<h3>' . esc_html( $tit ) . '</h3><div class="cok-destino">';
			foreach ( $t['grupos'] as $g ) {
				$pct  = $t['total'] ? round( 100 * $g['total'] / $t['total'] ) : 0;
				$h   .= '<details class="cok-det cok-destino-grupo"' . ( $g['filhos'] ? '' : ' data-sem-filhos' ) . '><summary><div class="cok-barra"><span class="cok-barra-nome">' . esc_html( $g['nome'] ) . '</span><span class="cok-barra-trilho"><i style="width:' . esc_attr( (string) max( 2, round( 100 * max( 0, $g['total'] ) / $max ) ) ) . '%"></i></span><span class="cok-barra-valor">' . self::m( $g['total'] ) . ' <small>' . (int) $pct . '%</small>' . ( $n > 1 ? '<small> · ' . self::m( (int) round( $g['total'] / $n ) ) . '/mês</small>' : '' ) . '</span></div></summary>';
				if ( $g['filhos'] ) {
					$h .= '<ul class="cok-itens">';
					foreach ( $g['filhos'] as $f ) {
						$h .= '<li><span>' . esc_html( $f['nome'] ) . '</span><strong>' . self::m( $f['total'] ) . ( $g['total'] ? ' <small>' . (int) round( 100 * $f['total'] / $g['total'] ) . '%</small>' : '' ) . '</strong></li>';
					}
					$h .= '</ul>';
				}
				$h .= '</details>';
			}
			$h .= '</div>';
		}
		return $h;
	}

	/* ---------------- Aba Cartões ---------------- */

	private static function aba_cartoes( $cid, $mes, $cartao ) {
		$inicio = Carteiraok_Util::agora( 'Y-m-01' );
		$fa     = Carteiraok_Lancamentos::faturas( $cid, $inicio, 12 );
		if ( ! $fa ) {
			return '<p class="cok-nota">Nenhum cartão cadastrado. <a href="' . esc_url( self::url( array( 'aba' => 'cadastros' ) ) ) . '">Cadastre seus cartões</a> (só o apelido, os 4 últimos números e os dias de fechamento e vencimento).</p>';
		}
		$meses = array_keys( reset( $fa )['meses'] );
		$pg    = Carteiraok_Lancamentos::pagos( $cid, reset( $meses ), end( $meses ) );
		// Atalhos rápidos por cartão (1 toque no celular para abrir a fatura do mês).
		$h = '<div class="cok-cartoes-pilulas">';
		foreach ( $fa as $id => $c ) {
			$v_mes = (int) ( $c['meses'][ $mes ] ?? ( $c['meses'][ $inicio ] ?? 0 ) );
			$ativo = (int) $cartao === (int) $id;
			$h    .= '<a class="cok-cartao-pilula' . ( $ativo ? ' ativa' : '' ) . '" href="' . esc_url( self::url( array( 'aba' => 'cartoes', 'cartao' => $id, 'mes' => substr( $mes, 0, 7 ) ) ) ) . '">'
				. '<span class="cok-linha-ic">' . self::icone_meio( $c['meio'], 30 ) . '</span>'
				. '<span class="cok-pilula-txt"><strong>' . esc_html( $c['meio']->apelido ) . '</strong>'
				. '<small class="cok-val">' . ( $v_mes ? self::m( $v_mes ) : 'Sem fatura' ) . '</small></span></a>';
		}
		$h .= '</div>';

		$h .= '<p class="cok-nota">Quanto vem em cada fatura nos próximos 12 meses, com as parcelas que já existem. Toque num valor para ver as compras.</p>';
		$h .= '<div class="cok-grade-rolagem"><table class="cok-grade cok-grade-cartoes"><thead><tr><th>Cartão</th>';
		foreach ( $meses as $m ) {
			$h .= '<th>' . esc_html( self::rotulo_mes( $m ) ) . '</th>';
		}
		$h   .= '</tr></thead><tbody>';
		$tot  = array_fill_keys( $meses, 0 );
		foreach ( $fa as $id => $c ) {
			$nome = $c['meio']->apelido . ( $c['meio']->final4 ? ' •' . $c['meio']->final4 : '' ) . ( $c['meio']->dia_vencimento ? ' (dia ' . (int) $c['meio']->dia_vencimento . ')' : '' );
			$h   .= '<tr><th>' . esc_html( $nome ) . '</th>';
			foreach ( $c['meses'] as $m => $v ) {
				$tot[ $m ] += $v;
				$paga = $v && ( $pg[ $id ][ $m ] ?? 0 ) >= $v;
				$h .= '<td' . ( $paga ? ' class="cok-paga" title="Paga"' : '' ) . '>' . ( $v ? '<a class="cok-val" href="' . esc_url( self::url( array( 'aba' => 'cartoes', 'cartao' => $id, 'mes' => substr( $m, 0, 7 ) ) ) ) . '">' . self::curto( $v ) . ( $paga ? ' ✓' : '' ) . '</a>' : '' ) . '</td>';
			}
			$h .= '</tr>';
		}
		$h .= '<tr class="cok-g-resultado"><th>Total</th>';
		foreach ( $tot as $v ) {
			$h .= '<td class="cok-val">' . self::curto( $v ) . '</td>';
		}
		$h .= '</tr></tbody></table></div>';

		if ( $cartao && isset( $fa[ $cartao ] ) ) {
			$meio_c = $fa[ $cartao ]['meio'];
			$itens  = Carteiraok_Lancamentos::itens_fatura( $cid, $cartao, $mes );
			$soma   = 0;
			foreach ( $itens as $i ) {
				$soma += (int) $i->valor_centavos;
			}
			$pago_mes = $pg[ $cartao ][ $mes ] ?? 0;
			$paga_mes = $soma > 0 && $pago_mes >= $soma;
			$h       .= self::nav_mes( 'cartoes', $mes, array( 'cartao' => $cartao ) );
			$h       .= '<div class="cok-cartao cok-fatura-resumo">'
				. '<div class="cok-fatura-topo">'
				. '<span class="cok-meio-nome"><span class="cok-linha-ic">' . self::icone_meio( $meio_c, 34 ) . '</span>'
				. '<span class="cok-meio-txt"><span class="cok-meio-tit">' . esc_html( $meio_c->apelido ) . ( $meio_c->final4 ? ' <span class="cok-final4">•' . esc_html( $meio_c->final4 ) . '</span>' : '' ) . '</span>'
				. '<small>' . esc_html( self::nome_mes_longo( $mes ) . ( $meio_c->dia_vencimento ? ' · vence dia ' . (int) $meio_c->dia_vencimento : '' ) ) . '</small></span></span>'
				. ( $paga_mes ? '<span class="cok-tag cok-tag-paga">paga ✓</span>' : ( $soma > 0 ? '<span class="cok-tag cok-tag-acao">em aberto</span>' : '' ) )
				. '</div>'
				. '<div class="cok-fatura-total cok-val">' . self::m( $soma ) . '</div></div>';
			if ( ! $itens ) {
				$h .= '<p class="cok-nota">Nada nesta fatura.</p>';
			} else {
				$h .= '<h3>Compras desta fatura</h3>';
				if ( count( $itens ) > 1 ) {
					$h .= self::filtros_fatura( $itens );
				}
				$h .= '<div class="cok-cartao cok-cartao-lista"><ul class="cok-itens cok-fatura-lista">';
				foreach ( $itens as $i ) {
					$desc = $i->descricao ? $i->descricao : (string) $i->grupo;
					$det  = array_filter( array(
						gmdate( 'd/m', strtotime( $i->data ) ),
						(string) $i->grupo,
						$i->parcelas ? 'parcela ' . (int) $i->parcela . '/' . (int) $i->parcelas : 'à vista',
						! empty( $i->reembolsavel ) ? 'a receber' : '',
					) );
					$v    = (int) $i->valor_centavos;
					$h   .= '<li data-v="' . $v . '" data-d="' . esc_attr( (string) $i->data ) . '" data-n="' . esc_attr( mb_strtolower( $desc ) ) . '" data-g="' . esc_attr( (string) $i->grupo ) . '" data-t="' . esc_attr( (string) $i->titular ) . '" data-p="' . ( $i->parcelas ? 1 : 0 ) . '"><a class="cok-fatura-a" href="' . esc_url( self::url( array( 'aba' => 'editar', 'id' => (int) $i->id ) ) ) . '">'
						. '<span class="cok-fatura-txt"><span class="cok-fatura-tit"><strong>' . esc_html( $desc ) . '</strong>'
						. ( $i->titular ? '<span class="cok-tag">' . esc_html( (string) $i->titular ) . '</span>' : '' )
						. '</span><small>' . esc_html( implode( ' · ', $det ) ) . '</small></span>'
						. '<strong class="cok-val' . ( $v < 0 ? ' cok-pos' : '' ) . '">' . self::m( $v ) . '</strong></a></li>';
				}
				$h .= '</ul><div class="cok-total-linha"><span>Total da fatura</span><strong class="cok-val">' . self::m( $soma ) . '</strong></div></div>';
				$h .= self::caixa_pagamento( $cid, $meio_c, $mes, $soma );
			}
		}
		return $h;
	}

	/** Ordenar e filtrar as compras da fatura (tudo no celular, sem recarregar; o JS lê os data- de cada linha). */
	private static function filtros_fatura( array $itens ) {
		$quem = array();
		$cats = array();
		foreach ( $itens as $i ) {
			if ( $i->titular ) {
				$quem[ (string) $i->titular ] = true;
			}
			if ( $i->grupo ) {
				$cats[ (string) $i->grupo ] = true;
			}
		}
		ksort( $quem );
		ksort( $cats );
		$h  = '<div class="cok-fatura-filtros" data-fatura-filtros>';
		$h .= '<input type="search" data-f="busca" placeholder="Buscar compra" aria-label="Buscar compra" autocomplete="off">';
		$h .= '<div class="cok-filtros-linha"><label><span>Ordenar</span><select data-f="ordem">'
			. '<option value="data">Data (mais antiga)</option><option value="data-desc">Data (mais recente)</option>'
			. '<option value="maior">Maior valor</option><option value="menor">Menor valor</option>'
			. '<option value="nome">Nome (A a Z)</option><option value="cat">Categoria</option></select></label>';
		$h .= '<label><span>Tipo</span><select data-f="tipo"><option value="">Todas</option><option value="vista">À vista</option><option value="parcelada">Parceladas</option></select></label>';
		if ( count( $quem ) > 1 ) {
			$h .= '<label><span>De quem</span><select data-f="quem"><option value="">Todos</option>';
			foreach ( array_keys( $quem ) as $q ) {
				$h .= '<option value="' . esc_attr( $q ) . '">' . esc_html( $q ) . '</option>';
			}
			$h .= '</select></label>';
		}
		if ( count( $cats ) > 1 ) {
			$h .= '<label><span>Categoria</span><select data-f="cat"><option value="">Todas</option>';
			foreach ( array_keys( $cats ) as $c ) {
				$h .= '<option value="' . esc_attr( $c ) . '">' . esc_html( $c ) . '</option>';
			}
			$h .= '</select></label>';
		}
		$h .= '</div><div class="cok-filtros-res" aria-live="polite"><span data-f="res"></span> <button type="button" class="cok-mini" data-f="limpar" hidden>Limpar filtros</button></div></div>';
		return $h;
	}

	/* ---------------- Aba Contas fixas ---------------- */

	private static function aba_fixas( $cid ) {
		$h      = '<p class="cok-nota">O que se repete: salário, pró-labore, 13º, férias, aluguel, energia, escola... Cadastre uma vez e ele aparece sozinho nos próximos 12 meses. Você escolhe se entra sozinho no dia ou se fica como <em>previsto</em> até você confirmar.</p>';
		$fixas  = Carteiraok_Lancamentos::fixas( $cid );
		$meios  = array();
		foreach ( Carteiraok_Carteira::meios( $cid, false ) as $m ) {
			$meios[ (int) $m->id ] = $m;
		}
		$secoes = array(
			'entrada' => array( 'Entradas fixas', 'Nova entrada fixa (salário, pró-labore, 13º...)' ),
			'saida'   => array( 'Contas fixas', 'Nova conta fixa' ),
		);
		foreach ( $secoes as $tipo => $sec ) {
			$cards = '';
			$todo_mes = 0;
			foreach ( $fixas as $f ) {
				$eh = 'entrada' === $tipo ? 'entrada' === $f->tipo : 'entrada' !== $f->tipo;
				if ( ! $eh ) {
					continue;
				}
				if ( 'mensal' === ( $f->frequencia ?: 'mensal' ) ) {
					$todo_mes += (int) $f->valor_centavos;
				}
				$cards .= self::card_fixa( $cid, $f, $meios );
			}
			$h .= '<div class="cok-secao-meios"><h3>' . esc_html( $sec[0] ) . '</h3>' . ( $todo_mes ? '<span class="cok-secao-total">Todo mês <strong>' . self::m( $todo_mes ) . '</strong></span>' : '' ) . '</div>';
			if ( $cards ) {
				$h .= '<div class="cok-cards-meios">' . $cards . '</div>';
			} else {
				$h .= '<p class="cok-nota">' . ( 'entrada' === $tipo ? 'Nenhuma ainda. Comece pelo salário ou pró-labore.' : 'Nenhuma ainda.' ) . '</p>';
			}
			$h .= '<details class="cok-det cok-novo-meio"' . ( ! $cards && 'entrada' === $tipo ? ' open' : '' ) . '><summary>+ ' . esc_html( $sec[1] ) . '</summary>' . self::form_fixa( $cid, null, $tipo ) . '</details>';
		}
		return $h;
	}

	/**
	 * O que a carteira já lançou (descrição => tipo, grupo, de quem é), para o JS sugerir grupo e
	 * "de quem é" enquanto a pessoa digita. Só os dados da própria carteira, na própria página.
	 */
	private static function dicas_json( $cid ) {
		global $wpdb;
		$linhas = $wpdb->get_results( $wpdb->prepare(
			'SELECT descricao, tipo, grupo_id, titular_id FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' WHERE carteira_id = %d AND grupo_id IS NOT NULL AND descricao <> \'\' ORDER BY id DESC LIMIT 600',
			$cid
		) );
		$fixas = $wpdb->get_results( $wpdb->prepare(
			'SELECT descricao, tipo, grupo_id, titular_id FROM ' . Carteiraok_DB::tabela( 'recorrentes' ) . ' WHERE carteira_id = %d AND grupo_id IS NOT NULL ORDER BY id DESC LIMIT 100',
			$cid
		) );
		$visto = array();
		$lista = array();
		foreach ( array_merge( $fixas, $linhas ) as $l ) {
			$k = mb_strtolower( trim( $l->descricao ) );
			if ( isset( $visto[ $k ] ) || count( $lista ) >= 300 ) {
				continue;
			}
			$visto[ $k ] = 1;
			$lista[]     = array( $l->descricao, $l->tipo, (int) $l->grupo_id, (int) $l->titular_id );
		}
		return '<script type="application/json" id="cok-dicas">' . wp_json_encode( $lista, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . '</script>';
	}

	/** Nome curto da repetição de uma fixa. */
	private static function texto_frequencia( $f ) {
		$meses = array( 1 => 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez' );
		$mes   = $meses[ (int) substr( $f->inicio, 5, 2 ) ] ?? '';
		list( $u, $q ) = Carteiraok_Lancamentos::intervalo_da_fixa( $f );
		if ( 'custom' === ( $f->frequencia ?: 'mensal' ) ) {
			$nomes = array( 'dia' => array( 'dia', 'dias' ), 'semana' => array( 'semana', 'semanas' ), 'mes' => array( 'mês', 'meses' ), 'ano' => array( 'ano', 'anos' ) );
			return 'a cada ' . ( $q > 1 ? $q . ' ' . $nomes[ $u ][1] : $nomes[ $u ][0] ) . ( in_array( $u, array( 'dia', 'semana' ), true ) ? '' : ' (desde ' . $mes . ')' );
		}
		switch ( $f->frequencia ?: 'mensal' ) {
			case 'diaria':
				return 'todo dia';
			case 'semanal':
				return 'toda semana';
			case 'anual':
				return 'todo ano em ' . $mes;
			case 'semestral':
				return 'a cada 6 meses (desde ' . $mes . ')';
			case 'trimestral':
				return 'a cada 3 meses (desde ' . $mes . ')';
			case 'bimestral':
				return 'a cada 2 meses (desde ' . $mes . ')';
		}
		return 'todo mês';
	}

	private static function card_fixa( $cid, $f, $meios ) {
		$entrada = 'entrada' === $f->tipo;
		$meio    = $f->meio_id && isset( $meios[ (int) $f->meio_id ] ) ? $meios[ (int) $f->meio_id ] : null;
		$icone   = $meio ? self::icone_meio( $meio, 38 ) : '<span class="cok-emoji-meio">' . ( $entrada ? '💰' : '🧾' ) . '</span>';
		$sub     = ( Carteiraok_Lancamentos::passo_dias( $f ) ? 'Desde ' . gmdate( 'd/m/Y', strtotime( Carteiraok_Lancamentos::primeira_data( $f->inicio, $f->dia ) ) ) : 'Dia ' . (int) $f->dia ) . ' · ' . self::texto_frequencia( $f ) . ( $meio ? ' · ' . ( $entrada ? 'cai no ' : '' ) . $meio->apelido : '' );
		$h  = '<div class="cok-card-meio">';
		$h .= '<div class="cok-card-topo"><span class="cok-card-icone' . ( $meio && Carteiraok_Logos::url( $meio ) ? ' cok-com-logo' : '' ) . '" aria-hidden="true">' . $icone . '</span><div><strong class="cok-card-nome">' . esc_html( $f->descricao ) . '</strong><span class="cok-card-sub">' . esc_html( $sub ) . '</span></div></div>';
		if ( (float) $f->percentual > 0 ) {
			$h .= '<div class="cok-card-valor">' . esc_html( rtrim( rtrim( number_format( (float) $f->percentual, 2, ',', '' ), '0' ), ',' ) ) . '% <small>das entradas</small></div>';
		} else {
			$h .= '<div class="cok-card-valor' . ( $entrada ? ' cok-pos' : '' ) . '">' . ( $f->valor_variavel ? '<small>~</small>' : '' ) . self::m( $f->valor_centavos ) . '</div>';
		}
		$tags = '<span class="cok-card-tags">' . ( $f->automatico ? '<span class="cok-tag cok-tag-auto">entra sozinho</span>' : '<span class="cok-tag">eu confirmo</span>' ) . ( $f->valor_variavel ? ' <span class="cok-tag">valor varia</span>' : '' ) . ( $f->fim ? ' <span class="cok-tag">até ' . esc_html( gmdate( 'm/Y', strtotime( $f->fim ) ) ) . '</span>' : '' ) . '</span>';
		$h .= '<div class="cok-card-acoes">' . $tags . '<details><summary>Editar</summary>' . self::form_fixa( $cid, $f, $f->tipo ) . '</details>';
		$h .= self::form_inicio( 'desligar_fixa', 'cok-card-apagar' ) . '<input type="hidden" name="id" value="' . (int) $f->id . '"><button data-confirma="Parar de repetir ' . esc_attr( $f->descricao ) . '? O que já entrou ou foi pago continua.">Parar</button></form>';
		return $h . '</div></div>';
	}

	/** "Quando chegar o dia": eu confirmo / entra sozinho. */
	private static function escolha_automatico( $auto = 0 ) {
		return '<fieldset class="cok-escolha"><legend>Quando chegar o dia</legend>'
			. '<label class="cok-check"><input type="radio" name="automatico" value="0"' . checked( $auto, 0, false ) . '> <span><strong>Eu confirmo</strong> — fica como previsto até eu confirmar (e corrigir o valor, se mudou)</span></label>'
			. '<label class="cok-check"><input type="radio" name="automatico" value="1"' . checked( $auto, 1, false ) . '> <span><strong>Entra sozinho</strong> — no dia já conta como recebido/pago e entra no saldo</span></label></fieldset>';
	}

	/** <select> da repetição. $com_nao = primeira opção "Não repete". */
	private static function select_frequencia( $atual = 'mensal', $com_nao = false ) {
		$h = '<select name="frequencia">' . ( $com_nao ? '<option value="">Não, só esta vez</option>' : '' );
		foreach ( array( 'diaria' => 'Todo dia', 'semanal' => 'Toda semana', 'mensal' => 'Todo mês', 'bimestral' => 'A cada 2 meses', 'trimestral' => 'A cada 3 meses', 'semestral' => 'A cada 6 meses', 'anual' => 'Uma vez por ano (13º, férias, IPVA...)', 'custom' => 'Personalizado…' ) as $fr => $rot ) {
			$h .= '<option value="' . $fr . '"' . selected( $atual, $fr, false ) . '>' . $rot . '</option>';
		}
		return $h . '</select>';
	}

	/** Campo "Até" das contas que repetem: aceita o mês final ou quantas parcelas são (o JS calcula e preenche). */
	private static function campo_fim( $valor ) {
		return '<div class="cok-campo-fim"><label>Até (vazio se não tem fim) <input type="text" name="fim" data-fim value="' . esc_attr( $valor ) . '" placeholder="ex.: 2030-12 ou 60 meses" autocomplete="off" maxlength="20"></label>'
			. '<button type="button" class="cok-info" aria-expanded="false" aria-label="Como preencher o Até">?</button>'
			. '<div class="cok-balao" hidden><strong>Quando a conta termina</strong><br>'
			. 'Digite o <b>mês da última parcela</b> (ex.: <code>2030-12</code> ou <code>12/2030</code>) <b>ou quantas parcelas são</b> (ex.: <code>60</code> ou <code>60 meses</code>). '
			. 'Se digitar a quantidade, o Carteiraok conta a partir da data da 1ª parcela e troca pelo mês certo. Vazio = não tem fim.</div>'
			. '<p class="cok-fim-res" aria-live="polite"></p></div>';
	}

	/** "A cada __ dia(s)/semana(s)/mês(es)/ano(s)" do Repete personalizado (aparece quando a opção Personalizado é escolhida). */
	private static function bloco_repete_custom( $f = null ) {
		$unid = $f && ! empty( $f->intervalo_unid ) ? $f->intervalo_unid : 'mes';
		$qtd  = $f && ! empty( $f->intervalo_qtd ) ? (int) $f->intervalo_qtd : 1;
		$h    = '<div class="cok-rep-custom" hidden><label>A cada <span class="cok-intervalo-linha"><input type="number" name="rep_qtd" min="1" max="365" value="' . $qtd . '" inputmode="numeric"><select name="rep_unid">';
		foreach ( array( 'dia' => 'dia(s)', 'semana' => 'semana(s)', 'mes' => 'mês(es)', 'ano' => 'ano(s)' ) as $k => $r ) {
			$h .= '<option value="' . $k . '"' . selected( $unid, $k, false ) . '>' . $r . '</option>';
		}
		return $h . '</select></span></label></div>';
	}

	/** Formulário de entrada/conta fixa (nova ou editar). */
	private static function form_fixa( $cid, $f, $tipo ) {
		$v = function ( $campo, $padrao = '' ) use ( $f ) {
			return $f && isset( $f->$campo ) ? $f->$campo : $padrao;
		};
		$tipo = $f ? $f->tipo : $tipo;
		$h    = self::form_inicio( 'salvar_fixa', 'cok-form cok-form-fixa' ) . ( $f ? '<input type="hidden" name="id" value="' . (int) $f->id . '">' : '' );
		$h   .= '<div class="cok-tipos">';
		foreach ( array( 'entrada' => 'Entrada', 'saida' => 'Saída', 'investimento' => 'Investimento' ) as $t => $rot ) {
			$h .= '<label><input type="radio" name="tipo" value="' . $t . '"' . checked( $tipo, $t, false ) . '> <span>' . $rot . '</span></label>';
		}
		$h .= '</div>';
		if ( ! $f ) {
			$h .= '<div class="cok-atalhos" data-so-tipo="entrada"><span class="cok-rotulo">Atalhos</span>';
			foreach ( array( array( 'Salário', 'mensal', '' ), array( 'Pró-labore', 'mensal', '' ), array( '13º salário – 1ª parcela', 'anual', '11' ), array( '13º salário – 2ª parcela', 'anual', '12' ), array( 'Férias', 'anual', '' ), array( 'Aluguel recebido', 'mensal', '' ) ) as $a ) {
				$h .= '<button type="button" class="cok-chip" data-nome="' . esc_attr( $a[0] ) . '" data-freq="' . esc_attr( $a[1] ) . '" data-mes="' . esc_attr( $a[2] ) . '">' . esc_html( $a[0] ) . '</button>';
			}
			$h .= '</div>';
			$h .= '<div class="cok-atalhos" data-so-tipo="saida"><span class="cok-rotulo">Atalhos</span>';
			foreach ( array( array( 'Dízimo', 'mensal', '', '10' ), array( 'Aluguel', 'mensal', '', '' ), array( 'Energia', 'mensal', '', '' ), array( 'Água', 'mensal', '', '' ), array( 'Internet', 'mensal', '', '' ), array( 'Escola', 'mensal', '', '' ), array( 'IPVA', 'anual', '', '' ) ) as $a ) {
				$h .= '<button type="button" class="cok-chip" data-nome="' . esc_attr( $a[0] ) . '" data-freq="' . esc_attr( $a[1] ) . '" data-mes="' . esc_attr( $a[2] ) . '" data-pct="' . esc_attr( $a[3] ) . '">' . esc_html( $a[0] ) . ( $a[3] ? ' (' . esc_html( $a[3] ) . '%)' : '' ) . '</button>';
			}
			$h .= '</div>';
		}
		$pct = $f && (float) $f->percentual > 0 ? (float) $f->percentual : 0;
		$h .= '<label>Nome <input type="text" name="descricao" required maxlength="120" value="' . esc_attr( $v( 'descricao' ) ) . '" placeholder="ex.: Salário Roni, Energia"></label>';
		$h .= '<fieldset class="cok-escolha cok-modo" data-so-tipo="saida investimento"><legend>Como é o valor</legend>'
			. '<label class="cok-check"><input type="radio" name="modo" value="fixo"' . checked( $pct > 0, false, false ) . '> <span><strong>Valor em reais</strong></span></label>'
			. '<label class="cok-check"><input type="radio" name="modo" value="percentual"' . checked( $pct > 0, true, false ) . '> <span><strong>% de tudo que entrou no mês</strong> — ex.: dízimo, 10%</span></label></fieldset>';
		$h .= '<label class="cok-so-pct">% das entradas do mês <input type="text" name="percentual" inputmode="decimal" maxlength="6" value="' . ( $pct ? esc_attr( rtrim( rtrim( number_format( $pct, 2, ',', '' ), '0' ), ',' ) ) : '' ) . '" placeholder="10"></label>';
		$h .= '<p class="cok-nota cok-so-pct">Todo mês o valor é calculado sobre as entradas daquele mês (as recebidas e as previstas) e acompanha quando elas mudam, até você marcar como pago.</p>';
		$h .= '<label class="cok-so-fixo">Valor <input type="text" name="valor" inputmode="decimal" required value="' . ( $f && ! $pct ? esc_attr( number_format( $f->valor_centavos / 100, 2, ',', '.' ) ) : '' ) . '" placeholder="0,00"></label>';
		$h .= '<label class="cok-check cok-so-fixo"><input type="checkbox" name="valor_variavel" value="1"' . checked( (int) $v( 'valor_variavel', 0 ), 1, false ) . '> O valor muda (o valor acima é uma estimativa)</label>';
		$h .= '<label>Repete ' . self::select_frequencia( $v( 'frequencia', 'mensal' ) ) . '</label>' . self::bloco_repete_custom( $f );
		$h .= '<label><span data-so-tipo="entrada">Dia que cai na conta</span><span data-so-tipo="saida investimento">Dia do vencimento</span> <input type="number" name="dia" min="1" max="31" required value="' . (int) $v( 'dia', 5 ) . '"></label>';
		$h .= '<label><span data-so-tipo="entrada">Primeiro mês (no anual, o mês em que cai)</span><span data-so-tipo="saida investimento">A partir de</span> <input type="month" name="inicio" value="' . esc_attr( $f ? substr( $f->inicio, 0, 7 ) : Carteiraok_Util::agora( 'Y-m' ) ) . '"></label>';
		$h .= '<p class="cok-aviso-antigo" role="alert" hidden></p>';
		$h .= '<label><span data-so-tipo="entrada">Cai em</span><span data-so-tipo="saida investimento">Pago com</span> ' . self::select_meios( $cid, 'meio_id', (int) $v( 'meio_id', 0 ) ) . '</label>';
		$h .= self::escolha_automatico( (int) $v( 'automatico', 0 ) );
		$h .= '<label>Grupo ' . self::select_grupos( $cid, 'grupo_id', (int) $v( 'grupo_id', 0 ) ) . '</label>';
		$h .= '<label>De quem é ' . self::select_titulares( $cid, 'titular_id', (int) $v( 'titular_id', 0 ) ) . '</label>';
		$h .= self::campo_fim( $f && $f->fim ? substr( $f->fim, 0, 7 ) : '' );
		$h .= '<p class="cok-nota" data-so-tipo="entrada">13º costuma vir em duas parcelas (novembro e dezembro): cadastre as duas, cada uma "uma vez por ano".</p>';
		return $h . '<p><button class="cok-botao">' . ( $f ? 'Salvar' : 'Adicionar' ) . '</button></p></form>';
	}

	/* ---------------- Aba Cadastros ---------------- */

	private static function aba_cadastros( $cid ) {
		$meios  = Carteiraok_Carteira::meios( $cid );
		$nomes_t = array();
		foreach ( Carteiraok_Carteira::titulares( $cid ) as $t ) {
			$nomes_t[ (int) $t->id ] = $t->nome;
		}
		$grupos = array( 'banco' => array( 'Bancos', array() ), 'cartao' => array( 'Cartões', array() ), 'dinheiro' => array( 'Dinheiro', array() ) );
		foreach ( $meios as $m ) {
			$grupos[ isset( $grupos[ $m->tipo ] ) ? $m->tipo : 'banco' ][1][] = $m;
		}
		$h = '';
		foreach ( $grupos as $tipo => $g ) {
			if ( ! $g[1] ) {
				continue;
			}
			$cards = '';
			$total = 0;
			$tem_saldo = false;
			foreach ( $g[1] as $m ) {
				$cards .= self::card_meio( $cid, $m, $nomes_t, $saldo );
				if ( null !== $saldo ) {
					$total    += $saldo;
					$tem_saldo = true;
				}
			}
			$h .= '<div class="cok-secao-meios"><h3>' . esc_html( $g[0] ) . '</h3>' . ( $tem_saldo && count( $g[1] ) > 1 ? '<span class="cok-secao-total">Total <strong class="' . ( $total < 0 ? 'cok-neg' : '' ) . '">' . self::m( $total ) . '</strong></span>' : '' ) . '</div>';
			$h .= '<div class="cok-cards-meios">' . $cards . '</div>';
		}
		$h .= $meios ? '<details class="cok-det cok-novo-meio"><summary>+ Adicionar banco, cartão ou dinheiro</summary>' : '<h3>Seus bancos, cartões e dinheiro</h3><p class="cok-nota">Comece pelos bancos, com o saldo de hoje. Depois os cartões.</p>';
		$h .= self::form_inicio( 'salvar_meio', 'cok-form', true );
		$h .= '<div class="cok-tipos"><label><input type="radio" name="tipo" value="banco" checked> <span>🏦 Banco</span></label><label><input type="radio" name="tipo" value="cartao"> <span>💳 Cartão</span></label><label><input type="radio" name="tipo" value="dinheiro"> <span>💵 Dinheiro</span></label></div>';
		$h .= self::escolher_banco();
		$h .= '<label>Apelido <input type="text" name="apelido" required maxlength="60" placeholder="ex.: Itaú Personnalité, Nubank da empresa"></label>';
		$h .= '<label>Últimos 4 números (opcional) <input type="text" name="final4" inputmode="numeric" maxlength="4" pattern="\d{4}" placeholder="4443"></label>';
		$h .= '<div class="cok-so-banco-cad"><label>Saldo hoje (opcional) <input type="text" name="saldo" inputmode="decimal" placeholder="ex.: 3.250,00 (negativo: -500,00)"></label>'
			. '<label>Saldo do dia <input type="date" name="saldo_data" value="' . esc_attr( Carteiraok_Util::agora( 'Y-m-d' ) ) . '"></label>'
			. '<p class="cok-nota">Copie o saldo do app do banco. Ele é o ponto de partida: não conta como "entrou". Depois, o saldo anda com o que você lança neste banco.</p></div>';
		$h .= '<div class="cok-so-cartao-cad" hidden><label>Dia em que a fatura fecha <input type="number" name="dia_fechamento" min="1" max="31" placeholder="ex.: 28"></label>';
		$h .= '<label>Dia do vencimento <input type="number" name="dia_vencimento" min="1" max="31" placeholder="ex.: 5"></label></div>';
		$h .= '<label>De quem é ' . self::select_titulares( $cid, 'titular_id' ) . '</label>';
		$h .= '<p class="cok-nota">Nunca peça nem guarde o número completo do cartão, o código de segurança ou senhas.</p>';
		$h .= '<p><button class="cok-botao">Adicionar</button></p></form>' . ( $meios ? '</details>' : '' );

		$h .= '<h3>Pessoas e empresas ("de quem é")</h3><p class="cok-nota">Separe o que é seu, de quem mora com você e de cada empresa. Marque <strong>recebo de volta</strong> em quem te devolve o que você paga por ele (a empresa, um parente): os gastos dele já vêm com "vou receber de volta" marcado nas faturas e no Lançar.</p><ul class="cok-itens">';
		foreach ( Carteiraok_Carteira::titulares( $cid ) as $t ) {
			$h .= '<li><span>' . esc_html( $t->nome ) . ( 'empresa' === $t->tipo ? ' <span class="cok-tag">empresa</span>' : '' ) . ( $t->reembolsa ? ' <span class="cok-tag cok-tag-previsto">recebo de volta</span>' : '' ) . '</span>'
				. '<span class="cok-itens-acoes">' . self::form_inicio( 'titular_reembolsa', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $t->id . '"><input type="hidden" name="reembolsa" value="' . ( $t->reembolsa ? '0' : '1' ) . '"><button class="cok-mini">' . ( $t->reembolsa ? 'Não recebo de volta' : 'Recebo de volta' ) . '</button></form>'
				. self::form_inicio( 'desativar', 'cok-inline' ) . '<input type="hidden" name="o_que" value="titulares"><input type="hidden" name="id" value="' . (int) $t->id . '"><button class="cok-mini cok-perigo" data-confirma="Esconder este nome? Os lançamentos antigos continuam.">Esconder</button></form></span></li>';
		}
		$h .= '</ul>' . self::form_inicio( 'salvar_titular', 'cok-form cok-form-linha' );
		$h .= '<input type="text" name="nome" required maxlength="80" data-so="nome" placeholder="Nome (ex.: Fawkes, Pamila)"><select name="tipo"><option value="pessoa">Pessoa</option><option value="empresa">Empresa</option></select><label class="cok-check-mini"><input type="checkbox" name="reembolsa" value="1"> recebo de volta</label><button class="cok-botao">Adicionar</button></form>';

		$h .= '<h3 id="grupos">Grupos e subgrupos</h3><p class="cok-nota">Já vêm prontos. Mude o nome, a ordem (setas) ou o grupo de um subgrupo; crie os seus ou esconda os que não usa. Os lançamentos antigos acompanham o novo nome.</p>';
		$nomes_tipo = array( 'entrada' => 'Entradas', 'saida' => 'Saídas', 'investimento' => 'Investimentos' );
		foreach ( $nomes_tipo as $tipo => $rot ) {
			$grupos_tipo = Carteiraok_Carteira::grupos( $cid, $tipo );
			$h .= '<details class="cok-det"><summary>' . esc_html( $rot ) . '</summary><ul class="cok-itens">';
			foreach ( $grupos_tipo as $g ) {
				$h .= '<li class="cok-grupo-item">' . self::linha_grupo( $g, $grupos_tipo, false );
				if ( $g->filhos ) {
					$h .= '<ul>';
					foreach ( $g->filhos as $f ) {
						$h .= '<li>' . self::linha_grupo( $f, $grupos_tipo, true ) . '</li>';
					}
					$h .= '</ul>';
				}
				$h .= self::form_inicio( 'salvar_grupo', 'cok-form cok-form-linha' ) . '<input type="hidden" name="pai_id" value="' . (int) $g->id . '"><input type="text" name="nome" required maxlength="80" placeholder="Novo subgrupo em ' . esc_attr( $g->nome ) . '"><button class="cok-mini">Adicionar</button></form></li>';
			}
			$h .= '</ul>' . self::form_inicio( 'salvar_grupo', 'cok-form cok-form-linha' ) . '<input type="hidden" name="tipo" value="' . esc_attr( $tipo ) . '"><input type="text" name="nome" required maxlength="80" placeholder="Novo grupo de ' . esc_attr( mb_strtolower( $rot ) ) . '"><button class="cok-mini">Criar grupo</button></form></details>';
		}
		return $h . self::caixa_lugares( $cid );
	}

	/** Uma linha de grupo/subgrupo: nome editável, setas de ordem, (subgrupo) grupo a que pertence, Esconder. */
	private static function linha_grupo( $g, array $grupos_tipo, $filho ) {
		$h  = self::form_inicio( 'grupo_editar', 'cok-form cok-form-linha' ) . '<input type="hidden" name="id" value="' . (int) $g->id . '">';
		$h .= '<input type="text" name="nome" value="' . esc_attr( $g->nome ) . '" required maxlength="80" aria-label="Nome"' . ( $filho ? '' : ' style="font-weight:600"' ) . '>';
		if ( $filho ) {
			$h .= '<select name="pai_id" aria-label="Grupo">';
			foreach ( $grupos_tipo as $p ) {
				$h .= '<option value="' . (int) $p->id . '"' . selected( (int) $g->pai_id, (int) $p->id, false ) . '>' . esc_html( $p->nome ) . '</option>';
			}
			$h .= '</select>';
		}
		$h .= '<button class="cok-mini">Salvar</button></form>';
		foreach ( array( 'sobe' => '↑', 'desce' => '↓' ) as $dir => $seta ) {
			$h .= self::form_inicio( 'grupo_mover', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $g->id . '"><input type="hidden" name="dir" value="' . esc_attr( $dir ) . '"><button class="cok-mini" aria-label="' . ( 'sobe' === $dir ? 'Subir' : 'Descer' ) . '">' . $seta . '</button></form>';
		}
		$h .= self::form_inicio( 'desativar', 'cok-inline' ) . '<input type="hidden" name="o_que" value="grupos"><input type="hidden" name="id" value="' . (int) $g->id . '"><button class="cok-mini cok-perigo" data-confirma="' . ( $filho ? 'Esconder este subgrupo?' : 'Esconder este grupo e seus subgrupos?' ) . '">Esconder</button></form>';
		return $h;
	}

	/** Só categorias de saída (para Lugares e categorias). */
	private static function select_saidas( $cid, $nome, $atual = 0 ) {
		$h = '<select name="' . esc_attr( $nome ) . '"><option value="">— sem categoria —</option>';
		foreach ( Carteiraok_Carteira::grupos( $cid, 'saida' ) as $g ) {
			if ( ! $g->filhos ) {
				$h .= '<option value="' . (int) $g->id . '"' . selected( (int) $atual, (int) $g->id, false ) . '>' . esc_html( $g->nome ) . '</option>';
				continue;
			}
			$h .= '<optgroup label="' . esc_attr( $g->nome ) . '">';
			foreach ( $g->filhos as $f ) {
				$h .= '<option value="' . (int) $f->id . '"' . selected( (int) $atual, (int) $f->id, false ) . '>' . esc_html( $f->nome ) . '</option>';
			}
			$h .= '</optgroup>';
		}
		return $h . '</select>';
	}

	/** Cadastros › Lugares e categorias: tipos de lugar (editáveis) e lojas aprendidas. */
	private static function caixa_lugares( $cid ) {
		$h  = '<h3 id="lugares">Lugares e categorias</h3>';
		$h .= '<p class="cok-nota">É assim que o Carteiraok escolhe a categoria sozinho, na fatura, na foto da nota, nas frases do WhatsApp, nos avisos do celular e nos lugares que o Claude indica. Primeiro valem as lojas que você corrigiu, depois o que você já lançou antes e, por fim, o tipo de lugar.</p>';
		$h .= '<details class="cok-det"><summary>Tipos de lugar</summary><p class="cok-nota">Se a descrição tiver uma destas palavras, vai para a categoria escolhida. Separe as palavras por vírgula; vale o começo da palavra ("abastec" pega "abastecimento").</p><ul class="cok-itens">';
		foreach ( Carteiraok_Categorias::lugares( $cid ) as $l ) {
			$h .= '<li>' . self::form_inicio( 'lugar_salvar', 'cok-form cok-form-linha' ) . '<input type="hidden" name="id" value="' . (int) $l->id . '">';
			$h .= '<input type="text" name="nome" value="' . esc_attr( $l->nome ) . '" maxlength="120" style="max-width:12em">';
			$h .= '<input type="text" name="palavras" value="' . esc_attr( $l->palavras ) . '" maxlength="255">';
			$h .= self::select_saidas( $cid, 'grupo_id', $l->grupo_id ) . '<button class="cok-mini">Salvar</button></form>';
			$h .= self::form_inicio( 'lugar_apagar', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $l->id . '"><button class="cok-mini cok-perigo" data-confirma="Apagar este tipo de lugar?">Apagar</button></form></li>';
		}
		$h .= '</ul>' . self::form_inicio( 'lugar_salvar', 'cok-form cok-form-linha' ) . '<input type="text" name="nome" required maxlength="120" placeholder="Novo tipo (ex.: Academia)" style="max-width:12em"><input type="text" name="palavras" required maxlength="255" placeholder="palavras: academia, smartfit">' . self::select_saidas( $cid, 'grupo_id' ) . '<button class="cok-mini">Adicionar</button></form></details>';
		$notas = Carteiraok_Categorias::notas( $cid );
		$h    .= '<details class="cok-det"><summary>O que o robô aprendeu com você (' . count( $notas ) . ')</summary>';
		if ( ! $notas ) {
			$h .= '<p class="cok-nota">Nada ainda. Quando o robô perguntar e você explicar, ou você escrever no WhatsApp, por exemplo, "aprenda: Anthropic é assinatura, cartão 3226", a regra aparece aqui e você pode esquecê-la.</p>';
		} else {
			$h .= '<ul class="cok-itens">';
			foreach ( $notas as $n ) {
				$h .= '<li><span>' . esc_html( Carteiraok_Categorias::descrever_nota( $cid, $n ) ) . ( $n->nome && $n->nome !== $n->palavras ? ' <span class="cok-nota">(' . esc_html( $n->nome ) . ')</span>' : '' ) . '</span>';
				$h .= self::form_inicio( 'lugar_apagar', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $n->id . '"><button class="cok-mini cok-perigo" data-confirma="Esquecer esta regra?">Esquecer</button></form></li>';
			}
			$h .= '</ul>';
		}
		$h    .= '</details>';
		$lojas = Carteiraok_Categorias::lojas( $cid );
		$h    .= '<details class="cok-det"><summary>Lojas que você corrigiu (' . count( $lojas ) . ')</summary>';
		if ( ! $lojas ) {
			$h .= '<p class="cok-nota">Nenhuma ainda. Quando você trocar a categoria de um lançamento, a loja aparece aqui e passa a vir certa sozinha.</p>';
		} else {
			$h .= '<ul class="cok-itens">';
			foreach ( $lojas as $l ) {
				$h .= '<li>' . self::form_inicio( 'loja_mudar', 'cok-form cok-form-linha' ) . '<input type="hidden" name="id" value="' . (int) $l->id . '"><span>' . esc_html( $l->nome ) . '</span>' . self::select_saidas( $cid, 'grupo_id', $l->grupo_id ) . '<button class="cok-mini">Salvar</button></form>';
				$h .= self::form_inicio( 'lugar_apagar', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $l->id . '"><button class="cok-mini cok-perigo" data-confirma="Esquecer esta loja?">Esquecer</button></form></li>';
			}
			$h .= '</ul>';
		}
		return $h . '</details>';
	}

	/* ---------------- Aba Pessoas ---------------- */

	private static function aba_pessoas( $cid, $uid ) {
		$membros = Carteiraok_Carteira::membros( $cid );
		$h       = '<p class="cok-nota">Até ' . (int) Carteiraok_Util::config( 'max_membros' ) . ' pessoas lançam na mesma carteira, cada uma com o seu login e o seu WhatsApp. Cada lançamento guarda quem lançou.</p><ul class="cok-itens">';
		$sou_dono = false;
		foreach ( $membros as $m ) {
			$u = get_userdata( (int) $m->user_id );
			if ( (int) $m->user_id === $uid && 'dono' === $m->papel ) {
				$sou_dono = true;
			}
			$h .= '<li><span>' . esc_html( $u ? $u->display_name : 'Usuário removido' ) . ( 'dono' === $m->papel ? ' <span class="cok-tag">dono</span>' : '' ) . ( $m->whatsapp ? ' · WhatsApp final ' . esc_html( substr( $m->whatsapp, -4 ) ) : '' ) . '</span></li>';
		}
		$h .= '</ul>';
		if ( $sou_dono && count( $membros ) < (int) Carteiraok_Util::config( 'max_membros' ) ) {
			$link = get_transient( 'carteiraok_link_' . $cid );
			if ( $link ) {
				$h .= '<div class="cok-caixa cok-ok"><p>Mande este link para a outra pessoa (vale ' . (int) Carteiraok_Conta::CONVITE_DIAS . ' dias, uma vez só):</p><p><input type="text" class="cok-copiar" readonly value="' . esc_attr( $link ) . '"></p></div>';
			}
			$h .= self::form_inicio( 'convite' ) . '<p><button class="cok-botao">' . ( $link ? 'Gerar outro link' : 'Convidar outra pessoa' ) . '</button></p></form>';
		}
		$h .= '<p class="cok-nota">Seu nome, WhatsApp, senha, aviso do dia e exclusão da conta ficam em <a href="' . esc_url( self::url( array( 'aba' => 'conta' ) ) ) . '">Minha conta</a>.</p>';
		return $h;
	}

	/* ---------------- Aba Minha conta ---------------- */

	private static function aba_conta( $cid, $uid ) {
		$u        = wp_get_current_user();
		$eu       = null;
		foreach ( Carteiraok_Carteira::membros( $cid ) as $m ) {
			if ( (int) $m->user_id === $uid ) {
				$eu = $m;
			}
		}
		$sou_dono = $eu && 'dono' === $eu->papel;
		// Abas internas: sem JS aparece tudo, uma seção embaixo da outra; com JS, uma por vez (link #parte-...).
		$partes = array( 'dados' => 'Meus dados', 'celular' => 'Celular', 'avisos' => 'Avisos', 'claude' => 'Assistentes de IA', 'privacidade' => 'Baixar ou excluir' );
		if ( ! $eu ) {
			unset( $partes['avisos'] );
		}
		$h = '<nav class="cok-subabas" aria-label="Partes de Minha conta">';
		foreach ( $partes as $k => $n ) {
			$h .= '<a href="#parte-' . $k . '" data-parte="' . $k . '">' . esc_html( $n ) . '</a>';
		}
		$h .= '</nav><section class="cok-parte" id="parte-dados" data-parte="dados">';
		$h .= '<h3>Seus dados</h3>' . self::form_inicio( 'salvar_conta' );
		$h .= '<p><label>Nome<br><input type="text" name="nome" required value="' . esc_attr( $u->display_name ) . '"></label></p>';
		$h .= '<p><label>E-mail (para entrar)<br><input type="email" name="email" required value="' . esc_attr( $u->user_email ) . '"></label></p>';
		$h .= '<p><label>WhatsApp com DDD<br><input type="tel" name="whatsapp" inputmode="tel" value="' . esc_attr( $eu ? (string) $eu->whatsapp : '' ) . '"></label></p>';
		$h .= '<p class="cok-nota">É por este número que o robô do WhatsApp sabe que a mensagem é sua.' . ( $sou_dono ? ' Você é o dono da carteira.' : '' ) . '</p>';
		$h .= '<p><label>Nos lançamentos, você é<br><select name="titular_eu"><option value="0">(ninguém escolhido)</option>';
		$eu_tit = Carteiraok_Rapido::titular_da_pessoa( $cid, $uid );
		foreach ( Carteiraok_Carteira::titulares( $cid ) as $t ) {
			if ( 'pessoa' === $t->tipo ) {
				$h .= '<option value="' . (int) $t->id . '"' . selected( $eu_tit, (int) $t->id, false ) . '>' . esc_html( $t->nome ) . '</option>';
			}
		}
		$h .= '</select></label><br><span class="cok-nota">O que você lançar pelo celular, WhatsApp ou assistente de IA já sai com esse nome em "De quem é".</span></p>';
		$h .= '<p><button class="cok-botao">Salvar</button></p></form>';

		$h .= '<h3>Trocar a senha</h3>' . self::form_inicio( 'trocar_senha' );
		$h .= '<p><label>Senha atual<br><input type="password" name="atual" required autocomplete="current-password"></label></p>';
		$h .= '<p><label>Nova senha (8 ou mais caracteres)<br><input type="password" name="nova" required minlength="8" autocomplete="new-password"></label></p>';
		$h .= '<p><label>Repita a nova senha<br><input type="password" name="nova2" required minlength="8" autocomplete="new-password"></label></p>';
		$h .= '<p><button class="cok-botao">Trocar a senha</button></p></form></section>';

		$h .= '<section class="cok-parte" id="parte-celular" data-parte="celular">' . self::caixa_captura( $uid ) . '</section>';
		if ( $eu ) {
			$h  .= '<section class="cok-parte" id="parte-avisos" data-parte="avisos">';
			$pf  = Carteiraok_Avisos::prefs( $eu );
			$h  .= '<h3>Aviso do dia</h3><p class="cok-nota">Todo dia, só quando há algo: contas que vencem hoje, amanhã e daqui a 3 dias, fatura que fecha ou vence, e no dia 1º como o mês fechou. Pelo WhatsApp, mandar "bom dia" ao robô traz a mesma agenda na hora.</p>';
			$h  .= self::form_inicio( 'salvar_avisos' ) . '<p><label><input type="checkbox" name="avisos" value="1"' . checked( $pf['ligado'], true, false ) . '> Quero receber o aviso do dia</label></p><p><label>Por onde <select name="avisos_canal">';
			foreach ( Carteiraok_Avisos::CANAIS as $k => $n ) {
				$h .= '<option value="' . esc_attr( $k ) . '"' . selected( $pf['canal'], $k, false ) . '>' . esc_html( $n ) . '</option>';
			}
			$h .= '</select></label> <label>A partir das <select name="avisos_hora">';
			for ( $i = 5; $i <= 12; $i++ ) {
				$h .= '<option value="' . $i . '"' . selected( $pf['hora'], $i, false ) . '>' . $i . 'h</option>';
			}
			$h .= '</select></label></p>' . ( 'whatsapp' === $pf['canal'] && ! $eu->whatsapp ? '<p class="cok-nota">Sem WhatsApp cadastrado, o aviso vai por e-mail.</p>' : '' );
			$h .= '<p><label><input type="checkbox" name="semana" value="1"' . checked( Carteiraok_Avisos::quer_semana( $uid ), true, false ) . '> Quero o resumo da semana no domingo às 18h</label><br><span class="cok-nota">Quanto gastou, comparação com a semana anterior, onde mais gastou e o que vence na semana seguinte. Vai pelo WhatsApp se você falou com o robô nas últimas 23 horas; senão, por e-mail.</span></p>';
			$h .= '<h3>Perguntas do robô</h3><p class="cok-nota">Quando o robô do WhatsApp não tem certeza (compra sem categoria, data esquisita, mensagem que ele não entendeu), ele pergunta e aprende com a sua resposta. Se achar que está perguntando demais, diminua aqui. Corrigir pelo painel ou ensinar com "aprenda: ..." continua funcionando em qualquer opção.</p><p><select name="robo_perguntas">';
			foreach ( Carteiraok_Robo::NIVEIS as $k => $n ) {
				$h .= '<option value="' . esc_attr( $k ) . '"' . selected( Carteiraok_Robo::nivel( $uid ), $k, false ) . '>' . esc_html( $n ) . '</option>';
			}
			$h .= '</select></p>';
			$h .= '<p><button class="cok-botao">Salvar</button></p></form></section>';
		}
		$h .= '<section class="cok-parte" id="parte-claude" data-parte="claude">' . self::caixa_claude( $uid );
		$h .= self::caixa_localizacao( $uid, Carteiraok_Carteira::da_pessoa( $uid ) ) . '</section>';
		$h .= '<section class="cok-parte" id="parte-privacidade" data-parte="privacidade"><h3>Baixar ou excluir</h3><p><a class="cok-botao cok-claro" href="' . esc_url( Carteiraok_Privacidade::url_baixar() ) . '">Baixar meus lançamentos (planilha)</a></p>';
		$h .= '<details class="cok-perigo"><summary>Excluir minha conta</summary>';
		$h .= '<p class="cok-nota">' . ( $sou_dono
			? 'Você é o dono: a carteira inteira será apagada (lançamentos, cartões, grupos, fixas) e também a conta de quem participa dela. Não dá para desfazer. Baixe a planilha antes.'
			: 'Você sai da carteira e sua conta é apagada. Os lançamentos continuam com o dono da carteira.' ) . '</p>';
		$h .= self::form_inicio( 'excluir_conta' ) . '<p><label>Sua senha<br><input type="password" name="senha" required autocomplete="current-password"></label></p>';
		$h .= '<p><label>Digite EXCLUIR para confirmar<br><input type="text" name="confirma" required autocomplete="off"></label></p>';
		$h .= '<p><button class="cok-botao cok-vermelho" data-confirma="Excluir a conta de vez?">Excluir minha conta</button></p></form></details></section>';
		return $h;
	}

	/** Localização (OwnTracks) e lugares que o Claude indicou (pendências). */
	private static function caixa_localizacao( $uid, $cid ) {
		$h      = '';
		$abert  = $cid ? Carteiraok_Pendencias::abertas( $cid, $uid ) : array();
		$expir  = $cid ? Carteiraok_Pendencias::expiradas( $cid, $uid ) : array();
		if ( Carteiraok_Localizacao::permitido() ) {
			$lig   = Carteiraok_Localizacao::ligado( $uid );
			$nova  = get_transient( 'carteiraok_local_nova_' . $uid );
			if ( $nova ) {
				delete_transient( 'carteiraok_local_nova_' . $uid );
			}
			$h .= '<h3 id="localizacao">Localização</h3>';
			$h .= '<p class="cok-nota">Com o app gratuito <strong>OwnTracks</strong> no celular, o assistente de IA que você liberar sabe onde você está quando você pergunta ("tem vidraçaria aberta perto de mim?", "onde eu estava ontem às 15h?") e o robô percebe quando você parou num lugar que ele indicou. Só você vê. As posições são apagadas sozinhas depois do prazo que você escolher.</p>';
			if ( ! $lig ) {
				$h .= '<p>Desligada' . ( Carteiraok_Localizacao::ultima( $uid ) ? ' (o histórico continua guardado até o prazo)' : '' ) . '.</p>';
				$h .= self::form_inicio( 'local_ligar' ) . '<button class="cok-botao">Ligar a localização</button></form>';
			} else {
				$u = Carteiraok_Localizacao::ultima( $uid );
				if ( $u ) {
					$e   = Carteiraok_Localizacao::endereco( $u->lat, $u->lon );
					$h  .= '<p>✅ Ligada. Última posição: <strong>' . esc_html( Carteiraok_Localizacao::bahia( $u->registrado_em ) ) . '</strong>' . ( $e ? ' · ' . esc_html( $e['texto'] ) : '' ) . ( null !== $u->bateria ? ' · bateria ' . (int) $u->bateria . '%' : '' ) . '</p>';
				} else {
					$h .= '<p>✅ Ligada. Ainda não chegou nenhuma posição: configure o OwnTracks abaixo.</p>';
				}
				if ( $nova ) {
					$h .= '<div class="cok-caixa-chave"><p><strong>Dados para o OwnTracks (copie a senha agora: ela não aparece de novo):</strong></p>';
					$h .= '<p>Usuário (UserID):<br><input type="text" readonly value="' . esc_attr( $nova[0] ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></p>';
					$h .= '<p>Senha (Password):<br><input type="text" readonly value="' . esc_attr( $nova[1] ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></p></div>';
				}
				$h .= '<div class="cok-passos"><p><strong>Como configurar no iPhone (uma vez só):</strong></p><ol>';
				$h .= '<li>Instale o app <strong>OwnTracks</strong> na App Store (grátis). Ao abrir, permita a localização <strong>Sempre</strong> (em Ajustes do iPhone › OwnTracks › Localização: <strong>Sempre</strong> e <strong>Localização Precisa</strong> ligada).</li>';
				$h .= '<li>No OwnTracks, toque no <strong>(i)</strong> no canto de cima e depois em <strong>Settings</strong>.</li>';
				$h .= '<li>Em <strong>Mode</strong>, escolha <strong>HTTP</strong>.</li>';
				$h .= '<li>Em <strong>URL</strong>, cole:<br><input type="text" readonly value="' . esc_attr( Carteiraok_Localizacao::url() ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></li>';
				$h .= '<li>Ligue <strong>Authentication</strong>. Em <strong>UserID</strong> coloque <code>' . esc_html( 'cok' . (int) $uid ) . '</code> e em <strong>Password</strong> a senha que apareceu quando você ligou (perdeu? toque em "Nova senha" aqui embaixo). Em <strong>DeviceID</strong> pode pôr <code>iphone</code>.</li>';
				$h .= '<li>Volte ao mapa e, no botão de modo (canto de cima), escolha <strong>Significant</strong> (gasta pouca bateria: manda a posição quando você anda uns 500 m). Use <strong>Move</strong> só quando quiser o caminho detalhado.</li>';
				$h .= '<li>Para testar, toque no botão de enviar (seta) no mapa e recarregue esta página: a "Última posição" aparece aqui em cima.</li></ol></div>';
				$h .= self::form_inicio( 'local_config' ) . '<p><label>Apagar posições com mais de <input type="number" name="retencao" min="1" max="365" value="' . (int) Carteiraok_Localizacao::retencao( $uid ) . '" style="width:5em"> dias</label></p>';
				$h .= '<p><button class="cok-botao cok-claro">Salvar prazo</button></p></form>';
				$h .= '<div class="cok-forms-linha">' . self::form_inicio( 'local_senha' ) . '<button class="cok-botao cok-claro" data-confirma="A senha atual do OwnTracks para de funcionar. Gerar outra?">Nova senha</button></form> ';
				$h .= self::form_inicio( 'local_desligar' ) . '<button class="cok-botao cok-claro" data-confirma="Desligar a localização? O histórico fica guardado até o prazo.">Desligar</button></form></div>';
			}
			if ( Carteiraok_Localizacao::ultima( $uid ) ) {
				$h .= '<details><summary>Apagar histórico de localização</summary>' . self::form_inicio( 'local_apagar' );
				$h .= '<p class="cok-nota">Deixe as datas em branco para apagar tudo.</p><p><label>De <input type="date" name="de"></label> <label>até <input type="date" name="ate"></label></p>';
				$h .= '<p><button class="cok-botao cok-claro" data-confirma="Apagar as posições desse período? Não dá para desfazer.">Apagar</button></p></form></details>';
			}
		}
		if ( Carteiraok_MCP::ligado() ) {
			$sil = (string) get_user_meta( $uid, Carteiraok_Pendencias::META_SIL, true );
			list( $si, $sf ) = preg_match( '/^(\d{1,2})-(\d{1,2})$/', $sil, $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 21, 7 );
			$h .= '<h3 id="pendencias">Lugares que o assistente indicou</h3>';
			$h .= '<p class="cok-nota">Quando o assistente (como o Claude) indica um posto, restaurante ou loja, ele anota. Depois o robô do WhatsApp pergunta se você gastou lá: 40 min depois, de novo 3 h depois e num resumo às 20h (só se você falou com o robô nas últimas 23 h, e nunca no horário de silêncio).</p>';
			if ( $abert ) {
				$h .= '<p><strong>Esperando resposta:</strong> ' . esc_html( implode( ', ', array_map( function ( $p ) {
					return $p->estabelecimento . ' (' . mysql2date( 'd/m H:i', $p->criado_em ) . ')';
				}, $abert ) ) ) . '</p>';
			}
			if ( $expir ) {
				$h .= '<details><summary>Possíveis gastos não lançados (' . count( $expir ) . ')</summary><ul>';
				foreach ( $expir as $p ) {
					$h .= '<li>' . esc_html( mysql2date( 'd/m H:i', $p->criado_em ) . ' · ' . $p->estabelecimento . ( $p->endereco ? ' · ' . $p->endereco : '' ) ) . '</li>';
				}
				$h .= '</ul><p class="cok-nota">Sem resposta em 48 h. Se gastou, lance em "Lançar".</p></details>';
			}
			$h .= self::form_inicio( 'pend_config' );
			$h .= '<p><label><input type="checkbox" name="whatsapp" value="1"' . checked( Carteiraok_Pendencias::pelo_whatsapp( $uid ), true, false ) . '> perguntar pelo WhatsApp</label></p>';
			$h .= '<p><label>Silêncio das <input type="number" name="sil_ini" min="0" max="23" value="' . (int) $si . '" style="width:4em">h às <input type="number" name="sil_fim" min="0" max="23" value="' . (int) $sf . '" style="width:4em">h</label></p>';
			$h .= '<p><button class="cok-botao cok-claro">Salvar</button></p></form>';
		}
		return $h;
	}

	/** Assistentes de IA (conector MCP): liga/desliga, conexões com o que cada uma pode fazer, chave e como ligar. */
	private static function caixa_claude( $uid ) {
		if ( ! Carteiraok_MCP::ligado() ) {
			return '';
		}
		$cons   = Carteiraok_OAuth::da_pessoa( $uid );
		$ligado = Carteiraok_OAuth::pessoa_ligou( $uid );
		$nova   = get_transient( 'carteiraok_chave_ia_' . $uid );
		if ( $nova ) {
			delete_transient( 'carteiraok_chave_ia_' . $uid );
		}
		$end = '<input type="text" readonly value="' . esc_attr( Carteiraok_MCP::url() ) . '" onclick="this.select()" aria-label="Endereço do conector" style="width:100%;font-family:monospace">';
		$h   = '<h3 id="claude">Assistentes de IA</h3>';
		$h  .= '<p class="cok-nota">Use o Claude, o ChatGPT, o Muse ou outro assistente com a sua carteira. Pergunte "quanto gastei com combustível este mês?" ou peça "lança 85 de almoço no cartão". Você escolhe o que cada um pode fazer.</p>';
		$h  .= '<div class="cok-caixa"><p>' . ( $ligado ? '✅ <strong>Acesso ligado.</strong> ' . ( $cons ? 'Só os assistentes abaixo entram.' : 'Nenhum assistente conectado ainda.' ) : '⛔ <strong>Acesso desligado.</strong> Nenhum assistente entra na sua carteira, nem os que já estavam conectados.' ) . '</p>';
		$h  .= self::form_inicio( 'assistentes_ligar' ) . '<input type="hidden" name="ligar" value="' . ( $ligado ? '0' : '1' ) . '"><button class="cok-botao' . ( $ligado ? ' cok-claro" data-confirma="Desligar todos os assistentes? As conexões ficam guardadas para quando você ligar de novo.' : '' ) . '">' . ( $ligado ? 'Desligar todos' : 'Ligar o acesso' ) . '</button></form></div>';
		if ( $nova ) {
			$h .= '<div class="cok-caixa-chave"><p><strong>Chave do assistente (copie agora: ela não aparece de novo):</strong></p><p><input type="text" readonly value="' . esc_attr( $nova ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></p>';
			$h .= '<p><strong>Endereço:</strong><br>' . $end . '</p><p class="cok-nota">No assistente, escolha autenticação por chave (Bearer token) e cole a chave só no campo próprio, nunca no meio de uma conversa. Quem tem a chave entra na sua carteira.</p></div>';
		}
		$agora = Carteiraok_Util::agora();
		foreach ( $cons as $c ) {
			$chave = 'chave' === $c->client_id;
			$fun   = Carteiraok_MCP::funcoes_de( $c->funcoes );
			$venc  = (string) ( $chave ? $c->acesso_expira : $c->renovacao_expira ) < $agora;
			$nomes = array_map( function ( $f ) {
				return Carteiraok_MCP::FUNCOES[ $f ][0];
			}, $fun );
			$h .= '<details class="cok-det"><summary>' . ( $venc ? '⚠️ ' : ( $ligado ? '✅ ' : '⏸️ ' ) ) . esc_html( $c->nome ? $c->nome : 'Assistente' ) . ( $chave ? ' (chave)' : '' )
				. '<br><small class="cok-nota">Ligado em ' . esc_html( mysql2date( 'd/m/Y', $c->criado_em ) ) . ( $c->usado_em ? ' · último uso ' . esc_html( mysql2date( 'd/m H:i', $c->usado_em ) ) : ' · nunca usado' ) . ( $venc ? ' · venceu, conecte de novo' : '' ) . '<br>Pode: ' . esc_html( $nomes ? implode( ', ', $nomes ) : 'nada' ) . '</small></summary>';
			$h .= self::form_inicio( 'assistente_funcoes' ) . '<input type="hidden" name="id" value="' . (int) $c->id . '">' . Carteiraok_MCP::caixas_funcoes( $fun, $uid ) . '<button class="cok-botao">Salvar funções</button></form>';
			$h .= self::form_inicio( 'claude_desligar' ) . '<input type="hidden" name="id" value="' . (int) $c->id . '"><button class="cok-botao cok-claro" data-confirma="Remover este assistente? Para usar de novo, será preciso conectar outra vez.">Remover este assistente</button></form></details>';
		}
		if ( ! $ligado ) {
			return $h;
		}
		$fim = 'Entre com o e-mail e a senha do Carteira OK, marque o que ele pode fazer e toque em <strong>Permitir</strong>.';
		$h  .= '<div class="cok-passos"><p><strong>Como conectar</strong></p><p>Endereço do conector:<br>' . $end . '</p>';
		$h  .= '<details><summary>Claude</summary><ol><li>Abra <strong>Configurações › Conectores › Adicionar conector personalizado</strong>.</li><li>Nome: <code>Carteira OK</code>. Cole o endereço e toque em <strong>Adicionar</strong> e <strong>Conectar</strong>.</li><li>' . $fim . '</li></ol></details>';
		$h  .= '<details><summary>Muse (Meta)</summary><ol><li>Em uma conversa, escreva: <code>Crie um conector chamado Carteira OK para este endereço MCP, com login OAuth</code> e cole o endereço.</li><li>Abra o link de entrada que ele mostrar.</li><li>' . $fim . '</li></ol></details>';
		$h  .= '<details><summary>ChatGPT</summary><ol><li>Nas configurações, procure <strong>Aplicativos e conectores</strong> e crie um conector (pode ser preciso ligar o modo de desenvolvedor, e nem todo plano tem).</li><li>Nome: <code>Carteira OK</code>. Cole o endereço e escolha <strong>OAuth</strong>.</li><li>' . $fim . '</li></ol></details>';
		$h  .= '<details><summary>Outro assistente (com chave)</summary><p class="cok-nota">Só para assistente que aceita conector MCP e não consegue fazer o login. A chave para de valer depois de ' . (int) Carteiraok_OAuth::CHAVE_PARADA . ' dias sem uso.</p>'
			. self::form_inicio( 'assistente_chave' ) . '<label>Nome do assistente <input type="text" name="nome" maxlength="40" required placeholder="Ex.: Gemini"></label>' . Carteiraok_MCP::caixas_funcoes( array( 'ver' ), $uid ) . '<button class="cok-botao">Criar chave</button></form></details>';
		$h  .= '<p class="cok-nota">O que o assistente ler vai para a empresa dele, pelas regras dela. Ele nunca movimenta dinheiro, não vê sua senha e não muda sua conta.</p></div>';
		return $h;
	}

	/* ---------------- Aba Orçamento ---------------- */

	private static function aba_orcamento( $cid, $uid, $mes ) {
		$s    = Carteiraok_Orcamento::situacao( $cid, $mes );
		$lim  = Carteiraok_Orcamento::limites( $cid );
		$med  = Carteiraok_Orcamento::medias( $cid );
		$h    = self::nav_mes( 'orcamento', $mes );
		if ( $s['itens'] ) {
			$h .= '<div class="cok-cartoes-resumo"><div class="cok-num"><span>Limite do mês</span><strong class="cok-val">' . self::m( $s['limite'] ) . '</strong></div>'
				. '<div class="cok-num"><span>Já gasto (' . (int) $s['pct'] . '%)</span><strong class="cok-val">' . self::m( $s['feito'] ) . '</strong></div>'
				. ( $s['previsto'] > 0 ? '<div class="cok-num"><span>Ainda previsto</span><strong class="cok-val">' . self::m( $s['previsto'] ) . '</strong></div>' : '' )
				. '<div class="cok-num"><span>' . ( $s['resta'] >= 0 ? 'Ainda pode gastar' : 'Vai passar' ) . '</span><strong class="cok-val' . ( $s['resta'] >= 0 ? ' cok-pos' : ' cok-orc-neg' ) . '">' . self::m( abs( $s['resta'] ) ) . '</strong></div></div>';
			$h .= '<h3>Seus limites</h3><div class="cok-cartao cok-orc-lista">';
			foreach ( $s['itens'] as $i ) {
				$cor  = 100 === $i['faixa'] ? 'verm' : ( 80 === $i['faixa'] ? 'amar' : 'verd' );
				$p1   = min( 100, max( 0, $i['pct'] ) );
				$p2   = max( 0, min( 100 - $p1, (int) round( 100 * $i['previsto'] / max( 1, $i['limite'] ) ) ) );
				$sub  = $i['resta'] >= 0 ? 'Ainda pode gastar ' . Carteiraok_Util::moeda( $i['resta'] ) : ( $i['feito'] > $i['limite'] ? 'Passou ' : 'Com o previsto, vai passar ' ) . Carteiraok_Util::moeda( -$i['resta'] );
				$h   .= '<div class="cok-orc cok-orc-' . $cor . '"><div class="cok-orc-topo"><strong>' . esc_html( $i['nome'] ) . '</strong><span class="cok-val">' . self::m( $i['feito'] ) . ' <small>de ' . self::m( $i['limite'] ) . '</small></span></div>'
					. '<div class="cok-orc-trilho" role="img" aria-label="' . (int) $i['pct'] . '% usado"><i style="width:' . (int) $p1 . '%"></i><b style="width:' . (int) $p2 . '%"></b></div>'
					. '<div class="cok-orc-sub"><span class="cok-val">' . esc_html( $sub ) . ( $i['previsto'] > 0 ? ' · previsto ' . self::m( $i['previsto'] ) : '' ) . '</span><span>' . (int) $i['pct'] . '%</span></div></div>';
			}
			$h .= '</div><p class="cok-nota">No cartão, o gasto conta no mês da fatura, como na tela Mês. A parte clara da barra é o que ainda está previsto.</p>';
		} else {
			$h .= '<div class="cok-caixa"><p><strong>Quanto você quer gastar por mês?</strong></p><p>Dê um limite às categorias que mais pesam. O Carteira OK mostra quanto ainda pode gastar e avisa ao chegar a 80% e a 100%.</p></div>';
		}

		$campo = function ( $g, $rotulo ) use ( $lim, $med ) {
			$id = (int) $g->id;
			$v  = isset( $lim[ $id ] ) ? number_format( $lim[ $id ]->limite_centavos / 100, 2, ',', '.' ) : '';
			$m  = $med[ $id ] ?? 0;
			return '<label class="cok-orc-campo"><span>' . esc_html( $rotulo ) . ( $m ? '<small>média ' . self::m( $m ) . ' por mês</small>' : '' ) . '</span><input type="text" inputmode="decimal" name="lim[' . $id . ']" value="' . esc_attr( $v ) . '" placeholder="sem limite"' . ( $m ? ' data-media="' . esc_attr( number_format( ceil( $m / 1000 ) * 10, 2, ',', '.' ) ) . '"' : '' ) . '></label>';
		};
		$h .= '<details class="cok-det"' . ( $lim ? '' : ' open' ) . '><summary>' . ( $lim ? 'Mudar os limites' : 'Definir os limites' ) . '</summary>' . self::form_inicio( 'orcamento_salvar' );
		$h .= '<p class="cok-nota">Valor em reais por mês. Deixe em branco o que não quer controlar. A média é dos últimos 3 meses.</p>';
		if ( array_filter( $med ) ) {
			$h .= '<p><button type="button" class="cok-mini" data-orc-media>Preencher os vazios com a média</button></p>';
		}
		foreach ( Carteiraok_Carteira::grupos( $cid, 'saida' ) as $g ) {
			$h .= '<div class="cok-orc-grupo">' . $campo( $g, $g->nome );
			if ( $g->filhos ) {
				$aberto = array_filter( $g->filhos, function ( $f ) use ( $lim ) {
					return isset( $lim[ (int) $f->id ] );
				} );
				$h .= '<details' . ( $aberto ? ' open' : '' ) . '><summary>por subgrupo</summary>';
				foreach ( $g->filhos as $f ) {
					$h .= $campo( $f, $f->nome );
				}
				$h .= '</details>';
			}
			$h .= '</div>';
		}
		$h .= '<button class="cok-botao">Salvar limites</button></form></details>';
		$h .= '<div class="cok-caixa">' . self::form_inicio( 'orcamento_aviso' ) . '<label class="cok-check"><input type="checkbox" name="aviso" value="1"' . checked( Carteiraok_Orcamento::quer_aviso( $uid ), true, false ) . '> <span>Quero aviso ao chegar a 80% e a 100% do limite</span></label><p class="cok-nota">Pelo WhatsApp, se você falou com o robô nas últimas 23 horas; senão, por e-mail. No máximo um por categoria por dia.</p><button class="cok-mini">Salvar aviso</button></form></div>';
		return $h;
	}

	/**
	 * Compras do celular: chave da pessoa e a receita do Atalhos (iPhone). A chave só aparece inteira logo
	 * depois de criada (guardamos só o hash); depois, só dá para trocar ou desligar.
	 */
	private static function caixa_captura( $uid ) {
		if ( ! Carteiraok_Captura::ligada() ) {
			return '';
		}
		$desde = Carteiraok_Captura::desde( $uid );
		$nova  = get_transient( 'carteiraok_captura_nova_' . $uid );
		if ( $nova ) {
			delete_transient( 'carteiraok_captura_nova_' . $uid );
		}
		$h  = '<h3 id="celular">Compras do celular</h3>';
		$h .= '<p class="cok-nota">Cada compra no cartão ou Pix que o celular avisar vira um lançamento <strong>a confirmar</strong>, sem digitar nada. Se você falou com o robô nas últimas 24 horas, ele pergunta no WhatsApp (Confirmar / Não é meu). Se não, fica em "a confirmar" no painel, e a fatura confirma quando chegar, sem lançar de novo.</p>';
		if ( $nova ) {
			$h .= '<div class="cok-caixa-chave"><p><strong>Sua chave (copie agora: ela não aparece de novo):</strong></p>';
			$h .= '<p><input type="text" readonly value="' . esc_attr( $nova ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></p>';
			$h .= '<p><strong>Endereço:</strong><br><input type="text" readonly value="' . esc_attr( Carteiraok_Captura::url() ) . '" onclick="this.select()" style="width:100%;font-family:monospace"></p></div>';
		}
		if ( $desde || $nova ) {
			$url = Carteiraok_Captura::url();
			$h  .= '<p>✅ Ligado' . ( $desde ? ' desde ' . esc_html( mysql2date( 'd/m/Y', $desde ) ) : '' ) . '. Agora falta só criar a automação no iPhone (uma vez só, leva uns 3 minutos):</p>';
			if ( ! $nova ) {
				$h .= '<p class="cok-nota">Endereço para colar no Atalhos:<br><input type="text" readonly value="' . esc_attr( $url ) . '" onclick="this.select()" style="width:100%;font-family:monospace"><br>A chave é a que você copiou quando ligou. Perdeu? Toque em "Trocar a chave" lá embaixo.</p>';
			}
			$h .= '<div class="cok-passos"><p><strong>No iPhone, para pagamentos por aproximação (Apple Pay):</strong></p><ol>';
			$h .= '<li>Abra o app <strong>Atalhos</strong> (ícone colorido de quadrados, já vem no iPhone).</li>';
			$h .= '<li>Toque em <strong>Automação</strong> (embaixo, no meio) e depois em <strong>Nova Automação</strong> (ou no <strong>+</strong> lá em cima).</li>';
			$h .= '<li>Role a lista e escolha <strong>Transação</strong>. Marque os seus cartões, escolha <strong>Executar Imediatamente</strong> e toque em <strong>Seguinte</strong>.</li>';
			$h .= '<li>Toque em <strong>Nova Automação em Branco</strong> e depois em <strong>Adicionar Ação</strong>. Na busca, digite <strong>URL</strong> e escolha <strong>Obter Conteúdo do URL</strong>.</li>';
			$h .= '<li>Toque na palavra azul <strong>URL</strong> e cole o endereço acima.</li>';
			$h .= '<li>Toque na setinha <strong>›</strong> ao lado da ação para abrir os detalhes. Em <strong>Método</strong>, escolha <strong>POST</strong>. Em <strong>Corpo da Solicitação</strong>, deixe <strong>JSON</strong>.</li>';
			$h .= '<li>Toque em <strong>Adicionar novo campo › Texto</strong>. Na chave escreva <code>chave</code> e no valor cole a sua chave (a que começa com <code>cok_</code>).</li>';
			$h .= '<li>Toque de novo em <strong>Adicionar novo campo › Texto</strong>. Na chave escreva <code>texto</code>. No valor, escreva <code>Compra R$</code> e, logo depois, toque nas variáveis que aparecem em cima do teclado: <strong>Valor</strong>, depois <strong>Comerciante</strong>, depois <strong>Cartão</strong> (se não aparecerem, toque em <strong>Entrada do Atalho</strong>).</li>';
			$h .= '<li>Toque em <strong>OK</strong> (canto de cima). Pronto: na próxima compra aproximando o iPhone ou o relógio, ela aparece no Carteiraok como <strong>a confirmar</strong>.</li></ol>';
			$h .= '<p class="cok-nota"><strong>Cartão:</strong> o iPhone não manda o final do cartão, só o nome dele na Carteira. Se só existe um cartão daquele banco no Carteiraok, ele já entra no cartão certo; se há mais de um (ex.: dois Itaú), entra sem cartão e você escolhe no painel. Quer sempre o cartão certo? Faça <strong>uma automação para cada cartão</strong> (no passo 3, marque só aquele cartão) e escreva no fim do campo <code>texto</code> <code>final 1234</code> com os 4 últimos números dele.</p>';
			$h .= '<p class="cok-nota">Opcional: para o iPhone mostrar o que foi anotado, adicione depois a ação <strong>Mostrar Notificação</strong> e escolha <strong>Conteúdo do URL</strong>.</p>';
			$h .= '<details><summary>Banco que manda SMS de compra ou Pix</summary><ol>';
			$h .= '<li>Atalhos › Automação › Nova Automação › <strong>Mensagem</strong>. Em <strong>Remetente</strong> escolha o número do banco (ou use "A mensagem contém" com <code>R$</code>). Marque <strong>Executar Imediatamente</strong> › Seguinte › Nova Automação em Branco.</li>';
			$h .= '<li>Faça os passos 4 a 7 acima. No campo <code>texto</code>, em vez de Valor/Comerciante/Cartão, escolha a variável <strong>Mensagem</strong> (o conteúdo do SMS).</li></ol></details>';
			$h .= '<details><summary>Celular Android</summary><p class="cok-nota">No app MacroDroid: gatilho "Notificação recebida" do app do banco e a ação "Requisição HTTP" (POST, corpo JSON) com os campos <code>chave</code> e <code>texto</code> (o texto da notificação).</p></details>';
			$h .= '</div>';
			$h .= self::caixa_cartoes_iphone( Carteiraok_Carteira::da_pessoa( $uid ) );
			$tent = Carteiraok_Captura::tentativas( $uid );
			if ( $tent ) {
				$h .= '<details' . ( 'gravado' !== $tent[0]['situacao'] ? ' open' : '' ) . '><summary>Últimos avisos que chegaram do seu celular</summary><ul class="cok-nota">';
				foreach ( $tent as $x ) {
					$h .= '<li>' . esc_html( mysql2date( 'd/m H:i', $x['hora'] ) ) . ' · ' . esc_html( $x['mensagem'] ) . '<br><code>' . esc_html( $x['formato'] ) . '</code></li>';
				}
				$h .= '</ul><p class="cok-nota">A linha cinza mostra o formato do texto que o iPhone mandou (letras viram "a", números viram "9"). Se aparecerem as palavras "Valor", "Comerciante" ou "Cartão" escritas, o Atalhos mandou o nome da variável em vez do conteúdo: apague e escolha a variável azul em cima do teclado.</p></details>';
			}
			$h .= '<div class="cok-forms-linha">' . self::form_inicio( 'captura_chave' ) . '<button class="cok-botao cok-claro" data-confirma="A chave atual para de funcionar. Trocar?">Trocar a chave</button></form> ';
			$h .= self::form_inicio( 'captura_desligar' ) . '<button class="cok-botao cok-claro" data-confirma="Desligar as compras do celular?">Desligar</button></form></div>';
		} else {
			$h .= self::form_inicio( 'captura_chave' ) . '<p><button class="cok-botao">Ligar no meu celular</button></p></form>';
		}
		return $h;
	}

	/** Nomes de cartão que o iPhone mandou (campo "cartao" do Atalhos) e a qual cartão cadastrado cada um vai. */
	private static function caixa_cartoes_iphone( $cid ) {
		$lista = $cid ? Carteiraok_Captura::cartoes_iphone( $cid ) : array();
		uasort( $lista, function ( $x, $y ) {
			return strcasecmp( $x['nome'], $y['nome'] );
		} );
		$h  = '<div class="cok-passos" id="cartoes-iphone"><p><strong>Cartão certo, com uma automação só:</strong> na ação <strong>Obter Conteúdo do URL</strong>, toque em <strong>Adicionar novo campo › Texto</strong>. Na chave escreva <code>cartao</code> e no valor escolha a variável azul <strong>Cartão</strong> (Tipo: Transação › Cartão ou Tíquete). Depois da primeira compra com cada cartão, o nome dele aparece aqui sozinho; você também pode incluir o nome à mão, igual ao que aparece na Carteira do iPhone.</p>';
		$cartoes = $cid ? array_filter( Carteiraok_Carteira::meios( $cid ), function ( $m ) {
			return 'cartao' === $m->tipo;
		} ) : array();
		$opcoes = function ( $atual ) use ( $cartoes ) {
			$o = '<option value="0">Ainda não sei</option>';
			foreach ( $cartoes as $m ) {
				$o .= '<option value="' . (int) $m->id . '"' . selected( (int) $atual, (int) $m->id, false ) . '>' . esc_html( self::nome_meio( $m ) ) . '</option>';
			}
			return $o;
		};
		// Uma coluna por pessoa: o mesmo nome pode ser um cartão em cada celular (dois "Itaú Personnalité MC Black").
		$pessoas = array();
		foreach ( $cid ? Carteiraok_Carteira::membros( $cid ) : array() as $mb ) {
			$u = get_userdata( (int) $mb->user_id );
			if ( $u ) {
				$pessoas[ (int) $mb->user_id ] = strtok( $u->display_name, ' ' );
			}
		}
		$h .= self::form_inicio( 'captura_cartoes', 'cok-form' ) . '<div class="cok-tabela-rola"><table class="cok-tabela"><tr><th>Nome no iPhone</th>';
		foreach ( $pessoas as $n ) {
			$h .= '<th>No celular de ' . esc_html( $n ) . '</th>';
		}
		$h .= '<th>Tirar</th></tr>';
		foreach ( $lista as $chave => $c ) {
			$h .= '<tr><td>' . esc_html( $c['nome'] ) . '</td>';
			foreach ( $pessoas as $puid => $n ) {
				$h .= '<td><select name="cartao_iphone[' . esc_attr( $chave ) . '][' . $puid . ']" aria-label="' . esc_attr( $c['nome'] . ' no celular de ' . $n ) . '">' . $opcoes( Carteiraok_Captura::meio_do_nome( $c, $puid ) ) . '</select></td>';
			}
			$h .= '<td><input type="checkbox" name="cartao_tirar[' . esc_attr( $chave ) . ']" value="1" aria-label="Tirar ' . esc_attr( $c['nome'] ) . '"></td></tr>';
		}
		$h .= '<tr><td><input type="text" name="novo_nome" maxlength="60" placeholder="Incluir: ex. Nubank Mastercard Gold" style="width:100%"></td><td colspan="' . max( 1, count( $pessoas ) ) . '"><select name="novo_meio">' . $opcoes( 0 ) . '</select> <span class="cok-nota">(nos dois celulares; ajuste depois se for diferente)</span></td><td></td></tr></table></div>';
		return $h . '<p class="cok-nota">Quando os dois celulares mostram o mesmo nome para cartões diferentes, escolha um cartão em cada coluna. O nome pode ter diferença de espaço, maiúscula e acento ("NubankMastercard Gold" = "Nubank Mastercard Gold"). Ao salvar, as compras do celular dos últimos 30 dias que estavam sem cartão e vieram com esse nome também vão para o cartão escolhido.</p><p><button class="cok-botao">Salvar</button></p></form></div>';
	}


	/** Card de um banco, cartão ou dinheiro no Cadastros. Devolve o HTML; $saldo sai com o saldo (ou null). */
	private static function card_meio( $cid, $m, $nomes_t, &$saldo ) {
		$cartao = 'cartao' === $m->tipo;
		$saldo  = $cartao ? null : Carteiraok_Carteira::saldo_meio( $cid, $m );
		$sub    = array();
		if ( $m->final4 ) {
			$sub[] = '•' . $m->final4;
		}
		if ( $m->titular_id && isset( $nomes_t[ (int) $m->titular_id ] ) ) {
			$sub[] = $nomes_t[ (int) $m->titular_id ];
		}
		$h  = '<div class="cok-card-meio">';
		$h .= '<div class="cok-card-topo"><span class="cok-card-icone' . ( Carteiraok_Logos::url( $m ) ? ' cok-com-logo' : '' ) . '" aria-hidden="true">' . self::icone_meio( $m, 38 ) . '</span><div><strong class="cok-card-nome">' . esc_html( $m->apelido ) . '</strong>' . ( $sub ? '<span class="cok-card-sub">' . esc_html( implode( ' · ', $sub ) ) . '</span>' : '' ) . '</div></div>';
		if ( $cartao ) {
			$h .= '<div class="cok-card-valor cok-card-dias">Fecha dia <strong>' . (int) $m->dia_fechamento . '</strong> · vence dia <strong>' . (int) $m->dia_vencimento . '</strong></div>';
		} elseif ( null !== $saldo ) {
			$h .= '<div class="cok-card-valor' . ( $saldo < 0 ? ' cok-neg' : '' ) . '">' . self::m( $saldo ) . '</div>';
		} else {
			$h .= '<div class="cok-card-valor cok-card-sem">sem saldo informado</div>';
		}
		$h .= '<div class="cok-card-acoes">';
		$h .= '<details><summary>Editar</summary>' . self::form_inicio( 'editar_meio', 'cok-form', true )
			. '<input type="hidden" name="id" value="' . (int) $m->id . '">'
			. ( $cartao || 'banco' === $m->tipo ? self::escolher_banco( $m ) : '' )
			. '<label>Apelido <input type="text" name="apelido" required maxlength="60" value="' . esc_attr( $m->apelido ) . '"></label>'
			. '<label>Últimos 4 números (opcional) <input type="text" name="final4" inputmode="numeric" maxlength="4" pattern="\\d{4}" value="' . esc_attr( (string) $m->final4 ) . '"></label>'
			. ( $cartao ? '<label>Dia em que a fatura fecha <input type="number" name="dia_fechamento" min="1" max="31" required value="' . (int) $m->dia_fechamento . '"></label><label>Dia do vencimento <input type="number" name="dia_vencimento" min="1" max="31" required value="' . (int) $m->dia_vencimento . '"></label><p class="cok-nota">Mudar os dias vale para as próximas compras.</p>' : '' )
			. '<label>De quem é ' . self::select_titulares( $cid, 'titular_id', (int) $m->titular_id ) . '</label>'
			. '<p><button class="cok-botao">Salvar</button></p></form></details>';
		if ( ! $cartao ) {
			$h .= '<details><summary>' . ( null === $saldo ? 'Informar saldo' : 'Acertar saldo' ) . '</summary>' . self::form_inicio( 'acertar_saldo', 'cok-form' )
				. '<input type="hidden" name="id" value="' . (int) $m->id . '"><label>Saldo <input type="text" name="saldo" inputmode="decimal" required placeholder="0,00 (negativo: -500,00)"></label>'
				. '<label>do dia <input type="date" name="saldo_data" value="' . esc_attr( Carteiraok_Util::agora( 'Y-m-d' ) ) . '"></label>'
				. '<p class="cok-nota">Use quando não bater com o app do banco. Os lançamentos não mudam.</p><p><button class="cok-botao">Salvar</button></p></form></details>';
		}
		$h .= self::form_inicio( 'apagar_meio', 'cok-card-apagar' ) . '<input type="hidden" name="id" value="' . (int) $m->id . '"><button data-confirma="Apagar ' . esc_attr( $m->apelido ) . '? Só é possível se ainda não houver lançamentos nele.">Apagar</button></form>';
		return $h . '</div></div>';
	}

	/** Banco escolhido no formulário: um da lista, 'outro' ou null (reconhece pelo apelido). */
	private static function instituicao_do_form( $p ) {
		$i = sanitize_key( $p['instituicao'] ?? '' );
		return isset( Carteiraok_Logos::BANCOS[ $i ] ) || 'outro' === $i ? $i : null;
	}

	/** <select> só com bancos e dinheiro (de onde sai o pagamento da fatura). */
	private static function select_bancos( $cid, $nome ) {
		$h = '<select name="' . esc_attr( $nome ) . '" required><option value="">Escolha o banco</option>';
		foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
			if ( 'cartao' !== $m->tipo ) {
				$h .= '<option value="' . (int) $m->id . '">' . esc_html( self::nome_meio( $m ) ) . '</option>';
			}
		}
		return $h . '</select>';
	}

	/** <select> só com contas (banco e dinheiro), para transferências. */
	private static function select_contas( $cid, $nome, $rotulo ) {
		$h = '<select name="' . esc_attr( $nome ) . '" required><option value="">' . esc_html( $rotulo ) . '</option>';
		foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
			if ( 'cartao' !== $m->tipo ) {
				$h .= '<option value="' . (int) $m->id . '">' . esc_html( self::nome_meio( $m ) ) . '</option>';
			}
		}
		return $h . '</select>';
	}

	/** Transferências do mês (com Desfazer) e o formulário "Transferir entre contas". Só aparece com 2 contas ou mais. */
	private static function caixa_transferencias( $cid, $mes ) {
		$contas = 0;
		foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
			$contas += 'cartao' !== $m->tipo ? 1 : 0;
		}
		$lista = Carteiraok_Transferencias::do_mes( $cid, $mes );
		if ( $contas < 2 && ! $lista ) {
			return '';
		}
		$h = '';
		if ( $lista ) {
			$h .= '<h3>Transferências do mês</h3><ul class="cok-itens">';
			foreach ( $lista as $t ) {
				$h .= '<li><span>' . esc_html( gmdate( 'd/m', strtotime( $t->data ) ) . ' · ' . $t->de_nome . ' → ' . $t->para_nome ) . '</span><strong>' . self::m( $t->valor_centavos ) . '</strong> '
					. self::form_inicio( 'apagar_transferencia', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $t->id . '"><input type="hidden" name="volta" value="' . esc_attr( substr( $mes, 0, 7 ) ) . '"><button class="cok-mini" data-confirma="Desfazer esta transferência? Os saldos das duas contas voltam ao que eram.">Desfazer</button></form></li>';
			}
			$h .= '</ul>';
		}
		if ( $contas >= 2 ) {
			$hoje = Carteiraok_Util::agora( 'Y-m-d' );
			$h   .= '<details class="cok-caixa"><summary>↔️ Transferir entre contas</summary>'
				. self::form_inicio( 'transferir', 'cok-form cok-form-linha' ) . '<input type="hidden" name="volta" value="' . esc_attr( substr( $mes, 0, 7 ) ) . '">'
				. '<label>De ' . self::select_contas( $cid, 'de', 'De qual conta' ) . '</label>'
				. '<label>Para ' . self::select_contas( $cid, 'para', 'Para qual conta' ) . '</label>'
				. '<label>Valor <input type="text" name="valor" inputmode="decimal" required></label>'
				. '<label>Em <input type="date" name="data" value="' . esc_attr( $hoje ) . '"></label>'
				. '<button class="cok-botao">Transferir</button></form>'
				. '<p class="cok-nota">Só muda o saldo das duas contas: não conta como gasto nem como ganho. Dinheiro da empresa para você (retirada, pró-labore) é entrada, não transferência.</p></details>';
		}
		return $h;
	}

	/** Pagamento da fatura: o que já foi pago e o formulário "Paguei". */
	private static function caixa_pagamento( $cid, $cartao, $mes, $total ) {
		$pags  = Carteiraok_Lancamentos::pagamentos_fatura( $cid, $cartao->id, $mes );
		$pago  = 0;
		$h     = '<div class="cok-caixa cok-pagamento" id="pagar"><h3>Pagamento da fatura</h3>';
		foreach ( $pags as $p ) {
			$pago += (int) $p->valor_centavos;
			$h    .= '<p>✓ Paga em ' . esc_html( gmdate( 'd/m', strtotime( $p->data ) ) ) . ' pelo ' . esc_html( (string) $p->banco ) . ': <strong>' . self::m( $p->valor_centavos ) . '</strong> '
				. self::form_inicio( 'desfazer_pagamento', 'cok-inline' ) . '<input type="hidden" name="id" value="' . (int) $p->id . '"><input type="hidden" name="cartao" value="' . (int) $cartao->id . '"><input type="hidden" name="volta" value="' . esc_attr( substr( $mes, 0, 7 ) ) . '"><button class="cok-mini" data-confirma="Desfazer este pagamento? O valor volta para o saldo do banco.">Desfazer</button></form></p>';
		}
		$falta = $total - $pago;
		if ( $falta > 0 ) {
			$tem_banco = false;
			foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
				$tem_banco = $tem_banco || 'cartao' !== $m->tipo;
			}
			if ( ! $tem_banco ) {
				return $h . '<p class="cok-nota">Para marcar a fatura como paga, <a href="' . esc_url( self::url( array( 'aba' => 'cadastros' ) ) ) . '">cadastre o banco</a> de onde sai o dinheiro.</p></div>';
			}
			$venc = $cartao->dia_vencimento ? substr( $mes, 0, 8 ) . str_pad( (string) min( 28, (int) $cartao->dia_vencimento ), 2, '0', STR_PAD_LEFT ) : '';
			$hoje = Carteiraok_Util::agora( 'Y-m-d' );
			$data = $venc && $venc < $hoje ? $venc : $hoje;
			$h   .= ( $pago ? '<p class="cok-nota">Falta pagar ' . self::m( $falta ) . '.</p>' : '' );
			$h   .= self::form_inicio( 'pagar_fatura', 'cok-form cok-form-linha' ) . '<input type="hidden" name="cartao" value="' . (int) $cartao->id . '"><input type="hidden" name="volta" value="' . esc_attr( substr( $mes, 0, 7 ) ) . '">'
				. '<label>Valor pago <input type="text" name="valor" inputmode="decimal" required value="' . esc_attr( number_format( $falta / 100, 2, ',', '.' ) ) . '"></label>'
				. '<label>Com ' . self::select_bancos( $cid, 'banco' ) . '</label>'
				. '<label>Em <input type="date" name="data" value="' . esc_attr( $data ) . '"></label>'
				. '<button class="cok-botao">Paguei</button></form>'
				. '<p class="cok-nota">Sai do saldo do banco, mas não conta como gasto de novo: as compras já contaram neste mês.</p>';
		} else {
			$h .= '<p class="cok-nota">Fatura paga.</p>';
		}
		return $h . '</div>';
	}

	/** Saldo inicial vindo do formulário (só banco e dinheiro). Vazio = sem saldo. */
	private static function saldo_do_form( $p, $tipo ) {
		$txt = trim( (string) ( $p['saldo'] ?? '' ) );
		if ( 'cartao' === $tipo || '' === $txt ) {
			return array();
		}
		$data = (string) ( $p['saldo_data'] ?? '' );
		$dt   = DateTime::createFromFormat( '!Y-m-d', $data );
		return array(
			'saldo_inicial_centavos' => Carteiraok_Util::para_centavos( $txt ),
			'saldo_inicial_data'     => $dt && $dt->format( 'Y-m-d' ) === $data ? $data : Carteiraok_Util::agora( 'Y-m-d' ),
		);
	}

	/* ---------------- Ações ---------------- */

	/** Para onde voltar: aba Ano (quando veio de lá) ou o mês. */
	private static function destino( $p, $volta ) {
		$v = isset( $p['volta_ano'] ) ? (string) $p['volta_ano'] : '';
		if ( preg_match( '/^\d{4}-\d{2}$/', $v ) ) {
			return array( 'aba' => 'ano', 'inicio' => $v ); // visão corrida (13 meses)
		}
		$ano = (int) $v;
		if ( $ano >= 2000 && $ano <= 2100 ) {
			return array( 'aba' => 'ano', 'ano' => $ano );
		}
		return array( 'aba' => 'mes', 'mes' => $volta );
	}

	private static function voltar( $args ) {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	private static function voltar_erro( $aba, $texto, array $mais = array() ) {
		$c = strtolower( wp_generate_password( 10, false, false ) );
		set_transient( 'carteiraok_msg_' . $c, $texto, 5 * MINUTE_IN_SECONDS );
		self::voltar( array( 'aba' => $aba, 'erro' => $c ) + $mais );
	}

	/**
	 * Cria um grupo (ou subgrupo) direto da lista de grupos, sem sair da tela (conferência, lançar, editar).
	 * Se já existe um ativo com o mesmo nome no mesmo lugar, devolve esse.
	 */
	public static function ajax_grupo_novo() {
		if ( ! is_user_logged_in() || ! current_user_can( 'carteiraok_acessar' ) || ! check_ajax_referer( 'carteiraok_grupo_novo', '_cok', false ) ) {
			wp_send_json_error( array( 'msg' => 'Sessão expirada. Recarregue a página.' ), 403 );
		}
		$cid = Carteiraok_Carteira::da_pessoa( get_current_user_id() );
		$p   = wp_unslash( $_POST );
		$nome = mb_substr( trim( sanitize_text_field( $p['nome'] ?? '' ) ), 0, 80 );
		if ( ! $cid || '' === $nome ) {
			wp_send_json_error( array( 'msg' => 'Escreva o nome do grupo.' ) );
		}
		global $wpdb;
		$t   = Carteiraok_DB::tabela( 'grupos' );
		$pai = Carteiraok_Carteira::da_carteira( 'grupos', $p['pai_id'] ?? 0, $cid );
		if ( $pai ) {
			$tipo = (string) $wpdb->get_var( $wpdb->prepare( "SELECT tipo FROM {$t} WHERE id = %d", $pai ) ); // phpcs:ignore
		} else {
			$tipo = in_array( $p['tipo'] ?? '', Carteiraok_Lancamentos::TIPOS, true ) ? $p['tipo'] : 'saida';
		}
		$ja = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE carteira_id = %d AND ativo = 1 AND tipo = %s AND nome = %s AND " . ( $pai ? 'pai_id = ' . (int) $pai : 'pai_id IS NULL' ), $cid, $tipo, $nome ) ); // phpcs:ignore
		if ( ! $ja ) {
			$wpdb->insert( $t, array( 'carteira_id' => $cid, 'pai_id' => $pai, 'nome' => $nome, 'tipo' => $tipo, 'ordem' => 999 ) );
			$ja = (int) $wpdb->insert_id;
		}
		if ( ! $ja ) {
			wp_send_json_error( array( 'msg' => 'Não consegui criar agora. Tente de novo.' ) );
		}
		wp_send_json_success( array( 'id' => $ja, 'nome' => $nome, 'tipo' => $tipo, 'pai_id' => (int) $pai ) );
	}

	/**
	 * Ações rápidas da folha do Mês sem recarregar a página: Pago ✓ (confirmar) e Apagar.
	 * Mesmas regras do admin-post: nonce, permissão e a carteira de quem está conectado (o id só vale se for dela).
	 * Devolve o Mês montado de novo, para os totais (Sobrou, faturas) ficarem certos.
	 */
	public static function ajax_rapido() {
		if ( ! is_user_logged_in() || ! current_user_can( 'carteiraok_acessar' ) || ! check_ajax_referer( 'carteiraok_rapido', '_rapido', false ) ) {
			wp_send_json_error( array( 'msg' => 'Sessão expirada. Recarregue a página.' ), 403 );
		}
		$cid = Carteiraok_Carteira::da_pessoa( get_current_user_id() );
		$p   = wp_unslash( $_POST );
		$faz = (string) ( $p['faz'] ?? '' );
		$id  = (int) ( $p['id'] ?? 0 );
		$mes = isset( $p['volta'] ) && preg_match( '/^\d{4}-\d{2}$/', (string) $p['volta'] ) ? $p['volta'] . '-01' : Carteiraok_Util::agora( 'Y-m-01' );
		if ( ! $cid || ! $id || ! Carteiraok_Carteira::da_carteira( 'lancamentos', $id, $cid ) ) {
			wp_send_json_error( array( 'msg' => 'Esse lançamento não existe mais. Recarregue a página.' ) );
		}
		if ( 'confirmar' === $faz ) {
			$valor = trim( (string) ( $p['valor'] ?? '' ) );
			if ( '' !== $valor && Carteiraok_Util::para_centavos( $valor ) <= 0 ) {
				wp_send_json_error( array( 'msg' => 'Valor não entendido. Use, por exemplo, 182,40.' ) );
			}
			Carteiraok_Lancamentos::confirmar( $cid, $id, $valor );
			if ( 'diante' === ( $p['alcance'] ?? '' ) && '' !== $valor ) {
				Carteiraok_Lancamentos::valor_em_diante( $cid, $id, $valor );
			}
			$msg = self::mensagem( 'confirmado' );
		} elseif ( 'pagar' === $faz ) {
			$r = self::pagar_da_folha( $cid, $id, $p );
			if ( is_wp_error( $r ) ) {
				wp_send_json_error( array( 'msg' => $r->get_error_message() ) );
			}
			$msg = $r;
		} elseif ( 'apagar' === $faz ) {
			Carteiraok_Lancamentos::apagar( $cid, $id, ! empty( $p['todas'] ) );
			$msg = self::mensagem( 'apagado' );
		} else {
			wp_send_json_error( array( 'msg' => 'Não foi possível fazer isso.' ) );
		}
		Carteiraok_Lancamentos::gerar_fixas( $cid, $mes ); // fixa em % (dízimo) acompanha a entrada confirmada
		wp_send_json_success( array( 'msg' => $msg, 'html' => self::aba_mes( $cid, $mes ) ) );
	}

	/**
	 * Pagar pela folha (arrastar › Pagar): marca a conta prevista como paga no meio escolhido
	 * (0 = sem meio), com o valor certo se veio. A data continua a da conta; fixa fica no mês dela.
	 */
	private static function pagar_da_folha( $cid, $id, array $p ) {
		$valor = trim( (string) ( $p['valor'] ?? '' ) );
		$cent  = '' === $valor ? 0 : abs( Carteiraok_Util::para_centavos( $valor ) );
		if ( '' !== $valor && $cent <= 0 ) {
			return new WP_Error( 'valor', 'Valor não entendido. Use, por exemplo, 182,40.' );
		}
		$meio = (int) ( $p['meio_id'] ?? 0 );
		if ( $meio && ! Carteiraok_Carteira::da_carteira( 'meios', $meio, $cid ) ) {
			return new WP_Error( 'meio', 'Escolha uma conta da lista.' );
		}
		$r = Carteiraok_Lancamentos::pagar_previsto( $cid, $id, $cent, $meio, '' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		if ( 'diante' === ( $p['alcance'] ?? '' ) && $cent ) {
			Carteiraok_Lancamentos::valor_em_diante( $cid, $id, $valor );
		}
		global $wpdb;
		$tipo = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT tipo FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' WHERE id = %d AND carteira_id = %d', $id, $cid ) );
		return 'entrada' === $tipo ? 'Marcado como recebido.' : 'Marcado como pago.';
	}

	public static function acao() {
		if ( ! is_user_logged_in() || ! current_user_can( 'carteiraok_acessar' ) ) {
			wp_safe_redirect( Carteiraok_Conta::url() );
			exit;
		}
		$p   = wp_unslash( $_POST );
		$faz = preg_replace( '/[^a-z_]/', '', (string) ( $p['faz'] ?? '' ) );
		if ( ! wp_verify_nonce( (string) ( $p['_cok'] ?? '' ), 'carteiraok_' . $faz ) ) {
			self::voltar( array( 'erro' => 'invalido' ) );
		}
		$uid = get_current_user_id();
		$cid = Carteiraok_Carteira::da_pessoa( $uid );
		if ( ! $cid ) {
			self::voltar( array( 'erro' => 'invalido' ) );
		}
		global $wpdb;
		$volta = isset( $p['volta'] ) && preg_match( '/^\d{4}-\d{2}$/', (string) $p['volta'] ) ? $p['volta'] : null;

		switch ( $faz ) {
			case 'emprestimo':
				$r = Carteiraok_Lancamentos::emprestimo( $cid, $p, $uid );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'lancar', $r->get_error_message(), array( 'tipo' => 'emprestimo' ) );
				}
				$ok = strtolower( wp_generate_password( 10, false, false ) );
				set_transient( 'carteiraok_msg_' . $ok, 'Empréstimo lançado: ' . self::frase_emprestimo( $cid, $r ) . '.', 5 * MINUTE_IN_SECONDS );
				self::voltar( array( 'aba' => 'historico', 'ok' => $ok ) );
				break;

			case 'lancar':
				if ( 'emprestimo' === ( $p['tipo'] ?? '' ) ) {
					self::voltar( array( 'aba' => 'lancar', 'tipo' => 'emprestimo' ) ); // sem JavaScript: abre o formulário próprio
				}
				if ( ! empty( $p['frequencia'] ) ) {
					$r = Carteiraok_Lancamentos::lancar_repetindo( $cid, $p, $uid );
					if ( is_wp_error( $r ) ) {
						self::voltar_erro( 'lancar', $r->get_error_message() );
					}
					self::voltar( ! empty( $p['outro'] ) ? array( 'aba' => 'lancar', 'ok' => 'repete' ) : array( 'aba' => 'mes', 'mes' => substr( (string) $p['data'], 0, 7 ), 'ok' => 'repete' ) );
				}
				$r = Carteiraok_Lancamentos::gravar( $cid, array(
					'tipo'         => $p['tipo'] ?? 'saida',
					'valor'        => $p['valor'] ?? '',
					'descricao'    => $p['descricao'] ?? '',
					'data'         => $p['data'] ?? '',
					'grupo_id'     => $p['grupo_id'] ?? 0,
					'titular_id'   => $p['titular_id'] ?? 0,
					'meio_id'      => $p['meio_id'] ?? 0,
					'parcelas'     => 'saida' === ( $p['tipo'] ?? 'saida' ) ? ( $p['parcelas'] ?? 1 ) : 1,
					'valor_eh_parcela' => 'parcela' === ( $p['valor_e'] ?? '' ),
					'intervalo_qtd'  => 'custom' === ( $p['intervalo'] ?? '' ) ? (int) ( $p['intervalo_qtd'] ?? 1 ) : 1,
					'intervalo_unid' => 'custom' === ( $p['intervalo'] ?? '' ) ? ( $p['intervalo_unid'] ?? 'mes' ) : ( $p['intervalo'] ?? 'mes' ),
					'reembolsavel' => ! empty( $p['reembolsavel'] ),
					'origem'       => 'manual',
				), $uid );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'lancar', $r->get_error_message() );
				}
				$ok = count( $r ) > 1 ? 'parcelado' : 'lancado';
				if ( ! empty( $p['outro'] ) ) {
					self::voltar( array( 'aba' => 'lancar', 'ok' => $ok ) );
				}
				self::voltar( array( 'aba' => 'mes', 'ok' => $ok ) );
				break;

			case 'ler':
				$arq = isset( $_FILES['arquivo'] ) && is_array( $_FILES['arquivo'] ) ? $_FILES['arquivo'] : array(); // phpcs:ignore
				$bin = Carteiraok_Leitura::receber_upload( $arq );
				if ( is_wp_error( $bin ) ) {
					self::voltar_erro( 'lancar', $bin->get_error_message() );
				}
				$id = Carteiraok_Leitura::preparar( $cid, $uid, $bin );
				if ( is_wp_error( $id ) ) {
					self::voltar_erro( 'lancar', $id->get_error_message() );
				}
				$doc = Carteiraok_Leitura::documento( $cid, $id );
				// Manda a pessoa para a tela "Lendo…" já, e a IA trabalha por trás (fatura longa leva mais de 1 min).
				wp_safe_redirect( self::url( array( 'aba' => 'conferir', 'doc' => (int) $id ) ) );
				if ( $doc && 'lendo' === $doc->status && (int) $doc->enviado_por === $uid && strtotime( $doc->criado_em ) >= strtotime( Carteiraok_Util::agora() ) - 10 ) {
					Carteiraok_Util::seguir_por_tras();
					Carteiraok_Leitura::processar( $cid, $uid, $id, $bin, sanitize_text_field( $p['observacao'] ?? '' ) );
				}
				exit;

			case 'gravar_leitura':
				$doc_g = Carteiraok_Leitura::documento( $cid, (int) ( $p['doc'] ?? 0 ) );
				if ( $doc_g && is_array( $doc_g->dados ) && empty( $p['meio'] ) && in_array( $doc_g->dados['tipo_documento'], array( 'fatura_cartao', 'extrato_bancario' ), true ) && ! Carteiraok_Leitura::dividido( $doc_g->dados ) && empty( $doc_g->dados['meios_item'] ) ) {
					self::voltar_erro( 'conferir', 'Escolha o cartão ou banco em "Pago com" antes de gravar: sem isso as compras ficam sem conta.', array( 'doc' => (int) ( $p['doc'] ?? 0 ) ) );
				}
				$r = Carteiraok_Leitura::gravar( $cid, $uid, (int) ( $p['doc'] ?? 0 ), (int) ( $p['meio'] ?? 0 ), (string) ( $p['comp'] ?? '' ), isset( $p['l'] ) && is_array( $p['l'] ) ? $p['l'] : array(), isset( $p['ajuste'] ) ? (int) $p['ajuste'] : null );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'lancar', $r->get_error_message() );
				}
				$c = strtolower( wp_generate_password( 10, false, false ) );
				$t = array();
				if ( $r['novos'] ) {
					$t[] = $r['novos'] . ' lançamento' . ( $r['novos'] > 1 ? 's novos' : ' novo' );
				}
				if ( $r['confirmados'] ) {
					$t[] = $r['confirmados'] . ' que já estava' . ( $r['confirmados'] > 1 ? 'm previstos confirmados' : ' previsto confirmado' );
				}
				set_transient( 'carteiraok_msg_' . $c, $t ? 'Pronto: ' . implode( ' e ', $t ) . '.' : 'Nada foi marcado para gravar.', 5 * MINUTE_IN_SECONDS );
				self::voltar( array( 'aba' => 'mes', 'ok' => $c ) );
				break;

			case 'descartar':
				Carteiraok_Leitura::descartar( $cid, (int) ( $p['doc'] ?? 0 ) );
				self::voltar( array( 'aba' => 'lancar', 'ok' => 'descartado' ) );
				break;

			case 'editar':
				$p['reembolsavel'] = ! empty( $p['reembolsavel'] ); // caixa desmarcada não vem no formulário
				$r = Carteiraok_Lancamentos::editar_compra( $cid, (int) ( $p['id'] ?? 0 ), $p, ! empty( $p['todas'] ), $uid );
				if ( is_wp_error( $r ) ) {
					// Volta para o mesmo lançamento, para corrigir ali.
					self::voltar_erro( 'editar', $r->get_error_message(), array( 'id' => (int) ( $p['id'] ?? 0 ) ) + ( ! empty( $p['volta_historico'] ) ? array( 'de' => 'historico' ) : array() ) );
				}
				$ok  = 'salvo';
				$txt = self::resumo_da_compra( $cid, (int) ( $p['id'] ?? 0 ) );
				if ( $txt ) {
					$ok = strtolower( wp_generate_password( 10, false, false ) );
					set_transient( 'carteiraok_msg_' . $ok, $txt, 5 * MINUTE_IN_SECONDS );
				}
				if ( 'diante' === ( $p['alcance'] ?? '' ) ) {
					Carteiraok_Lancamentos::em_diante( $cid, (int) ( $p['id'] ?? 0 ) );
				}
				self::voltar( ! empty( $p['volta_historico'] ) ? array( 'aba' => 'historico', 'ok' => $ok ) : array( 'aba' => 'mes', 'mes' => $volta, 'ok' => $ok ) );
				break;

			case 'parcelar':
				$r = Carteiraok_Captura::parcelar( $cid, (int) ( $p['id'] ?? 0 ), (int) ( $p['parcelas'] ?? 0 ) );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'editar', $r->get_error_message(), array( 'id' => (int) ( $p['id'] ?? 0 ) ) + ( ! empty( $p['volta_historico'] ) ? array( 'de' => 'historico' ) : array() ) );
				}
				$ok = strtolower( wp_generate_password( 10, false, false ) );
				set_transient( 'carteiraok_msg_' . $ok, str_replace( '✅ ', '', $r[1] ), 5 * MINUTE_IN_SECONDS );
				self::voltar( ! empty( $p['volta_historico'] ) ? array( 'aba' => 'historico', 'ok' => $ok ) : array( 'aba' => 'mes', 'mes' => $volta, 'ok' => $ok ) );
				break;

			case 'meio_lote':
				$meio = (int) ( $p['meio_id'] ?? 0 );
				$n    = $meio ? Carteiraok_Lancamentos::trocar_meio_lote( $cid, array_map( 'intval', explode( ',', (string) ( $p['ids'] ?? '' ) ) ), $meio ) : 0;
				$ok   = strtolower( wp_generate_password( 10, false, false ) );
				set_transient( 'carteiraok_msg_' . $ok, $n ? 'Cartão trocado em ' . $n . ' lançamentos.' : 'Escolha um cartão ou conta para trocar.', 5 * MINUTE_IN_SECONDS );
				self::voltar( array( 'aba' => 'historico', 'ok' => $ok ) );
				break;

			case 'apagar_lote':
				$n  = Carteiraok_Lancamentos::apagar_lote_arquivo( $cid, array_map( 'intval', explode( ',', (string) ( $p['ids'] ?? '' ) ) ) );
				$ok = strtolower( wp_generate_password( 10, false, false ) );
				set_transient( 'carteiraok_msg_' . $ok, $n ? $n . ' lançamentos apagados.' : 'Nada para apagar: já tinham sido apagados.', 5 * MINUTE_IN_SECONDS );
				self::voltar( array( 'aba' => 'historico', 'ok' => $ok ) );
				break;

			case 'apagar':
				$apagar = ! empty( $p['emprestimo'] ) ? Carteiraok_Lancamentos::um( $cid, (int) ( $p['id'] ?? 0 ) ) : null;
				if ( $apagar && $apagar->emprestimo_id ) {
					Carteiraok_Lancamentos::apagar_emprestimo( $cid, (int) $apagar->emprestimo_id );
				} else {
					Carteiraok_Lancamentos::apagar( $cid, (int) ( $p['id'] ?? 0 ), ! empty( $p['todas'] ) );
				}
				self::voltar( ( ! empty( $p['volta_historico'] ) ? array( 'aba' => 'historico' ) : self::destino( $p, $volta ) ) + array( 'ok' => 'apagado' ) );
				break;

			case 'valor': // aba Ano: muda só o valor
				$r = Carteiraok_Lancamentos::mudar_valor( $cid, (int) ( $p['id'] ?? 0 ), (string) ( $p['valor'] ?? '' ) );
				if ( is_wp_error( $r ) ) {
					$c = strtolower( wp_generate_password( 10, false, false ) );
					set_transient( 'carteiraok_msg_' . $c, $r->get_error_message(), 5 * MINUTE_IN_SECONDS );
					self::voltar( self::destino( $p, $volta ) + array( 'erro' => $c ) );
				}
				if ( 'diante' === ( $p['alcance'] ?? '' ) ) {
					Carteiraok_Lancamentos::valor_em_diante( $cid, (int) ( $p['id'] ?? 0 ), (string) ( $p['valor'] ?? '' ) );
				}
				self::voltar( self::destino( $p, $volta ) + array( 'ok' => 'salvo' ) );
				break;

			case 'pagar': // folha do Mês sem JavaScript
				$r = self::pagar_da_folha( $cid, (int) ( $p['id'] ?? 0 ), $p );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'mes', $r->get_error_message() );
				}
				self::voltar( array( 'aba' => 'mes', 'mes' => $volta, 'ok' => 'confirmado' ) );
				break;

			case 'confirmar':
				Carteiraok_Lancamentos::confirmar( $cid, (int) ( $p['id'] ?? 0 ), $p['valor'] ?? null );
				if ( 'diante' === ( $p['alcance'] ?? '' ) && '' !== trim( (string) ( $p['valor'] ?? '' ) ) ) {
					Carteiraok_Lancamentos::valor_em_diante( $cid, (int) ( $p['id'] ?? 0 ), (string) $p['valor'] );
				}
				self::voltar( array( 'aba' => 'mes', 'mes' => $volta, 'ok' => 'confirmado' ) );
				break;

			case 'salvar_fixa':
				$r = Carteiraok_Lancamentos::salvar_fixa( $cid, $p, (int) ( $p['id'] ?? 0 ) );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'fixas', $r->get_error_message() );
				}
				self::voltar( array( 'aba' => 'fixas', 'ok' => 'salvo' ) );
				break;

			case 'desligar_fixa':
				Carteiraok_Lancamentos::desligar_fixa( $cid, (int) ( $p['id'] ?? 0 ) );
				self::voltar( array( 'aba' => 'fixas', 'ok' => 'salvo' ) );
				break;

			case 'salvar_meio':
				$tipo = in_array( $p['tipo'] ?? '', array( 'cartao', 'banco', 'dinheiro' ), true ) ? $p['tipo'] : 'banco';
				$ap   = mb_substr( sanitize_text_field( $p['apelido'] ?? '' ), 0, 60 );
				if ( '' === $ap ) {
					self::voltar_erro( 'cadastros', 'Dê um apelido (ex.: Nubank).' );
				}
				$fech = (int) ( $p['dia_fechamento'] ?? 0 );
				$venc = (int) ( $p['dia_vencimento'] ?? 0 );
				if ( 'cartao' === $tipo && ( $fech < 1 || $fech > 31 || $venc < 1 || $venc > 31 ) ) {
					self::voltar_erro( 'cadastros', 'Para cartão, informe o dia em que a fatura fecha e o dia do vencimento. Sem isso não dá para saber em qual fatura cai cada compra.' );
				}
				$logo = 'dinheiro' === $tipo ? '' : Carteiraok_Logos::receber( $cid );
				if ( is_wp_error( $logo ) ) {
					self::voltar_erro( 'cadastros', $logo->get_error_message() );
				}
				$wpdb->insert( Carteiraok_DB::tabela( 'meios' ), array(
					'carteira_id'    => $cid,
					'tipo'           => $tipo,
					'instituicao'    => 'dinheiro' === $tipo ? null : self::instituicao_do_form( $p ),
					'logo'           => $logo ? $logo : null,
					'apelido'        => $ap,
					'final4'         => Carteiraok_Util::final4( $p['final4'] ?? '' ) ?: null,
					'titular_id'     => Carteiraok_Carteira::da_carteira( 'titulares', $p['titular_id'] ?? 0, $cid ),
					'dia_fechamento' => 'cartao' === $tipo ? $fech : null,
					'dia_vencimento' => 'cartao' === $tipo ? $venc : null,
				) + self::saldo_do_form( $p, $tipo ) );
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'pagar_fatura':
				$cart = (int) ( $p['cartao'] ?? 0 );
				$r    = Carteiraok_Lancamentos::pagar_fatura( $cid, $cart, ( $volta ? $volta : '' ) . '-01', (int) ( $p['banco'] ?? 0 ), (string) ( $p['valor'] ?? '' ), (string) ( $p['data'] ?? '' ), $uid );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'cartoes', $r->get_error_message() );
				}
				self::voltar( array( 'aba' => 'cartoes', 'cartao' => $cart, 'mes' => $volta, 'ok' => 'pago' ) );
				break;

			case 'transferir':
				$r = Carteiraok_Transferencias::transferir( $cid, (int) ( $p['de'] ?? 0 ), (int) ( $p['para'] ?? 0 ), (string) ( $p['valor'] ?? '' ), (string) ( $p['data'] ?? '' ), $uid );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'mes', $r->get_error_message() );
				}
				self::voltar( array( 'aba' => 'mes', 'mes' => substr( (string) ( $p['data'] ?? '' ), 0, 7 ) ?: $volta, 'ok' => 'transferido' ) );
				break;

			case 'apagar_transferencia':
				Carteiraok_Transferencias::apagar( $cid, (int) ( $p['id'] ?? 0 ) );
				self::voltar( array( 'aba' => 'mes', 'mes' => $volta, 'ok' => 'apagado' ) );
				break;

			case 'desfazer_pagamento':
				Carteiraok_Lancamentos::desfazer_pagamento( $cid, (int) ( $p['id'] ?? 0 ) );
				self::voltar( array( 'aba' => 'cartoes', 'cartao' => (int) ( $p['cartao'] ?? 0 ), 'mes' => $volta, 'ok' => 'salvo' ) );
				break;

			case 'editar_meio':
				$id = Carteiraok_Carteira::da_carteira( 'meios', $p['id'] ?? 0, $cid );
				$m  = $id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE id = %d', $id ) ) : null;
				$ap = mb_substr( sanitize_text_field( $p['apelido'] ?? '' ), 0, 60 );
				if ( ! $m || '' === $ap ) {
					self::voltar_erro( 'cadastros', 'Dê um apelido (ex.: Nubank).' );
				}
				$dados = array(
					'apelido'    => $ap,
					'final4'     => Carteiraok_Util::final4( $p['final4'] ?? '' ) ?: null,
					'titular_id' => Carteiraok_Carteira::da_carteira( 'titulares', $p['titular_id'] ?? 0, $cid ),
				);
				if ( 'dinheiro' !== $m->tipo ) {
					$logo = Carteiraok_Logos::receber( $cid );
					if ( is_wp_error( $logo ) ) {
						self::voltar_erro( 'cadastros', $logo->get_error_message() );
					}
					$dados['instituicao'] = self::instituicao_do_form( $p );
					if ( $logo || ! empty( $p['tirar_logo'] ) ) {
						Carteiraok_Logos::apagar( (string) $m->logo );
						$dados['logo'] = $logo ? $logo : null;
					}
				}
				if ( 'cartao' === $m->tipo ) {
					$fech = (int) ( $p['dia_fechamento'] ?? 0 );
					$venc = (int) ( $p['dia_vencimento'] ?? 0 );
					if ( $fech < 1 || $fech > 31 || $venc < 1 || $venc > 31 ) {
						self::voltar_erro( 'cadastros', 'Informe o dia em que a fatura fecha e o dia do vencimento.' );
					}
					$dados['dia_fechamento'] = $fech;
					$dados['dia_vencimento'] = $venc;
				}
				$wpdb->update( Carteiraok_DB::tabela( 'meios' ), $dados, array( 'id' => (int) $id, 'carteira_id' => $cid ) );
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'apagar_meio':
				$id = Carteiraok_Carteira::da_carteira( 'meios', $p['id'] ?? 0, $cid );
				if ( ! $id ) {
					self::voltar( array( 'aba' => 'cadastros', 'erro' => 'invalido' ) );
				}
				$usos = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' WHERE carteira_id = %d AND meio_id = %d', $cid, $id ) )
					+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'pagamentos' ) . ' WHERE carteira_id = %d AND (banco_id = %d OR cartao_id = %d)', $cid, $id, $id ) )
					+ (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'recorrentes' ) . ' WHERE carteira_id = %d AND meio_id = %d AND ativo = 1', $cid, $id ) );
				if ( $usos ) {
					// Com histórico, apagar bagunçaria saldo e faturas: esconde (some das listas, o histórico fica).
					$wpdb->update( Carteiraok_DB::tabela( 'meios' ), array( 'ativo' => 0 ), array( 'id' => (int) $id, 'carteira_id' => $cid ) );
					self::voltar_erro( 'cadastros', 'Este tem ' . $usos . ' lançamento(s) ou pagamento(s), então não foi apagado: foi escondido. Ele some das listas, e o histórico continua certo.' );
				}
				Carteiraok_Logos::apagar( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT logo FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE id = %d', $id ) ) );
				$wpdb->delete( Carteiraok_DB::tabela( 'meios' ), array( 'id' => (int) $id, 'carteira_id' => $cid ) );
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'apagado' ) );
				break;

			case 'acertar_saldo':
				$id = Carteiraok_Carteira::da_carteira( 'meios', $p['id'] ?? 0, $cid );
				$s  = self::saldo_do_form( $p, 'banco' );
				if ( ! $id || ! $s ) {
					self::voltar_erro( 'cadastros', 'Informe o saldo e a data.' );
				}
				$wpdb->update( Carteiraok_DB::tabela( 'meios' ), $s, array( 'id' => (int) $id, 'carteira_id' => $cid ) );
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'salvar_titular':
				$nome = sanitize_text_field( $p['nome'] ?? '' );
				if ( '' !== $nome ) {
					Carteiraok_Carteira::criar_titular( $cid, $nome, $p['tipo'] ?? 'pessoa', '', ! empty( $p['reembolsa'] ) );
				}
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'salvar_avisos':
				$wpdb->update( Carteiraok_DB::tabela( 'membros' ), array(
					'avisos'       => ! empty( $p['avisos'] ) ? 1 : 0,
					'avisos_canal' => isset( Carteiraok_Avisos::CANAIS[ $p['avisos_canal'] ?? '' ] ) ? $p['avisos_canal'] : 'whatsapp',
					'avisos_hora'  => max( 5, min( 12, (int) ( $p['avisos_hora'] ?? 8 ) ) ),
				), array( 'carteira_id' => $cid, 'user_id' => $uid ) );
				update_user_meta( $uid, Carteiraok_Avisos::META_SEMANA, ! empty( $p['semana'] ) ? '1' : '0' );
				Carteiraok_Robo::definir( $uid, (string) ( $p['robo_perguntas'] ?? 'tudo' ) );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'salvo' ) ) . '#parte-avisos' );
				exit;
				break;

			case 'salvar_conta':
				$nome  = sanitize_text_field( (string) ( $p['nome'] ?? '' ) );
				$email = sanitize_email( (string) ( $p['email'] ?? '' ) );
				$fone  = Carteiraok_Util::apenas_digitos( (string) ( $p['whatsapp'] ?? '' ) );
				$u     = wp_get_current_user();
				if ( mb_strlen( $nome ) < 3 ) {
					self::voltar_erro( 'conta', 'Informe o seu nome.' );
				}
				if ( ! is_email( $email ) ) {
					self::voltar_erro( 'conta', 'Informe um e-mail válido.' );
				}
				$dono_email = email_exists( $email );
				if ( $dono_email && (int) $dono_email !== $uid ) {
					self::voltar_erro( 'conta', 'Este e-mail já é de outra conta.' );
				}
				if ( '' !== $fone ) {
					if ( strlen( $fone ) < 10 || strlen( $fone ) > 13 ) {
						self::voltar_erro( 'conta', 'Informe o WhatsApp com DDD.' );
					}
					$outro = Carteiraok_Carteira::membro_por_whatsapp( $fone );
					if ( $outro && (int) $outro->user_id !== $uid ) {
						self::voltar_erro( 'conta', 'Este WhatsApp já está ligado a outra conta.' );
					}
				}
				$partes = preg_split( '/\s+/', $nome, 2 );
				$r      = wp_update_user( array( 'ID' => $uid, 'display_name' => $nome, 'first_name' => $partes[0], 'last_name' => $partes[1] ?? '', 'user_email' => $email ) );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'conta', 'Não deu para salvar agora. Tente de novo.' );
				}
				Carteiraok_Carteira::definir_whatsapp( $cid, $uid, $fone );
				if ( isset( $p['titular_eu'] ) ) {
					Carteiraok_Rapido::ligar_titular( $cid, $uid, (int) $p['titular_eu'] );
				}
				self::voltar( array( 'aba' => 'conta', 'ok' => 'salvo' ) );
				break;

			case 'trocar_senha':
				$u    = wp_get_current_user();
				$nova = (string) ( $p['nova'] ?? '' );
				if ( ! wp_check_password( (string) ( $p['atual'] ?? '' ), $u->user_pass, $u->ID ) ) {
					self::voltar_erro( 'conta', 'A senha atual não confere.' );
				}
				if ( strlen( $nova ) < 8 ) {
					self::voltar_erro( 'conta', 'A nova senha precisa ter pelo menos 8 caracteres.' );
				}
				if ( $nova !== (string) ( $p['nova2'] ?? '' ) ) {
					self::voltar_erro( 'conta', 'As duas senhas novas não são iguais.' );
				}
				wp_set_password( $nova, $uid );
				wp_set_auth_cookie( $uid, true, is_ssl() );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'senha' ) ) . '#parte-dados' );
				exit;
				break;

			case 'captura_chave':
				if ( Carteiraok_Captura::ligada() ) {
					set_transient( 'carteiraok_captura_nova_' . $uid, Carteiraok_Captura::nova_chave( $uid ), 10 * MINUTE_IN_SECONDS );
				}
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'chave' ) ) . '#celular' );
				exit;

			case 'captura_cartoes':
				$membros_ids = array_map( function ( $mb ) {
					return (int) $mb->user_id;
				}, Carteiraok_Carteira::membros( $cid ) );
				foreach ( (array) ( $p['cartao_iphone'] ?? array() ) as $chave => $por ) {
					$chave = sanitize_text_field( (string) $chave );
					$por   = is_array( $por ) ? array_map( 'intval', $por ) : array( 0 => (int) $por );
					if ( 1 === count( array_unique( $por ) ) ) {
						Carteiraok_Captura::ligar_cartao_iphone( $cid, $chave, (int) reset( $por ) ); // igual para todos
						continue;
					}
					foreach ( $por as $puid => $meio ) {
						if ( in_array( (int) $puid, $membros_ids, true ) ) {
							Carteiraok_Captura::ligar_cartao_iphone( $cid, $chave, (int) $meio, (int) $puid );
						}
					}
				}
				foreach ( array_keys( (array) ( $p['cartao_tirar'] ?? array() ) ) as $chave ) {
					Carteiraok_Captura::tirar_cartao_iphone( $cid, sanitize_text_field( (string) $chave ) );
				}
				if ( '' !== trim( (string) ( $p['novo_nome'] ?? '' ) ) ) {
					Carteiraok_Captura::incluir_cartao_iphone( $cid, (string) $p['novo_nome'], (int) ( $p['novo_meio'] ?? 0 ) );
				}
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'salvo' ) ) . '#cartoes-iphone' );
				exit;

			case 'lugar_salvar':
				$r = Carteiraok_Categorias::salvar_lugar( $cid, (int) ( $p['id'] ?? 0 ), $p['nome'] ?? '', $p['palavras'] ?? '', (int) ( $p['grupo_id'] ?? 0 ) );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'cadastros', $r->get_error_message() );
				}
				wp_safe_redirect( self::url( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) ) . '#lugares' );
				exit;

			case 'loja_mudar':
				Carteiraok_Categorias::mudar_loja( $cid, (int) ( $p['id'] ?? 0 ), (int) ( $p['grupo_id'] ?? 0 ) );
				wp_safe_redirect( self::url( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) ) . '#lugares' );
				exit;

			case 'lugar_apagar':
				Carteiraok_Categorias::apagar( $cid, (int) ( $p['id'] ?? 0 ) );
				wp_safe_redirect( self::url( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) ) . '#lugares' );
				exit;

			case 'local_ligar':
				if ( Carteiraok_Localizacao::permitido() ) {
					Carteiraok_Localizacao::ligar( $uid, true );
					if ( ! Carteiraok_Localizacao::tem_senha( $uid ) ) {
						set_transient( 'carteiraok_local_nova_' . $uid, Carteiraok_Localizacao::nova_senha( $uid ), 10 * MINUTE_IN_SECONDS );
					}
				}
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'local' ) ) . '#localizacao' );
				exit;

			case 'local_senha':
				if ( Carteiraok_Localizacao::permitido() ) {
					set_transient( 'carteiraok_local_nova_' . $uid, Carteiraok_Localizacao::nova_senha( $uid ), 10 * MINUTE_IN_SECONDS );
				}
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'local_senha' ) ) . '#localizacao' );
				exit;

			case 'local_desligar':
				Carteiraok_Localizacao::ligar( $uid, false );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'local_off' ) ) . '#localizacao' );
				exit;

			case 'local_config':
				update_user_meta( $uid, Carteiraok_Localizacao::META_RETENCAO, max( 1, min( 365, (int) ( $p['retencao'] ?? 90 ) ) ) );
				Carteiraok_Localizacao::reter();
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'salvo' ) ) . '#localizacao' );
				exit;

			case 'local_apagar':
				$ok_d = function ( $d ) {
					return preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) $d ) ? (string) $d : '';
				};
				$n = Carteiraok_Localizacao::apagar( $uid, $ok_d( $p['de'] ?? '' ), $ok_d( $p['ate'] ?? '' ) );
				Carteiraok_Log::info( 'Localização: usuário ' . (int) $uid . ' apagou ' . (int) $n . ' posições.' );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'local_apagado' ) ) . '#localizacao' );
				exit;

			case 'pend_config':
				update_user_meta( $uid, Carteiraok_Pendencias::META_WA, ! empty( $p['whatsapp'] ) ? '1' : '0' );
				update_user_meta( $uid, Carteiraok_Pendencias::META_SIL, max( 0, min( 23, (int) ( $p['sil_ini'] ?? 21 ) ) ) . '-' . max( 0, min( 23, (int) ( $p['sil_fim'] ?? 7 ) ) ) );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'salvo' ) ) . '#pendencias' );
				exit;

			case 'claude_desligar':
				Carteiraok_OAuth::desligar( $uid, (int) ( $p['id'] ?? 0 ) );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'claude' ) ) . '#claude' );
				exit;

			case 'assistentes_ligar':
				$sim = ! empty( $p['ligar'] );
				Carteiraok_OAuth::ligar_pessoa( $uid, $sim );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => $sim ? 'ia_ligada' : 'ia_desligada' ) ) . '#claude' );
				exit;

			case 'assistente_funcoes':
				Carteiraok_OAuth::mudar_funcoes( $uid, (int) ( $p['id'] ?? 0 ), Carteiraok_MCP::funcoes_do_form( $p['funcoes'] ?? array() ) );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'ia_funcoes' ) ) . '#claude' );
				exit;

			case 'assistente_chave':
				$r = Carteiraok_MCP::ligado() ? Carteiraok_OAuth::criar_chave( $cid, $uid, $p['nome'] ?? '', Carteiraok_MCP::funcoes_do_form( $p['funcoes'] ?? array() ) ) : new WP_Error( 'desligado', 'O conector está desligado no momento.' );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'conta', $r->get_error_message() );
				}
				set_transient( 'carteiraok_chave_ia_' . $uid, $r, 10 * MINUTE_IN_SECONDS );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'ia_chave' ) ) . '#claude' );
				exit;

			case 'orcamento_salvar':
				$lim = Carteiraok_Orcamento::limites( $cid );
				foreach ( (array) ( $p['lim'] ?? array() ) as $gid => $v ) {
					$v = is_scalar( $v ) ? trim( (string) $v ) : '';
					$c = '' === $v ? 0 : Carteiraok_Util::para_centavos( $v );
					if ( ( '' !== $v && ! preg_match( '/\\d/', $v ) ) || $c < 0 ) {
						self::voltar_erro( 'orcamento', 'Não entendi o valor "' . mb_substr( sanitize_text_field( $v ), 0, 20 ) . '". Use, por exemplo, 1.500,00.' );
					}
					if ( $c === (int) ( $lim[ (int) $gid ]->limite_centavos ?? 0 ) ) {
						continue; // não mudou
					}
					$r = Carteiraok_Orcamento::definir( $cid, (int) $gid, $c );
					if ( is_wp_error( $r ) ) {
						self::voltar_erro( 'orcamento', $r->get_error_message() );
					}
				}
				self::voltar( array( 'aba' => 'orcamento', 'ok' => 'salvo' ) );
				break;

			case 'orcamento_aviso':
				update_user_meta( $uid, Carteiraok_Orcamento::META_AVISO, ! empty( $p['aviso'] ) ? '1' : '0' );
				self::voltar( array( 'aba' => 'orcamento', 'ok' => 'salvo' ) );
				break;

			case 'esconder_passos':
				update_user_meta( $uid, Carteiraok_Ajuda::META_PASSOS, 'off' );
				self::voltar( array( 'aba' => 'mes' ) );
				break;

			case 'captura_desligar':
				Carteiraok_Captura::desligar( $uid );
				wp_safe_redirect( self::url( array( 'aba' => 'conta', 'ok' => 'desligado' ) ) . '#celular' );
				exit;

			case 'titular_reembolsa':
				$id = Carteiraok_Carteira::da_carteira( 'titulares', $p['id'] ?? 0, $cid );
				if ( $id ) {
					$wpdb->update( Carteiraok_DB::tabela( 'titulares' ), array( 'reembolsa' => ! empty( $p['reembolsa'] ) ? 1 : 0 ), array( 'id' => (int) $id, 'carteira_id' => $cid ) );
				}
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'salvar_grupo':
				$nome = mb_substr( sanitize_text_field( $p['nome'] ?? '' ), 0, 80 );
				$pai  = Carteiraok_Carteira::da_carteira( 'grupos', $p['pai_id'] ?? 0, $cid );
				if ( '' === $nome ) {
					self::voltar( array( 'aba' => 'cadastros' ) );
				}
				if ( $pai ) {
					$tipo = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT tipo FROM ' . Carteiraok_DB::tabela( 'grupos' ) . ' WHERE id = %d', $pai ) );
				} else {
					$tipo = in_array( $p['tipo'] ?? '', Carteiraok_Lancamentos::TIPOS, true ) ? $p['tipo'] : 'saida';
				}
				$wpdb->insert( Carteiraok_DB::tabela( 'grupos' ), array(
					'carteira_id' => $cid,
					'pai_id'      => $pai,
					'nome'        => $nome,
					'tipo'        => $tipo,
					'ordem'       => 999,
				) );
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'grupo_editar':
				$r = Carteiraok_Carteira::editar_grupo( $cid, (int) ( $p['id'] ?? 0 ), $p['nome'] ?? '', isset( $p['pai_id'] ) ? (int) $p['pai_id'] : null );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'cadastros', $r->get_error_message() );
				}
				wp_safe_redirect( self::url( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) ) . '#grupos' );
				exit;

			case 'grupo_mover':
				Carteiraok_Carteira::mover_grupo( $cid, (int) ( $p['id'] ?? 0 ), 'sobe' === ( $p['dir'] ?? '' ) ? 'sobe' : 'desce' );
				wp_safe_redirect( self::url( array( 'aba' => 'cadastros' ) ) . '#grupos' );
				exit;

			case 'desativar':
				$tabela = in_array( $p['o_que'] ?? '', array( 'meios', 'titulares', 'grupos' ), true ) ? $p['o_que'] : '';
				$id     = $tabela ? Carteiraok_Carteira::da_carteira( $tabela, $p['id'] ?? 0, $cid ) : null;
				if ( $id ) {
					$wpdb->update( Carteiraok_DB::tabela( $tabela ), array( 'ativo' => 0 ), array( 'id' => $id, 'carteira_id' => $cid ) );
					if ( 'grupos' === $tabela ) {
						$wpdb->update( Carteiraok_DB::tabela( 'grupos' ), array( 'ativo' => 0 ), array( 'pai_id' => $id, 'carteira_id' => $cid ) );
					}
				}
				self::voltar( array( 'aba' => 'cadastros', 'ok' => 'salvo' ) );
				break;

			case 'convite':
				$dono = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT dono_id FROM ' . Carteiraok_DB::tabela( 'carteiras' ) . ' WHERE id = %d', $cid ) );
				if ( $dono !== $uid ) {
					self::voltar( array( 'aba' => 'pessoas', 'erro' => 'permissao' ) );
				}
				$link = Carteiraok_Conta::gerar_convite( $cid );
				set_transient( 'carteiraok_link_' . $cid, $link, Carteiraok_Conta::CONVITE_DIAS * DAY_IN_SECONDS );
				self::voltar( array( 'aba' => 'pessoas', 'ok' => 'convite' ) );
				break;

			case 'excluir_conta':
				$u = wp_get_current_user();
				if ( 'EXCLUIR' !== strtoupper( trim( (string) ( $p['confirma'] ?? '' ) ) ) ) {
					self::voltar_erro( 'conta', 'Digite EXCLUIR para confirmar.' );
				}
				if ( ! wp_check_password( (string) ( $p['senha'] ?? '' ), $u->user_pass, $u->ID ) ) {
					self::voltar_erro( 'conta', 'Senha não confere.' );
				}
				$r = Carteiraok_Privacidade::excluir_conta( $uid );
				if ( is_wp_error( $r ) ) {
					self::voltar_erro( 'conta', $r->get_error_message() );
				}
				wp_logout();
				wp_safe_redirect( add_query_arg( 'excluida', '1', home_url( '/' ) ) );
				exit;
		}
		self::voltar( array( 'erro' => 'invalido' ) );
	}
}
