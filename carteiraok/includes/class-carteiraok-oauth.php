<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Login dos assistentes de IA (OAuth 2.1 com PKCE) para o conector MCP: Claude, ChatGPT, Muse e outros (0.58.0).
 *
 * O conector do claude.ai roda na nuvem da Anthropic e só sabe entrar por OAuth: ele descobre os endereços em
 * /.well-known/oauth-protected-resource e /.well-known/oauth-authorization-server, registra-se sozinho
 * (cadastro dinâmico, RFC 7591), abre a tela "Permitir" no navegador da pessoa (que entra com a senha do Carteiraok)
 * e troca o código por um token. Cada pessoa liga o próprio Claude; o token vale só para a carteira dela.
 *
 * Guardamos só o hash dos tokens (tabela conectores) e dos segredos de cliente (opção carteiraok_oauth_clientes).
 * Endereços de retorno aceitos: só os dos assistentes em RETORNOS (e localhost, para o MCP Inspector). Aceitar qualquer
 * endereço deixaria um site falso pedir o "Permitir" e receber o acesso. Recusados ficam no registro, para avaliar.
 * Assistente fora da lista: "chave do assistente" (cokm_...), criada em Minha conta, uma linha a mais em conectores.
 * A pessoa escolhe o que cada conexão pode fazer (coluna funcoes; nomes em Carteiraok_MCP::FUNCOES).
 */
class Carteiraok_OAuth {

	const ESCOPO        = 'carteiraok';
	const OPCAO_CLIENTES = 'carteiraok_oauth_clientes';
	const MAX_CLIENTES  = 100;
	const VIDA_ACESSO   = DAY_IN_SECONDS;
	const VIDA_RENOVA   = 180 * DAY_IN_SECONDS;
	const CHAVE_PARADA  = 180; // dias sem uso até a chave do assistente parar de valer
	const MAX_CHAVES    = 5;
	const META_LIGADO   = 'carteiraok_assistentes'; // '0' = a pessoa desligou todos os assistentes

	/** Quem pode receber o login: nome, servidor (host), começo do caminho ('' = qualquer) e se vale para subdomínios. */
	const RETORNOS = array(
		array( 'Claude', 'claude.ai', '', true ),
		array( 'Claude', 'claude.com', '', true ),
		array( 'Claude', 'anthropic.com', '', true ),
		array( 'ChatGPT', 'chatgpt.com', '/connector_platform_oauth_redirect', false ),
		array( 'ChatGPT', 'chatgpt.com', '/connector/oauth/', false ),
		array( 'Muse (Meta)', 'agent.meta.ai', '/api/hatch/oauth/callback', false ),
		array( 'Grok', 'grok.com', '/connectors-oauth-exchange-code', false ),
		array( 'Grok', 'console.x.ai', '/connectors-oauth-exchange-code', false ),
		array( 'Perplexity', 'www.perplexity.ai', '/rest/connections/oauth_callback', false ),
		array( 'Perplexity', 'enterprise.perplexity.ai', '/rest/connections/oauth_callback', false ),
		array( 'Mistral', 'callback.mistral.ai', '/v1/integrations_auth/oauth2_callback', false ),
	);

	/** A pessoa deixa os assistentes acessarem? (sem escolha = sim; mesmo assim nada entra sem o "Permitir" dela) */
	public static function pessoa_ligou( $uid ) {
		return '0' !== (string) get_user_meta( (int) $uid, self::META_LIGADO, true );
	}

	public static function ligar_pessoa( $uid, $sim ) {
		update_user_meta( (int) $uid, self::META_LIGADO, $sim ? '1' : '0' );
	}

	public static function iniciar() {
		add_action( 'init', array( __CLASS__, 'bem_conhecidos' ), 0 );
		add_action( 'template_redirect', array( __CLASS__, 'tela_autorizar' ), 0 );
		add_action( 'rest_api_init', array( __CLASS__, 'rotas' ) );
	}

	public static function emissor() {
		return untrailingslashit( home_url() );
	}

	public static function url_autorizar( $args = array() ) {
		return add_query_arg( array_merge( array( 'carteiraok_oauth' => 'autorizar' ), $args ), home_url( '/' ) );
	}

	public static function metadados_servidor() {
		return array(
			'issuer'                                => self::emissor(),
			'authorization_endpoint'                => self::url_autorizar(),
			'token_endpoint'                        => rest_url( 'carteiraok/v1/oauth/token' ),
			'registration_endpoint'                 => rest_url( 'carteiraok/v1/oauth/registrar' ),
			'revocation_endpoint'                   => rest_url( 'carteiraok/v1/oauth/revogar' ),
			'response_types_supported'              => array( 'code' ),
			'grant_types_supported'                 => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'      => array( 'S256' ),
			'token_endpoint_auth_methods_supported' => array( 'none', 'client_secret_post', 'client_secret_basic' ),
			'scopes_supported'                      => array( self::ESCOPO ),
			'service_documentation'                 => home_url( '/' ),
		);
	}

	public static function metadados_recurso() {
		return array(
			'resource'                 => Carteiraok_MCP::url(),
			'authorization_servers'    => array( self::emissor() ),
			'bearer_methods_supported' => array( 'header' ),
			'scopes_supported'         => array( self::ESCOPO ),
			'resource_name'            => 'Carteira OK',
		);
	}

	/** /.well-known/... (o WordPress manda para o index.php porque o arquivo não existe). */
	public static function bem_conhecidos() {
		$caminho = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		if ( 0 !== strpos( $caminho, '/.well-known/' ) || ! Carteiraok_MCP::ligado() ) {
			return;
		}
		if ( 0 === strpos( $caminho, '/.well-known/oauth-protected-resource' ) ) {
			self::json( self::metadados_recurso() );
		}
		if ( 0 === strpos( $caminho, '/.well-known/oauth-authorization-server' ) || 0 === strpos( $caminho, '/.well-known/openid-configuration' ) ) {
			self::json( self::metadados_servidor() );
		}
	}

	private static function json( $dados, $cod = 200 ) {
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'carteiraok oauth' );
		status_header( $cod );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Access-Control-Allow-Origin: *' );
		echo wp_json_encode( $dados ); // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	public static function rotas() {
		register_rest_route( 'carteiraok/v1', '/oauth/registrar', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'rota_registrar' ) ) );
		register_rest_route( 'carteiraok/v1', '/oauth/token', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'rota_token' ) ) );
		register_rest_route( 'carteiraok/v1', '/oauth/revogar', array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'rota_revogar' ) ) );
	}

	private static function erro( $codigo, $descricao, $status = 400 ) {
		$r = new WP_REST_Response( array( 'error' => $codigo, 'error_description' => $descricao ), $status );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}

	private static function hash( $s ) {
		return hash_hmac( 'sha256', (string) $s, wp_salt( 'auth' ) );
	}

	/* ---------------- Clientes (cadastro dinâmico) ---------------- */

	/** Endereço de retorno aceito? Só HTTPS dos assistentes de RETORNOS, ou localhost. */
	public static function retorno_valido( $uri ) {
		return '' !== self::nome_do_retorno( $uri );
	}

	/** Nome do assistente dono do endereço de retorno ('' = não aceito). O nome sai daqui, não do que o aplicativo diz ser. */
	public static function nome_do_retorno( $uri ) {
		$p = wp_parse_url( (string) $uri );
		if ( ! $p || empty( $p['host'] ) || ! empty( $p['fragment'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
			return '';
		}
		$host = strtolower( $p['host'] );
		if ( in_array( $host, array( 'localhost', '127.0.0.1' ), true ) ) {
			return in_array( $p['scheme'] ?? '', array( 'http', 'https' ), true ) ? 'Programa neste computador' : '';
		}
		if ( 'https' !== ( $p['scheme'] ?? '' ) || ! in_array( (int) ( $p['port'] ?? 443 ), array( 443 ), true ) ) {
			return '';
		}
		$caminho = (string) ( $p['path'] ?? '/' );
		if ( false !== strpos( $caminho, '..' ) ) {
			return '';
		}
		foreach ( self::RETORNOS as $r ) {
			$casa = $host === $r[1] || ( $r[3] && substr( $host, -strlen( '.' . $r[1] ) ) === '.' . $r[1] );
			if ( $casa && ( '' === $r[2] || 0 === strpos( $caminho, $r[2] ) ) ) {
				return $r[0];
			}
		}
		return '';
	}

	public static function cliente( $client_id ) {
		$todos = get_option( self::OPCAO_CLIENTES, array() );
		return is_array( $todos ) && isset( $todos[ $client_id ] ) ? $todos[ $client_id ] : null;
	}

	public static function rota_registrar( WP_REST_Request $req ) {
		if ( ! Carteiraok_MCP::ligado() ) {
			return self::erro( 'temporarily_unavailable', 'Conector desligado.', 503 );
		}
		$ip = 'carteiraok_oauth_reg_' . md5( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		$n  = (int) get_transient( $ip );
		if ( $n >= 20 ) {
			return self::erro( 'slow_down', 'Muitos cadastros. Tente mais tarde.', 429 );
		}
		set_transient( $ip, $n + 1, HOUR_IN_SECONDS );
		$p    = (array) $req->get_json_params();
		$uris = array_values( array_filter( array_map( 'strval', (array) ( $p['redirect_uris'] ?? array() ) ) ) );
		if ( ! $uris ) {
			return self::erro( 'invalid_redirect_uri', 'Falta o endereço de retorno.' );
		}
		foreach ( $uris as $u ) {
			if ( ! self::retorno_valido( $u ) ) {
				Carteiraok_Log::aviso( 'Conector: assistente fora da lista tentou se cadastrar (' . mb_substr( sanitize_text_field( (string) wp_parse_url( $u, PHP_URL_HOST ) ), 0, 80 ) . '). Se for conhecido, dá para incluir; até lá, use a chave do assistente.' );
				return self::erro( 'invalid_redirect_uri', 'Endereço de retorno não permitido: ' . $u . '. Use a chave do assistente (Minha conta, Assistentes de IA).' );
			}
		}
		$metodo = in_array( $p['token_endpoint_auth_method'] ?? 'none', array( 'client_secret_post', 'client_secret_basic' ), true ) ? $p['token_endpoint_auth_method'] : 'none';
		$id     = 'cokc_' . wp_generate_password( 24, false, false );
		$nome   = mb_substr( sanitize_text_field( (string) ( $p['client_name'] ?? 'Assistente' ) ), 0, 80 );
		$c      = array( 'nome' => '' !== $nome ? $nome : 'Assistente', 'uris' => $uris, 'metodo' => $metodo, 'criado' => time() );
		$resp   = array(
			'client_id'                  => $id,
			'client_id_issued_at'        => $c['criado'],
			'client_name'                => $c['nome'],
			'redirect_uris'              => $uris,
			'grant_types'                => array( 'authorization_code', 'refresh_token' ),
			'response_types'             => array( 'code' ),
			'token_endpoint_auth_method' => $metodo,
			'scope'                      => self::ESCOPO,
		);
		if ( 'none' !== $metodo ) {
			$segredo                     = wp_generate_password( 40, false, false );
			$c['segredo']                = self::hash( $segredo );
			$resp['client_secret']       = $segredo;
			$resp['client_secret_expires_at'] = 0;
		}
		$todos = get_option( self::OPCAO_CLIENTES, array() );
		$todos = is_array( $todos ) ? $todos : array();
		$todos[ $id ] = $c;
		if ( count( $todos ) > self::MAX_CLIENTES ) {
			// Guarda os mais novos e os que têm conexão ativa.
			global $wpdb;
			$ativos = array_flip( (array) $wpdb->get_col( 'SELECT DISTINCT client_id FROM ' . Carteiraok_DB::tabela( 'conectores' ) ) ); // phpcs:ignore
			uasort( $todos, function ( $a, $b ) {
				return $b['criado'] - $a['criado'];
			} );
			$novo = array();
			foreach ( $todos as $k => $v ) {
				if ( isset( $ativos[ $k ] ) || count( $novo ) < self::MAX_CLIENTES ) {
					$novo[ $k ] = $v;
				}
			}
			$todos = $novo;
		}
		update_option( self::OPCAO_CLIENTES, $todos, false );
		$r = new WP_REST_Response( $resp, 201 );
		$r->header( 'Cache-Control', 'no-store' );
		return $r;
	}

	/* ---------------- Tela "Permitir" ---------------- */

	/** Parâmetros do pedido de autorização, conferidos. Devolve array ou string com o erro. */
	private static function pedido( array $g ) {
		$c = self::cliente( (string) ( $g['client_id'] ?? '' ) );
		if ( ! $c ) {
			return 'Este aplicativo não está cadastrado. Remova o conector no assistente e adicione de novo.';
		}
		$uri = (string) ( $g['redirect_uri'] ?? '' );
		if ( '' === $uri && 1 === count( $c['uris'] ) ) {
			$uri = $c['uris'][0];
		}
		if ( ! in_array( $uri, $c['uris'], true ) ) {
			return 'Endereço de retorno diferente do cadastrado.';
		}
		if ( 'code' !== ( $g['response_type'] ?? '' ) || 'S256' !== ( $g['code_challenge_method'] ?? '' ) || ! preg_match( '/^[A-Za-z0-9_\-]{43,128}$/', (string) ( $g['code_challenge'] ?? '' ) ) ) {
			return 'Pedido de login incompleto (falta o PKCE).';
		}
		return array(
			'client_id'      => (string) $g['client_id'],
			'redirect_uri'   => $uri,
			'state'          => mb_substr( (string) ( $g['state'] ?? '' ), 0, 500 ),
			'code_challenge' => (string) $g['code_challenge'],
			'resource'       => mb_substr( (string) ( $g['resource'] ?? '' ), 0, 300 ),
			'nome'           => self::nome_do_retorno( $uri ),
		);
	}

	public static function tela_autorizar() {
		if ( 'autorizar' !== ( $_GET['carteiraok_oauth'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		nocache_headers();
		do_action( 'litespeed_control_set_nocache', 'carteiraok oauth' );
		if ( ! Carteiraok_MCP::ligado() ) {
			self::pagina( '<p>O conector está desligado no momento.</p>' );
		}
		$g = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification
		// Volta do login: o pedido ficou guardado.
		if ( ! empty( $g['pedido'] ) ) {
			$salvo = get_transient( 'carteiraok_oauth_pedido_' . preg_replace( '/[^a-z0-9]/', '', (string) $g['pedido'] ) );
			if ( is_array( $salvo ) ) {
				$g = $salvo + $g;
			}
		}
		$ped = self::pedido( $g );
		if ( is_string( $ped ) ) {
			self::pagina( '<p>' . esc_html( $ped ) . '</p>' );
		}
		if ( ! is_user_logged_in() ) {
			$k = strtolower( wp_generate_password( 16, false, false ) );
			set_transient( 'carteiraok_oauth_pedido_' . $k, array_intersect_key( $g, array_flip( array( 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'response_type', 'resource', 'scope' ) ) ), 30 * MINUTE_IN_SECONDS );
			wp_safe_redirect( Carteiraok_Conta::url( array( 'pedido' => $k ) ) );
			exit;
		}
		$uid = get_current_user_id();
		$cid = Carteiraok_Carteira::da_pessoa( $uid );
		if ( ! $cid || ! current_user_can( 'carteiraok_acessar' ) ) {
			self::pagina( '<p>Esta conta não tem uma carteira no Carteiraok.</p>' );
		}
		if ( ! self::pessoa_ligou( $uid ) ) {
			self::pagina( '<h1>Assistentes desligados</h1><p>Você desligou o acesso de assistentes de IA à sua carteira. Para conectar, ligue de novo em <a href="' . esc_url( Carteiraok_Painel::url( array( 'aba' => 'conta' ) ) . '#claude' ) . '">Minha conta › Assistentes de IA</a> e repita a conexão.</p>' );
		}
		$host = (string) wp_parse_url( $ped['redirect_uri'], PHP_URL_HOST );
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			if ( ! wp_verify_nonce( (string) ( $_POST['_cok'] ?? '' ), 'carteiraok_oauth_' . $ped['client_id'] ) ) {
				self::pagina( '<p>O pedido expirou. Volte ao assistente e tente de novo.</p>' );
			}
			if ( empty( $_POST['permitir'] ) ) {
				self::voltar_cliente( $ped, array( 'error' => 'access_denied', 'error_description' => 'A pessoa não permitiu.' ) );
			}
			$funcoes = Carteiraok_MCP::funcoes_do_form( wp_unslash( $_POST['funcoes'] ?? array() ) );
			if ( ! $funcoes ) {
				self::pagina( '<h1>Falta escolher</h1><p>Marque pelo menos uma função para o assistente. <a href="javascript:history.back()">Voltar</a></p>' );
			}
			$codigo = wp_generate_password( 48, false, false );
			set_transient( 'carteiraok_oauth_codigo_' . self::hash( $codigo ), array(
				'client_id'      => $ped['client_id'],
				'redirect_uri'   => $ped['redirect_uri'],
				'code_challenge' => $ped['code_challenge'],
				'user_id'        => $uid,
				'carteira_id'    => $cid,
				'nome'           => $ped['nome'],
				'funcoes'        => implode( ',', $funcoes ),
			), 10 * MINUTE_IN_SECONDS );
			Carteiraok_Log::info( 'Conector: ' . $ped['nome'] . ' autorizado pelo usuário ' . $uid . ' (' . $host . ').' );
			self::voltar_cliente( $ped, array( 'code' => $codigo ) );
		}
		$u  = wp_get_current_user();
		$h  = '<h1>Ligar ' . esc_html( $ped['nome'] ) . ' à sua Carteira OK</h1>';
		$h .= '<p><strong>' . esc_html( $ped['nome'] ) . '</strong> (' . esc_html( $host ) . ') quer acessar a carteira de <strong>' . esc_html( $u->display_name ) . '</strong>. Marque o que ele pode fazer:</p>';
		$h .= '<form method="post"><input type="hidden" name="_cok" value="' . esc_attr( wp_create_nonce( 'carteiraok_oauth_' . $ped['client_id'] ) ) . '">' . Carteiraok_MCP::caixas_funcoes( Carteiraok_MCP::funcoes_padrao(), $uid );
		$h .= '<p class="nota">O que ele ler vai para a empresa do assistente, pelas regras dela. Ele nunca movimenta dinheiro de verdade nem vê sua senha. Você muda ou desliga quando quiser em Minha conta › Assistentes de IA.</p>';
		$h .= '<button name="permitir" value="1" class="sim">Permitir</button> <button name="negar" value="1" class="nao">Cancelar</button></form>';
		$h .= '<p class="nota">Não é você? <a href="' . esc_url( wp_logout_url( self::url_autorizar( array_intersect_key( $g, array_flip( array( 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'response_type', 'resource' ) ) ) ) ) ) . '">Entrar com outra conta</a></p>';
		self::pagina( $h );
	}

	private static function voltar_cliente( array $ped, array $args ) {
		if ( '' !== $ped['state'] ) {
			$args['state'] = $ped['state'];
		}
		$args['iss'] = self::emissor();
		wp_redirect( add_query_arg( array_map( 'rawurlencode', $args ), $ped['redirect_uri'] ) ); // phpcs:ignore WordPress.Security.SafeRedirect -- endereço conferido no cadastro do cliente
		exit;
	}

	private static function pagina( $corpo ) {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!DOCTYPE html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>Carteira OK · Conectar assistente</title>'
			. '<style>body{font-family:-apple-system,system-ui,sans-serif;color:#0b1220;max-width:30rem;margin:2rem auto;padding:0 1.2rem;line-height:1.5}h1{font-size:1.35rem}.nota{color:#5b6475;font-size:.92rem}button{font:inherit;border:0;border-radius:999px;padding:.7rem 1.4rem;cursor:pointer}.sim{background:#0a3cf0;color:#fff}.nao{background:#eef0f5;color:#0b1220}.cok-funcao{display:flex;gap:.6rem;align-items:flex-start;margin:.7rem 0}.cok-funcao input{width:1.15rem;height:1.15rem;margin-top:.2rem;flex:none}.cok-funcao small{display:block;color:#5b6475}a{color:#0a3cf0}</style></head><body>'
			. '<p><img src="' . esc_url( Carteiraok_Tela::marca( 'carteiraok-logo.png' ) ) . '" alt="Carteira OK" width="40" height="40"></p>'
			. $corpo . '</body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/* ---------------- Token ---------------- */

	private static function credenciais_cliente( WP_REST_Request $req ) {
		$id      = (string) $req->get_param( 'client_id' );
		$segredo = (string) $req->get_param( 'client_secret' );
		$auth    = (string) $req->get_header( 'authorization' );
		if ( '' === $auth && ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']; // phpcs:ignore
		}
		if ( 0 === stripos( $auth, 'Basic ' ) ) {
			$par = explode( ':', (string) base64_decode( substr( $auth, 6 ) ), 2 ); // phpcs:ignore
			if ( 2 === count( $par ) ) {
				$id      = rawurldecode( $par[0] );
				$segredo = rawurldecode( $par[1] );
			}
		}
		$c = self::cliente( $id );
		if ( ! $c ) {
			return null;
		}
		if ( ( $c['metodo'] ?? 'none' ) !== 'none' && ( '' === $segredo || ! hash_equals( (string) $c['segredo'], self::hash( $segredo ) ) ) ) {
			return null;
		}
		return $id;
	}

	public static function rota_token( WP_REST_Request $req ) {
		if ( ! Carteiraok_MCP::ligado() ) {
			return self::erro( 'temporarily_unavailable', 'Conector desligado.', 503 );
		}
		$client = self::credenciais_cliente( $req );
		if ( ! $client ) {
			return self::erro( 'invalid_client', 'Cliente desconhecido ou segredo errado.', 401 );
		}
		$tipo = (string) $req->get_param( 'grant_type' );
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'conectores' );
		if ( 'authorization_code' === $tipo ) {
			$chave = 'carteiraok_oauth_codigo_' . self::hash( (string) $req->get_param( 'code' ) );
			$cod   = get_transient( $chave );
			delete_transient( $chave ); // vale uma vez só
			if ( ! is_array( $cod ) || $cod['client_id'] !== $client ) {
				return self::erro( 'invalid_grant', 'Código inválido ou já usado.' );
			}
			$uri = (string) $req->get_param( 'redirect_uri' );
			if ( '' !== $uri && $uri !== $cod['redirect_uri'] ) {
				return self::erro( 'invalid_grant', 'Endereço de retorno diferente.' );
			}
			$verif = (string) $req->get_param( 'code_verifier' );
			$calc  = rtrim( strtr( base64_encode( hash( 'sha256', $verif, true ) ), '+/', '-_' ), '=' );
			if ( '' === $verif || ! hash_equals( $cod['code_challenge'], $calc ) ) {
				return self::erro( 'invalid_grant', 'PKCE não confere.' );
			}
			$c = self::cliente( $client );
			$wpdb->insert( $t, array(
				'carteira_id' => (int) $cod['carteira_id'],
				'user_id'     => (int) $cod['user_id'],
				'client_id'   => $client,
				'nome'        => mb_substr( (string) ( $cod['nome'] ?? ( $c['nome'] ?? 'Assistente' ) ), 0, 80 ),
				'funcoes'     => (string) ( $cod['funcoes'] ?? 'ver' ),
				'criado_em'   => Carteiraok_Util::agora(),
			) );
			return self::emitir( (int) $wpdb->insert_id );
		}
		if ( 'refresh_token' === $tipo ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE renovacao_hash = %s AND client_id = %s", self::hash( (string) $req->get_param( 'refresh_token' ) ), $client ) ); // phpcs:ignore
			if ( ! $row || strtotime( $row->renovacao_expira ) < strtotime( Carteiraok_Util::agora() ) ) {
				return self::erro( 'invalid_grant', 'Conexão expirada ou desligada. Conecte de novo.' );
			}
			return self::emitir( (int) $row->id );
		}
		return self::erro( 'unsupported_grant_type', 'Tipo de pedido não aceito.' );
	}

	/** Gera token de acesso e de renovação novos para a conexão (os anteriores deixam de valer). */
	private static function emitir( $id ) {
		global $wpdb;
		$acesso = 'coka_' . wp_generate_password( 40, false, false );
		$renova = 'cokr_' . wp_generate_password( 40, false, false );
		$agora  = strtotime( Carteiraok_Util::agora() );
		$wpdb->update( Carteiraok_DB::tabela( 'conectores' ), array(
			'acesso_hash'      => self::hash( $acesso ),
			'acesso_expira'    => gmdate( 'Y-m-d H:i:s', $agora + self::VIDA_ACESSO ),
			'renovacao_hash'   => self::hash( $renova ),
			'renovacao_expira' => gmdate( 'Y-m-d H:i:s', $agora + self::VIDA_RENOVA ),
		), array( 'id' => (int) $id ) );
		$r = new WP_REST_Response( array(
			'access_token'  => $acesso,
			'token_type'    => 'Bearer',
			'expires_in'    => self::VIDA_ACESSO,
			'refresh_token' => $renova,
			'scope'         => self::ESCOPO,
		), 200 );
		$r->header( 'Cache-Control', 'no-store' );
		$r->header( 'Pragma', 'no-cache' );
		return $r;
	}

	public static function rota_revogar( WP_REST_Request $req ) {
		global $wpdb;
		$h = self::hash( (string) $req->get_param( 'token' ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Carteiraok_DB::tabela( 'conectores' ) . ' WHERE acesso_hash = %s OR renovacao_hash = %s', $h, $h ) ); // phpcs:ignore
		return new WP_REST_Response( null, 200 );
	}

	/** Conexão dona do token de acesso: objeto com user_id e carteira_id, ou null. */
	public static function conexao( $token ) {
		global $wpdb;
		if ( ! preg_match( '/^cok[am]_[A-Za-z0-9]{40}$/', (string) $token ) ) {
			return null;
		}
		$t   = Carteiraok_DB::tabela( 'conectores' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE acesso_hash = %s", self::hash( $token ) ) ); // phpcs:ignore
		if ( ! $row || strtotime( $row->acesso_expira ) < strtotime( Carteiraok_Util::agora() ) ) {
			return null;
		}
		if ( Carteiraok_Carteira::da_pessoa( (int) $row->user_id ) !== (int) $row->carteira_id ) {
			return null; // saiu da carteira
		}
		if ( ! self::pessoa_ligou( (int) $row->user_id ) ) {
			return null; // desligou todos os assistentes
		}
		$novo = array( 'usado_em' => Carteiraok_Util::agora() );
		if ( 'chave' === $row->client_id ) {
			$novo['acesso_expira'] = self::validade_chave(); // cada uso renova; parada 180 dias, deixa de valer
		}
		$wpdb->update( $t, $novo, array( 'id' => (int) $row->id ) );
		return $row;
	}

	/** Conexões da pessoa (para Minha conta). */
	public static function da_pessoa( $user_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, client_id, nome, funcoes, acesso_expira, renovacao_expira, criado_em, usado_em FROM ' . Carteiraok_DB::tabela( 'conectores' ) . ' WHERE user_id = %d ORDER BY criado_em DESC', $user_id ) ); // phpcs:ignore
	}

	private static function validade_chave() {
		return gmdate( 'Y-m-d H:i:s', strtotime( Carteiraok_Util::agora() ) + self::CHAVE_PARADA * DAY_IN_SECONDS );
	}

	/** Cria uma chave para assistente que não faz o login. Devolve a chave (aparece uma vez; guardamos só o hash) ou WP_Error. */
	public static function criar_chave( $cid, $uid, $nome, array $funcoes ) {
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'conectores' );
		if ( ! $funcoes ) {
			return new WP_Error( 'funcoes', 'Marque pelo menos uma função para a chave.' );
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE user_id = %d AND client_id = 'chave'", $uid ) ) >= self::MAX_CHAVES ) { // phpcs:ignore
			return new WP_Error( 'muitas', 'Você já tem ' . self::MAX_CHAVES . ' chaves. Desligue uma para criar outra.' );
		}
		$nome  = trim( mb_substr( sanitize_text_field( (string) $nome ), 0, 40 ) );
		$chave = 'cokm_' . wp_generate_password( 40, false, false );
		$ok    = $wpdb->insert( $t, array(
			'carteira_id'   => (int) $cid,
			'user_id'       => (int) $uid,
			'client_id'     => 'chave',
			'nome'          => '' !== $nome ? $nome : 'Assistente',
			'funcoes'       => implode( ',', $funcoes ),
			'acesso_hash'   => self::hash( $chave ),
			'acesso_expira' => self::validade_chave(),
			'criado_em'     => Carteiraok_Util::agora(),
		) );
		if ( ! $ok ) {
			return new WP_Error( 'banco', 'Não foi possível criar a chave agora.' );
		}
		Carteiraok_Log::info( 'Conector: chave de assistente criada pelo usuário ' . (int) $uid . '.' );
		return $chave;
	}

	/** Muda o que uma conexão da pessoa pode fazer. */
	public static function mudar_funcoes( $user_id, $id, array $funcoes ) {
		global $wpdb;
		$wpdb->update( Carteiraok_DB::tabela( 'conectores' ), array( 'funcoes' => implode( ',', $funcoes ) ), array( 'id' => (int) $id, 'user_id' => (int) $user_id ) );
	}

	public static function desligar( $user_id, $id = 0 ) {
		global $wpdb;
		$onde = array( 'user_id' => (int) $user_id );
		if ( $id ) {
			$onde['id'] = (int) $id;
		}
		$wpdb->delete( Carteiraok_DB::tabela( 'conectores' ), $onde );
	}
}
