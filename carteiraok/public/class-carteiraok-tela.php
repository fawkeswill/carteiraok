<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tela de aplicativo: Painel, Entrar e a capa usam um modelo próprio (public/tela.php),
 * sem o cabeçalho, o menu e o CSS do tema. Também põe o ícone da marca no navegador e no celular.
 */
class Carteiraok_Tela {

	public static function iniciar() {
		add_filter( 'template_include', array( __CLASS__, 'modelo' ), 99 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'tirar_tema' ), 999 );
		add_action( 'wp_head', array( __CLASS__, 'icones' ), 1 );
		add_action( 'login_head', array( __CLASS__, 'icones' ), 1 );
		add_shortcode( 'carteiraok_inicio', array( __CLASS__, 'inicio' ) );
	}

	public static function marca( $arquivo ) {
		return CARTEIRAOK_URL . 'public/marca/' . $arquivo;
	}

	/** É uma das telas do app? */
	public static function eh_tela() {
		if ( ! is_page() && ! is_front_page() ) {
			return false;
		}
		$id  = (int) get_queried_object_id();
		$ids = array( (int) Carteiraok_Util::config( 'pagina_painel_id' ), (int) Carteiraok_Util::config( 'pagina_entrar_id' ), (int) Carteiraok_Util::config( 'pagina_inicio_id' ) );
		return $id && in_array( $id, $ids, true );
	}

	public static function modelo( $modelo ) {
		return self::eh_tela() ? CARTEIRAOK_DIR . 'public/tela.php' : $modelo;
	}

	/** Nas telas do app, só o nosso CSS (o do tema muda fontes, larguras e botões). */
	public static function tirar_tema() {
		if ( ! self::eh_tela() ) {
			return;
		}
		wp_enqueue_style( 'carteiraok' );
		global $wp_styles;
		foreach ( (array) $wp_styles->queue as $h ) {
			$src = isset( $wp_styles->registered[ $h ] ) ? (string) $wp_styles->registered[ $h ]->src : '';
			if ( false !== strpos( $src, '/themes/' ) || false !== strpos( $src, 'hostinger' ) ) {
				wp_dequeue_style( $h );
			}
		}
	}

	public static function icones() {
		if ( has_site_icon() ) {
			return;
		}
		echo '<link rel="icon" type="image/png" sizes="32x32" href="' . esc_url( self::marca( 'icone-32.png' ) ) . '">' . "\n";
		echo '<link rel="icon" type="image/png" sizes="192x192" href="' . esc_url( self::marca( 'icone-192.png' ) ) . '">' . "\n";
		echo '<link rel="apple-touch-icon" href="' . esc_url( self::marca( 'icone-180.png' ) ) . '">' . "\n";
		echo '<meta name="theme-color" content="#ffffff">' . "\n";
	}

	/** Logo + nome, usado no topo das telas. */
	public static function logo( $tamanho = 32 ) {
		return '<span class="cok-logo"><img src="' . esc_url( self::marca( 'icone-96.png' ) ) . '" width="' . (int) $tamanho . '" height="' . (int) $tamanho . '" alt=""><span>Carteiraok</span></span>';
	}

	/** Capa do site: [carteiraok_inicio]. */
	public static function inicio() {
		wp_enqueue_style( 'carteiraok' );
		$entrar = Carteiraok_Conta::url();
		$h  = '<div class="cok cok-capa">';
		$h .= '<img class="cok-capa-icone" src="' . esc_url( self::marca( 'icone-192.png' ) ) . '" width="96" height="96" alt="Carteiraok">';
		$h .= '<h1>Seu dinheiro organizado,<br>sem planilha.</h1>';
		$h .= '<p class="cok-capa-sub">Mande a fatura, a nota ou um áudio. A gente lança, separa por grupo e mostra quanto entrou, saiu e sobrou — do seu bolso e da sua empresa.</p>';
		if ( is_user_logged_in() ) {
			$h .= '<p><a class="cok-botao" href="' . esc_url( Carteiraok_Painel::url() ) . '">Abrir minha carteira</a></p>';
		} else {
			$h .= '<p class="cok-capa-botoes"><a class="cok-botao" href="' . esc_url( add_query_arg( 'aba', 'criar', $entrar ) ) . '">Criar conta</a> <a class="cok-botao cok-claro" href="' . esc_url( $entrar ) . '">Entrar</a></p>';
		}
		$h .= '<ul class="cok-capa-itens"><li><strong>Fatura do cartão</strong> lida em segundos, parcelas nas faturas certas.</li><li><strong>Duas pessoas</strong> na mesma carteira, cada uma com seu login.</li><li><strong>Só o necessário:</strong> do cartão guardamos só os 4 últimos números.</li></ul>';
		$h .= '</div>';
		return $h;
	}
}
