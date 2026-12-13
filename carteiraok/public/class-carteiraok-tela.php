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
		add_action( 'init', array( __CLASS__, 'arquivos_app' ), 1 );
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
		if ( ! has_site_icon() ) {
			echo '<link rel="icon" type="image/png" sizes="32x32" href="' . esc_url( self::marca( 'icone-32.png' ) ) . '">' . "\n";
			echo '<link rel="icon" type="image/png" sizes="192x192" href="' . esc_url( self::marca( 'icone-192.png' ) ) . '">' . "\n";
		}
		// Ícone da tela de início do iPhone: fundo cheio (o iOS pinta de preto o que é transparente).
		echo '<link rel="apple-touch-icon" href="' . esc_url( self::marca( 'apple-180.png' ) ) . '">' . "\n";
		echo '<meta name="theme-color" content="#f4f6fa">' . "\n";
		if ( ! doing_action( 'login_head' ) && ! self::eh_tela() ) {
			return; // páginas do tema (ex.: Política de Privacidade) não viram app
		}
		// App instalado (PWA): manifesto, jeito de app no iPhone e o service worker (só arquivos fixos).
		echo '<link rel="manifest" href="' . esc_url( home_url( '/carteiraok.webmanifest' ) ) . '">' . "\n";
		echo '<meta name="mobile-web-app-capable" content="yes">' . "\n";
		echo '<meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
		echo '<meta name="apple-mobile-web-app-title" content="CarteiraOK">' . "\n";
		echo '<meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
		echo '<meta name="cok-sw" content="' . esc_url( home_url( '/carteiraok-sw.js' ) ) . '">' . "\n";
		// Abertura com o "C" (1ª tela da sessão no app) e modo ocultar valores antes de pintar a tela.
		echo "<script>try{if((window.matchMedia('(display-mode: standalone)').matches||navigator.standalone)&&!sessionStorage.getItem('cokAberto')){document.documentElement.className+=' cok-com-abertura';sessionStorage.setItem('cokAberto','1');}if(localStorage.getItem('cokOculto')==='1'){document.documentElement.className+=' cok-oculto';}}catch(e){}</script>\n";
	}

	/** Endereço (caminho) de uma URL do site, para o manifesto. */
	private static function caminho( $url ) {
		$c = (string) wp_parse_url( $url, PHP_URL_PATH );
		$q = (string) wp_parse_url( $url, PHP_URL_QUERY );
		return ( '' === $c ? '/' : $c ) . ( '' !== $q ? '?' . $q : '' );
	}

	/**
	 * /carteiraok.webmanifest e /carteiraok-sw.js: ficam na raiz do site para o app cobrir todas as telas
	 * (o WordPress manda para o index.php porque o arquivo não existe, como no OAuth).
	 */
	public static function arquivos_app() {
		$caminho = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ); // phpcs:ignore
		$raiz    = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $raiz . '/carteiraok.webmanifest' === $caminho ) {
			self::enviar( 'application/manifest+json', wp_json_encode( self::manifesto(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'public, max-age=3600' );
		}
		if ( $raiz . '/carteiraok-sw.js' === $caminho ) {
			header( 'Service-Worker-Allowed: ' . ( '' === $raiz ? '/' : $raiz . '/' ) );
			self::enviar( 'application/javascript', self::service_worker(), 'no-cache' );
		}
	}

	private static function enviar( $tipo, $corpo, $cache ) {
		do_action( 'litespeed_control_set_nocache', 'carteiraok app' );
		status_header( 200 );
		header( 'Content-Type: ' . $tipo . '; charset=utf-8' );
		header( 'Cache-Control: ' . $cache );
		header( 'X-Content-Type-Options: nosniff' );
		echo $corpo; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function manifesto() {
		$painel = self::caminho( Carteiraok_Painel::url() );
		$raiz   = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/';
		$icone  = function ( $arq, $t, $uso ) {
			return array( 'src' => self::caminho( self::marca( $arq ) ), 'sizes' => $t . 'x' . $t, 'type' => 'image/png', 'purpose' => $uso );
		};
		return array(
			'id'               => $painel,
			'name'             => 'CarteiraOK',
			'short_name'       => 'CarteiraOK',
			'description'      => 'Seu dinheiro e o da sua empresa organizados, sem planilha.',
			'lang'             => 'pt-BR',
			'dir'              => 'ltr',
			'start_url'        => $painel,
			'scope'            => $raiz,
			'display'          => 'standalone',
			'orientation'      => 'portrait',
			'background_color' => '#f4f6fa',
			'theme_color'      => '#f4f6fa',
			'categories'       => array( 'finance', 'productivity' ),
			'icons'            => array(
				$icone( 'icone-192.png', 192, 'any' ),
				$icone( 'icone-512.png', 512, 'any' ),
				$icone( 'mascara-192.png', 192, 'maskable' ),
				$icone( 'mascara-512.png', 512, 'maskable' ),
			),
		);
	}

	/**
	 * Service worker mínimo: guarda só CSS, JS e imagens do próprio plugin (com ?ver=, que muda a cada versão).
	 * Nunca guarda páginas, admin-post, admin-ajax nem a API: tudo o que tem dinheiro ou pede login vai sempre à rede.
	 */
	public static function service_worker() {
		$base = (string) wp_parse_url( CARTEIRAOK_URL . 'public/', PHP_URL_PATH );
		return "/* CarteiraOK " . CARTEIRAOK_VERSION . " – só arquivos fixos; nada financeiro fica guardado. */\n"
			. "var CACHE = 'cok-estaticos-" . CARTEIRAOK_VERSION . "';\n"
			. 'var BASE = ' . wp_json_encode( $base ) . ";\n"
			. <<<'JS'
self.addEventListener( 'install', function () { self.skipWaiting(); } );
self.addEventListener( 'activate', function ( e ) {
	e.waitUntil( caches.keys().then( function ( ks ) {
		return Promise.all( ks.filter( function ( k ) { return 0 === k.indexOf( 'cok-' ) && k !== CACHE; } ).map( function ( k ) { return caches.delete( k ); } ) );
	} ).then( function () { return self.clients.claim(); } ) );
} );
self.addEventListener( 'fetch', function ( e ) {
	var r = e.request;
	if ( 'GET' !== r.method || 'navigate' === r.mode ) { return; }
	var u = new URL( r.url );
	if ( u.origin !== self.location.origin || 0 !== u.pathname.indexOf( BASE ) || ! /\.(css|js|png|jpe?g|svg|webp|woff2?)$/.test( u.pathname ) ) { return; }
	e.respondWith( caches.open( CACHE ).then( function ( c ) {
		return c.match( r ).then( function ( achou ) {
			return achou || fetch( r ).then( function ( resp ) {
				if ( resp.ok && 'basic' === resp.type ) { c.put( r, resp.clone() ); }
				return resp;
			} );
		} );
	} ) );
} );
JS;
	}

	/** Logo + nome, usado no topo das telas. */
	public static function logo( $tamanho = 30 ) {
		return '<span class="cok-logo"><img src="' . esc_url( self::marca( 'icone-96.png' ) ) . '" width="' . (int) $tamanho . '" height="' . (int) $tamanho . '" alt=""><span>CarteiraOK</span></span>';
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
