<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Entrar e criar conta (shortcode [carteiraok_entrar]), com convite da segunda pessoa.
 *
 * - Conta nova cria a carteira com os grupos padrão. Quem chega por um convite entra na carteira de quem convidou.
 * - Proteções: nonce, campo-isca contra robôs, limite de tentativas por IP, senha com no mínimo 8 caracteres.
 * - Clientes não veem a barra nem o painel do WordPress.
 * - Em caso de erro, o que foi digitado volta por um código temporário (nada pessoal na URL).
 */
class Carteiraok_Conta {

	const CONVITE_DIAS = 7;

	public static function iniciar() {
		add_shortcode( 'carteiraok_entrar', array( __CLASS__, 'shortcode' ) );
		add_action( 'admin_post_nopriv_carteiraok_entrar', array( __CLASS__, 'acao_entrar' ) );
		add_action( 'admin_post_carteiraok_entrar', array( __CLASS__, 'acao_entrar' ) );
		add_action( 'admin_post_nopriv_carteiraok_cadastrar', array( __CLASS__, 'acao_cadastrar' ) );
		add_action( 'admin_post_carteiraok_cadastrar', array( __CLASS__, 'acao_cadastrar' ) );
		add_filter( 'login_redirect', array( __CLASS__, 'depois_do_login' ), 10, 3 );
		add_filter( 'show_admin_bar', array( __CLASS__, 'barra' ) );
		add_action( 'admin_init', array( __CLASS__, 'fora_do_wp_admin' ) );
	}

	public static function url( $args = array() ) {
		$id  = (int) Carteiraok_Util::config( 'pagina_entrar_id' );
		$url = $id ? get_permalink( $id ) : wp_login_url();
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/** Só cliente (sem permissão de editar o site). */
	private static function so_cliente( $user ) {
		return $user instanceof WP_User && $user->has_cap( 'carteiraok_acessar' ) && ! $user->has_cap( 'edit_posts' );
	}

	public static function depois_do_login( $para, $pedido, $user ) {
		return self::so_cliente( $user ) ? Carteiraok_Painel::url() : $para;
	}

	public static function barra( $mostrar ) {
		return self::so_cliente( wp_get_current_user() ) ? false : $mostrar;
	}

	public static function fora_do_wp_admin() {
		if ( wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$arquivo = basename( (string) ( $_SERVER['SCRIPT_NAME'] ?? '' ) );
		if ( in_array( $arquivo, array( 'admin-post.php', 'admin-ajax.php', 'async-upload.php' ), true ) ) {
			return;
		}
		if ( self::so_cliente( wp_get_current_user() ) ) {
			wp_safe_redirect( Carteiraok_Painel::url() );
			exit;
		}
	}

	/* ---------------- Convite da segunda pessoa ---------------- */

	/** Cria (ou renova) o convite da carteira e devolve o link. */
	public static function gerar_convite( $carteira_id ) {
		$codigo = strtolower( wp_generate_password( 20, false, false ) );
		set_transient( 'carteiraok_convite_' . $codigo, (int) $carteira_id, self::CONVITE_DIAS * DAY_IN_SECONDS );
		$antigo = get_option( 'carteiraok_convite_de_' . (int) $carteira_id );
		if ( $antigo ) {
			delete_transient( 'carteiraok_convite_' . $antigo );
		}
		update_option( 'carteiraok_convite_de_' . (int) $carteira_id, $codigo, false );
		return self::url( array( 'aba' => 'criar', 'convite' => $codigo ) );
	}

	/** Carteira do convite, ou 0 se o código não vale mais. */
	public static function carteira_do_convite( $codigo ) {
		$codigo = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $codigo ) );
		return '' === $codigo ? 0 : (int) get_transient( 'carteiraok_convite_' . $codigo );
	}

	private static function usar_convite( $codigo, $carteira_id ) {
		$codigo = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $codigo ) );
		delete_transient( 'carteiraok_convite_' . $codigo );
		delete_option( 'carteiraok_convite_de_' . (int) $carteira_id );
		delete_transient( 'carteiraok_link_' . (int) $carteira_id );
	}

	/* ---------------- Termos de Uso e Política de Privacidade ---------------- */

	public static function paginas_legais() {
		$t = (int) Carteiraok_Util::config( 'pagina_termos_id' );
		$p = (int) Carteiraok_Util::config( 'pagina_privacidade_id' );
		if ( ! $t || ! $p || 'publish' !== get_post_status( $t ) || 'publish' !== get_post_status( $p ) ) {
			return null;
		}
		return array( get_permalink( $t ), get_permalink( $p ) );
	}

	/* ---------------- Limite de tentativas e ida e volta ---------------- */

	private static function ip() {
		return preg_replace( '/[^0-9a-fA-F:.]/', '', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
	}

	private static function excedeu( $acao, $max, $segundos ) {
		$chave = 'carteiraok_tent_' . $acao . '_' . md5( self::ip() );
		$n     = (int) get_transient( $chave );
		if ( $n >= $max ) {
			return true;
		}
		set_transient( $chave, $n + 1, $segundos );
		return false;
	}

	private static function voltar( $aba, $erro, array $dados = array(), $convite = '' ) {
		$f = strtolower( wp_generate_password( 12, false, false ) );
		set_transient( 'carteiraok_form_' . $f, array( 'erro' => $erro, 'dados' => $dados ), 10 * MINUTE_IN_SECONDS );
		$args = array( 'aba' => $aba, 'f' => $f );
		if ( '' !== $convite ) {
			$args['convite'] = $convite;
		}
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/* ---------------- Ações ---------------- */

	public static function acao_entrar() {
		check_admin_referer( 'carteiraok_entrar' );
		$p     = wp_unslash( $_POST );
		$email = sanitize_text_field( $p['email'] ?? '' );
		if ( ! empty( $p['site'] ) ) {
			self::voltar( 'entrar', 'Não foi possível entrar.' );
		}
		if ( self::excedeu( 'login', 10, 15 * MINUTE_IN_SECONDS ) ) {
			self::voltar( 'entrar', 'Muitas tentativas. Espere 15 minutos ou use "Esqueci a senha".', array( 'email' => $email ) );
		}
		$user = wp_signon( array(
			'user_login'    => $email,
			'user_password' => (string) ( $p['senha'] ?? '' ),
			'remember'      => ! empty( $p['lembrar'] ),
		), is_ssl() );
		if ( is_wp_error( $user ) ) {
			self::voltar( 'entrar', 'E-mail ou senha não conferem.', array( 'email' => $email, 'pedido' => preg_replace( '/[^a-z0-9]/', '', (string) ( $p['pedido'] ?? '' ) ) ) );
		}
		// Veio do "Conectar" do Claude: volta para a tela Permitir.
		$ped = preg_replace( '/[^a-z0-9]/', '', (string) ( $p['pedido'] ?? '' ) );
		if ( $ped && get_transient( 'carteiraok_oauth_pedido_' . $ped ) ) {
			wp_safe_redirect( Carteiraok_OAuth::url_autorizar( array( 'pedido' => $ped ) ) );
			exit;
		}
		wp_safe_redirect( Carteiraok_Painel::url() );
		exit;
	}

	public static function acao_cadastrar() {
		check_admin_referer( 'carteiraok_cadastrar' );
		$p       = wp_unslash( $_POST );
		$nome    = sanitize_text_field( $p['nome'] ?? '' );
		$email   = sanitize_email( $p['email'] ?? '' );
		$fone    = Carteiraok_Util::apenas_digitos( $p['whatsapp'] ?? '' );
		$senha   = (string) ( $p['senha'] ?? '' );
		$convite = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $p['convite'] ?? '' ) ) );
		$dados   = array( 'nome' => $nome, 'email' => $email, 'whatsapp' => $fone );

		if ( ! empty( $p['site'] ) ) {
			self::voltar( 'criar', 'Não foi possível criar a conta.' );
		}
		if ( self::excedeu( 'cadastro', 5, HOUR_IN_SECONDS ) ) {
			self::voltar( 'criar', 'Muitos cadastros feitos deste endereço. Tente de novo em 1 hora.', $dados, $convite );
		}
		$carteira_convite = '' !== $convite ? self::carteira_do_convite( $convite ) : 0;
		if ( '' !== $convite && ! $carteira_convite ) {
			self::voltar( 'criar', 'Este convite venceu ou já foi usado. Peça um novo a quem convidou.', $dados );
		}
		if ( $carteira_convite && Carteiraok_Carteira::total_membros( $carteira_convite ) >= (int) Carteiraok_Util::config( 'max_membros' ) ) {
			self::voltar( 'criar', 'Esta carteira já tem o número máximo de pessoas.', $dados );
		}
		if ( mb_strlen( $nome ) < 3 ) {
			self::voltar( 'criar', 'Informe o seu nome.', $dados, $convite );
		}
		if ( ! is_email( $email ) ) {
			self::voltar( 'criar', 'Informe um e-mail válido.', $dados, $convite );
		}
		if ( email_exists( $email ) || username_exists( $email ) ) {
			self::voltar( 'entrar', 'Já existe uma conta com este e-mail. Entre com a sua senha ou use "Esqueci a senha".', array( 'email' => $email ) );
		}
		if ( strlen( $fone ) < 10 || strlen( $fone ) > 13 ) {
			self::voltar( 'criar', 'Informe o WhatsApp com DDD. É por ele que você vai mandar as notas e faturas.', $dados, $convite );
		}
		if ( Carteiraok_Carteira::membro_por_whatsapp( $fone ) ) {
			self::voltar( 'criar', 'Este WhatsApp já está ligado a outra conta.', $dados, $convite );
		}
		if ( strlen( $senha ) < 8 ) {
			self::voltar( 'criar', 'A senha precisa ter pelo menos 8 caracteres.', $dados, $convite );
		}
		if ( $senha !== (string) ( $p['senha2'] ?? '' ) ) {
			self::voltar( 'criar', 'As duas senhas não são iguais.', $dados, $convite );
		}
		if ( self::paginas_legais() && empty( $p['aceite'] ) ) {
			self::voltar( 'criar', 'Para criar a conta, é preciso aceitar os Termos de Uso e a Política de Privacidade.', $dados, $convite );
		}

		$partes = preg_split( '/\s+/', $nome, 2 );
		$uid    = wp_insert_user( array(
			'user_login'   => $email,
			'user_email'   => $email,
			'user_pass'    => $senha,
			'display_name' => $nome,
			'first_name'   => $partes[0],
			'last_name'    => $partes[1] ?? '',
			'role'         => 'carteiraok_cliente',
		) );
		if ( is_wp_error( $uid ) ) {
			Carteiraok_Log::erro( 'Cadastro: não consegui criar a conta (' . $uid->get_error_code() . ').' );
			self::voltar( 'criar', 'Não foi possível criar a conta agora. Tente de novo em alguns minutos.', $dados, $convite );
		}
		update_user_meta( $uid, 'carteiraok_cadastro', Carteiraok_Util::agora() );
		if ( self::paginas_legais() ) {
			$t = get_post( (int) Carteiraok_Util::config( 'pagina_termos_id' ) );
			$q = get_post( (int) Carteiraok_Util::config( 'pagina_privacidade_id' ) );
			update_user_meta( $uid, 'carteiraok_aceite', array(
				'em'          => Carteiraok_Util::agora(),
				'termos'      => $t ? $t->post_modified : '',
				'privacidade' => $q ? $q->post_modified : '',
			) );
		}

		if ( $carteira_convite ) {
			$ok = Carteiraok_Carteira::adicionar_membro( $carteira_convite, $uid, $fone );
			if ( is_wp_error( $ok ) ) {
				Carteiraok_Log::erro( 'Convite: ' . $ok->get_error_message() );
			} else {
				self::usar_convite( $convite, $carteira_convite );
				// Se o dono já cadastrou a pessoa em "De quem é" (mesmo nome ou primeiro nome), usa esse; senão cria.
				$tit = Carteiraok_Rapido::titular_da_pessoa( $carteira_convite, $uid );
				if ( ! $tit ) {
					$tit = Carteiraok_Carteira::criar_titular( $carteira_convite, $nome, 'pessoa' );
				}
				Carteiraok_Rapido::ligar_titular( $carteira_convite, $uid, $tit );
				Carteiraok_Log::info( 'Usuário ' . $uid . ' entrou na carteira ' . $carteira_convite . ' por convite.' );
			}
		} else {
			$cid = Carteiraok_Carteira::criar( $uid );
			Carteiraok_Carteira::definir_whatsapp( $cid, $uid, $fone );
		}

		wp_set_current_user( $uid );
		wp_set_auth_cookie( $uid, true, is_ssl() );
		Carteiraok_Log::info( 'Conta nova criada pelo site: usuário ' . $uid . '.' );
		wp_mail(
			$email,
			'Bem-vindo ao Carteiraok',
			"Olá, {$nome}.\n\nSua conta no Carteiraok foi criada.\n\nPara entrar: " . self::url() . "\n\nBom controle!"
		);
		wp_safe_redirect( Carteiraok_Painel::url( array( 'bemvindo' => 1 ) ) );
		exit;
	}

	/* ---------------- Tela ---------------- */

	public static function shortcode() {
		nocache_headers();
		wp_enqueue_style( 'carteiraok' );
		$g = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification

		if ( is_user_logged_in() ) {
			$u = wp_get_current_user();
			return '<div class="cok cok-conta"><div class="cok-caixa"><p>Você já está conectado como <strong>' . esc_html( $u->display_name ) . '</strong>.</p><p><a class="cok-botao" href="' . esc_url( Carteiraok_Painel::url() ) . '">Ir para a minha carteira</a> <a class="cok-botao cok-claro" href="' . esc_url( wp_logout_url( self::url() ) ) . '">Sair</a></p></div></div>';
		}

		$aba     = isset( $g['aba'] ) && 'criar' === $g['aba'] ? 'criar' : 'entrar';
		$convite = isset( $g['convite'] ) ? preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $g['convite'] ) ) : '';
		$form    = array( 'erro' => '', 'dados' => array() );
		if ( ! empty( $g['f'] ) ) {
			$chave = 'carteiraok_form_' . preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $g['f'] ) );
			$salvo = get_transient( $chave );
			if ( is_array( $salvo ) ) {
				$form = $salvo + $form;
				delete_transient( $chave );
			}
		}
		$d    = $form['dados'];
		$v    = function ( $k ) use ( $d ) {
			return esc_attr( $d[ $k ] ?? '' );
		};
		$isca = '<p class="cok-isca" aria-hidden="true"><label>Site <input type="text" name="site" tabindex="-1" autocomplete="off"></label></p>';
		$quem_convidou = '';
		if ( $convite && ( $cid = self::carteira_do_convite( $convite ) ) ) {
			$quem_convidou = Carteiraok_Carteira::nome_do_dono( $cid );
		}

		ob_start();
		?>
		<div class="cok cok-conta">
			<p class="cok-conta-logo"><a href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php echo Carteiraok_Tela::logo( 40 ); // phpcs:ignore ?></a></p>
			<nav class="cok-abas">
				<a class="<?php echo 'entrar' === $aba ? 'ativa' : ''; ?>" href="<?php echo esc_url( self::url( array( 'aba' => 'entrar' ) ) ); ?>">Entrar</a>
				<a class="<?php echo 'criar' === $aba ? 'ativa' : ''; ?>" href="<?php echo esc_url( self::url( array( 'aba' => 'criar' ) ) ); ?>">Criar conta</a>
			</nav>
			<?php if ( $form['erro'] ) : ?><div class="cok-caixa cok-erro"><p><?php echo esc_html( $form['erro'] ); ?></p></div><?php endif; ?>

			<?php if ( 'entrar' === $aba ) : ?>
				<form class="cok-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="carteiraok_entrar">
					<?php wp_nonce_field( 'carteiraok_entrar' ); ?>
					<?php $ped = preg_replace( '/[^a-z0-9]/', '', (string) ( $g['pedido'] ?? ( $d['pedido'] ?? '' ) ) ); if ( $ped ) : ?><input type="hidden" name="pedido" value="<?php echo esc_attr( $ped ); ?>"><p class="cok-nota">Entre para ligar o assistente à sua Carteira OK.</p><?php endif; ?>
					<label>E-mail <input type="email" name="email" value="<?php echo $v( 'email' ); // phpcs:ignore ?>" required autocomplete="username"></label>
					<label>Senha <input type="password" name="senha" required autocomplete="current-password"></label>
					<label class="cok-check"><input type="checkbox" name="lembrar" value="1" checked> Manter conectado neste aparelho</label>
					<?php echo $isca; // phpcs:ignore ?>
					<p><button class="cok-botao">Entrar</button> &nbsp; <a href="<?php echo esc_url( wp_lostpassword_url( self::url() ) ); ?>">Esqueci a senha</a></p>
				</form>
			<?php else : ?>
				<?php if ( $quem_convidou ) : ?>
					<div class="cok-caixa cok-ok"><p><strong><?php echo esc_html( $quem_convidou ); ?></strong> convidou você para dividir a carteira. Crie sua conta para lançar junto.</p></div>
				<?php endif; ?>
				<form class="cok-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="carteiraok_cadastrar">
					<input type="hidden" name="convite" value="<?php echo esc_attr( $convite ); ?>">
					<?php wp_nonce_field( 'carteiraok_cadastrar' ); ?>
					<label>Seu nome <input type="text" name="nome" value="<?php echo $v( 'nome' ); // phpcs:ignore ?>" required autocomplete="name"></label>
					<label>E-mail <input type="email" name="email" value="<?php echo $v( 'email' ); // phpcs:ignore ?>" required autocomplete="email"></label>
					<label>WhatsApp com DDD <input type="text" name="whatsapp" value="<?php echo $v( 'whatsapp' ); // phpcs:ignore ?>" required inputmode="tel" autocomplete="tel" placeholder="(71) 99999-9999"></label>
					<label>Senha (mínimo 8 caracteres) <input type="password" name="senha" required minlength="8" autocomplete="new-password"></label>
					<label>Repita a senha <input type="password" name="senha2" required minlength="8" autocomplete="new-password"></label>
					<?php $l = self::paginas_legais(); if ( $l ) : ?>
						<label class="cok-check"><input type="checkbox" name="aceite" value="1" required> <span>Li e aceito os <a href="<?php echo esc_url( $l[0] ); ?>" target="_blank" rel="noopener">Termos de Uso</a> e a <a href="<?php echo esc_url( $l[1] ); ?>" target="_blank" rel="noopener">Política de Privacidade</a>.</span></label>
					<?php endif; ?>
					<?php echo $isca; // phpcs:ignore ?>
					<p><button class="cok-botao">Criar minha conta</button></p>
					<p class="cok-nota">Guardamos só o necessário: do cartão, apenas os 4 últimos números. Nunca pedimos senha de banco.</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
