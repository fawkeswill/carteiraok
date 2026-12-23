<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Tela do administrador: Configurações (chave da IA, limites) e situação (uso da IA, registro de eventos).
 */
class Carteiraok_Admin {

	public static function iniciar() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_carteiraok_config', array( __CLASS__, 'salvar' ) );
	}

	public static function menu() {
		add_menu_page( 'Carteiraok', 'Carteiraok', 'manage_options', 'carteiraok', array( __CLASS__, 'tela' ), 'dashicons-money-alt', 3 );
	}

	public static function salvar() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Sem permissão.' );
		}
		check_admin_referer( 'carteiraok_config' );
		$p     = wp_unslash( $_POST );
		$novos = array(
			'ia_leituras_dia' => max( 0, (int) ( $p['ia_leituras_dia'] ?? 30 ) ),
			'ia_frases_dia'   => max( 0, (int) ( $p['ia_frases_dia'] ?? 200 ) ),
			'max_membros'     => max( 1, min( 10, (int) ( $p['max_membros'] ?? 2 ) ) ),
		);
		// Chave: só troca se o campo veio preenchido (a tela nunca mostra a chave salva).
		$chave = trim( (string) ( $p['gemini_chave'] ?? '' ) );
		if ( '' !== $chave ) {
			$novos['gemini_chave']       = sanitize_text_field( $chave );
			$novos['gemini_modelo_pdf']  = '';
			$novos['gemini_modelo_leve'] = '';
		}
		// WhatsApp: segredos só trocam quando o campo vem preenchido.
		foreach ( array( 'whatsapp_token', 'whatsapp_app_secret' ) as $k ) {
			$v = trim( (string) ( $p[ $k ] ?? '' ) );
			if ( '' !== $v ) {
				$novos[ $k ] = sanitize_text_field( $v );
			}
		}
		$novos['whatsapp_phone_id'] = preg_replace( '/\D/', '', (string) ( $p['whatsapp_phone_id'] ?? '' ) );
		$novos['whatsapp_ligado']   = ! empty( $p['whatsapp_ligado'] ) ? 1 : 0;
		$novos['avisos_ligados']    = ! empty( $p['avisos_ligados'] ) ? 1 : 0;
		$novos['captura_ligada']    = ! empty( $p['captura_ligada'] ) ? 1 : 0;
		$novos['mcp_ligado']        = ! empty( $p['mcp_ligado'] ) ? 1 : 0;
		$novos['local_permitido']   = ! empty( $p['local_permitido'] ) ? 1 : 0;
		$novos['whatsapp_modelo_agenda'] = preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) ( $p['whatsapp_modelo_agenda'] ?? '' ) ) );
		$novos['whatsapp_modelo_idioma'] = preg_replace( '/[^A-Za-z_]/', '', (string) ( $p['whatsapp_modelo_idioma'] ?? 'pt_BR' ) );
		foreach ( array( 'pagina_termos_id', 'pagina_privacidade_id' ) as $k ) {
			$novos[ $k ] = max( 0, (int) ( $p[ $k ] ?? 0 ) );
		}
		Carteiraok_Util::salvar_config( $novos );
		$msg = 'salvo';
		if ( ! empty( $p['testar_whatsapp'] ) ) {
			$t = Carteiraok_WhatsApp::testar();
			set_transient( 'carteiraok_teste_wa', $t, 5 * MINUTE_IN_SECONDS );
		}
		if ( ! empty( $p['detectar'] ) || '' !== $chave ) {
			$r   = Carteiraok_IA::detectar_modelos();
			$msg = is_wp_error( $r ) ? 'erro_ia' : 'ia_ok';
			if ( is_wp_error( $r ) ) {
				Carteiraok_Log::erro( 'IA: não consegui listar os modelos (' . mb_substr( $r->get_error_message(), 0, 150 ) . ').' );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=carteiraok&msg=' . $msg ) );
		exit;
	}

	public static function tela() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c   = Carteiraok_Util::config();
		$msg = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$msgs = array(
			'salvo'   => array( 'success', 'Configurações salvas.' ),
			'ia_ok'   => array( 'success', 'IA conectada. Modelos escolhidos: ' . $c['gemini_modelo_pdf'] . ' (leitura) e ' . $c['gemini_modelo_leve'] . ' (leve).' ),
			'erro_ia' => array( 'error', 'Não consegui falar com o Gemini com essa chave. Veja o registro abaixo.' ),
		);
		$uso = Carteiraok_IA::uso_periodo( 30 );
		global $wpdb;
		$n_carteiras = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'carteiras' ) ); // phpcs:ignore
		$n_lanc      = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) ); // phpcs:ignore
		?>
		<div class="wrap">
			<h1>Carteiraok <small style="font-size:13px;color:#666">versão <?php echo esc_html( CARTEIRAOK_VERSION ); ?></small></h1>
			<?php if ( isset( $msgs[ $msg ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $msgs[ $msg ][0] ); ?>"><p><?php echo esc_html( $msgs[ $msg ][1] ); ?></p></div>
			<?php endif; ?>

			<p><strong><?php echo (int) $n_carteiras; ?></strong> carteiras · <strong><?php echo (int) $n_lanc; ?></strong> lançamentos ·
				IA nos últimos 30 dias: <strong><?php echo (int) $uso->chamadas; ?></strong> leituras, <?php echo esc_html( number_format( (int) $uso->entrada, 0, ',', '.' ) ); ?> tokens lidos, <?php echo esc_html( number_format( (int) $uso->saida, 0, ',', '.' ) ); ?> escritos<?php echo $uso->chamadas ? ', ' . esc_html( number_format( (float) $uso->media_seg, 1, ',', '' ) ) . ' s em média' : ''; ?>.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="carteiraok_config">
				<?php wp_nonce_field( 'carteiraok_config' ); ?>
				<h2>Inteligência artificial (Google Gemini)</h2>
				<table class="form-table">
					<tr><th>Chave da API</th><td>
						<input type="password" name="gemini_chave" class="regular-text" autocomplete="off" placeholder="<?php echo $c['gemini_chave'] ? esc_attr( 'salva (termina em ' . substr( $c['gemini_chave'], -4 ) . ') — cole outra para trocar' ) : 'cole a chave do Google AI Studio'; ?>">
						<p class="description">Fica só no banco de dados. A tela nunca mostra a chave inteira.</p>
					</td></tr>
					<tr><th>Modelos</th><td>
						<?php echo $c['gemini_modelo_pdf'] ? esc_html( $c['gemini_modelo_pdf'] . ' (leitura) · ' . $c['gemini_modelo_leve'] . ' (leve)' ) : '<em>ainda não detectados</em>'; ?>
						<label style="margin-left:1em"><input type="checkbox" name="detectar" value="1"> detectar de novo ao salvar</label>
					</td></tr>
					<tr><th>Leituras de arquivo por carteira por dia</th><td><input type="number" name="ia_leituras_dia" min="0" value="<?php echo (int) $c['ia_leituras_dia']; ?>" class="small-text"> <span class="description">fatura, nota, extrato (IA forte). 0 = sem limite</span></td></tr>
					<tr><th>Frases e áudios por carteira por dia</th><td><input type="number" name="ia_frases_dia" min="0" value="<?php echo (int) $c['ia_frases_dia']; ?>" class="small-text"> <span class="description">lançamentos pelo WhatsApp (IA leve). 0 = sem limite</span></td></tr>
				</table>
				<h2>WhatsApp (Cloud API da Meta)</h2>
				<?php $twa = get_transient( 'carteiraok_teste_wa' ); if ( $twa ) : delete_transient( 'carteiraok_teste_wa' ); ?>
					<div class="notice notice-<?php echo $twa['ok'] ? 'success' : 'error'; ?> inline"><p><?php echo esc_html( $twa['mensagem'] ); ?></p></div>
				<?php endif; ?>
				<table class="form-table">
					<tr><th>Robô ligado</th><td><label><input type="checkbox" name="whatsapp_ligado" value="1" <?php checked( (int) $c['whatsapp_ligado'], 1 ); ?>> responder as mensagens que chegam</label>
						<p class="description">Situação: <?php echo Carteiraok_WhatsApp::ligado() ? '<strong style="color:#12805c">ligado</strong>' : '<strong>desligado</strong> (precisa de token, ID do número, chave secreta e a caixa marcada)'; ?></p></td></tr>
					<tr><th>Token permanente</th><td><input type="password" name="whatsapp_token" class="regular-text" autocomplete="off" placeholder="<?php echo $c['whatsapp_token'] ? 'salvo — cole outro para trocar' : 'token do usuário do sistema'; ?>"></td></tr>
					<tr><th>ID do número</th><td><input type="text" name="whatsapp_phone_id" class="regular-text" value="<?php echo esc_attr( $c['whatsapp_phone_id'] ); ?>"></td></tr>
					<tr><th>Chave secreta do app</th><td><input type="password" name="whatsapp_app_secret" class="regular-text" autocomplete="off" placeholder="<?php echo $c['whatsapp_app_secret'] ? 'salva — cole outra para trocar' : 'App secret (confere a assinatura dos avisos)'; ?>"></td></tr>
					<tr><th>Webhook</th><td><code><?php echo esc_html( Carteiraok_WhatsApp::url_webhook() ); ?></code><br>Código de verificação: <code><?php echo esc_html( Carteiraok_WhatsApp::codigo_verificacao() ); ?></code><br><span class="description">Campo a assinar: <code>messages</code>.</span></td></tr>
					<tr><th></th><td><label><input type="checkbox" name="testar_whatsapp" value="1"> testar a conexão ao salvar</label></td></tr>
				</table>
				<h2>Conector dos assistentes de IA</h2>
				<table class="form-table">
					<tr><th>Conector ligado</th><td><label><input type="checkbox" name="mcp_ligado" value="1" <?php checked( (int) $c['mcp_ligado'], 1 ); ?>> deixar cada pessoa ligar um assistente (Claude, ChatGPT, Muse...) à própria carteira</label>
						<p class="description">Endereço do conector: <code><?php echo esc_html( Carteiraok_MCP::url() ); ?></code>. Desligado, o endereço e o login recusam tudo; as conexões ficam guardadas.</p></td></tr>
				</table>
				<h2>Localização</h2>
				<table class="form-table">
					<tr><th>Módulo permitido</th><td><label><input type="checkbox" name="local_permitido" value="1" <?php checked( (int) $c['local_permitido'], 1 ); ?>> deixar cada pessoa ligar a localização (OwnTracks) em Minha conta</label>
						<p class="description">Cada pessoa liga a sua (vem desligada). Endereço do OwnTracks: <code><?php echo esc_html( Carteiraok_Localizacao::url() ); ?></code>. Desligado aqui, o endereço não grava nada e as ferramentas de localização somem dos assistentes; o histórico fica guardado.</p></td></tr>
				</table>
				<h2>Compras do celular</h2>
				<table class="form-table">
					<tr><th>Captura ligada</th><td><label><input type="checkbox" name="captura_ligada" value="1" <?php checked( (int) $c['captura_ligada'], 1 ); ?>> aceitar avisos de compra e Pix vindos do celular (Atalhos do iPhone, MacroDroid)</label>
						<p class="description">Cada pessoa cria a própria chave em Minha conta. Endereço: <code><?php echo esc_html( Carteiraok_Captura::url() ); ?></code>. Desligado, o endereço recusa tudo e o resto do Carteiraok segue igual.</p></td></tr>
				</table>
				<h2>Aviso do dia</h2>
				<table class="form-table">
					<tr><th>Avisos ligados</th><td><label><input type="checkbox" name="avisos_ligados" value="1" <?php checked( (int) $c['avisos_ligados'], 1 ); ?>> mandar, uma vez por dia e só quando há algo, o que vence hoje e amanhã e as faturas</label>
						<p class="description">Vai pelo WhatsApp (quando o robô está ligado) ou por e-mail. Cada pessoa escolhe canal e horário em Pessoas. Próxima verificação: <?php $prox = wp_next_scheduled( Carteiraok_Avisos::GANCHO ); echo $prox ? esc_html( wp_date( 'd/m H:i', $prox ) ) : '—'; ?>.</p></td></tr>
					<tr><th>Modelo na Meta</th><td><input type="text" name="whatsapp_modelo_agenda" class="regular-text" value="<?php echo esc_attr( $c['whatsapp_modelo_agenda'] ); ?>"> idioma <input type="text" name="whatsapp_modelo_idioma" class="small-text" value="<?php echo esc_attr( $c['whatsapp_modelo_idioma'] ); ?>">
						<p class="description">Usado quando a pessoa não falou com o robô nas últimas 24 h (custa ~R$ 0,04). Categoria Utilidade, corpo com {{1}} = primeiro nome e {{2}} = resumo do dia, e um botão de resposta rápida "Ver meu dia". Texto sugerido no LEIA-ME.</p></td></tr>
				</table>
				<h2>Contas</h2>
				<table class="form-table">
					<tr><th>Pessoas por carteira</th><td><input type="number" name="max_membros" min="1" max="10" value="<?php echo (int) $c['max_membros']; ?>" class="small-text"></td></tr>
					<tr><th>Página dos Termos de Uso</th><td><?php wp_dropdown_pages( array( 'name' => 'pagina_termos_id', 'selected' => (int) $c['pagina_termos_id'], 'show_option_none' => '— nenhuma —', 'option_none_value' => 0 ) ); ?></td></tr>
					<tr><th>Página da Política de Privacidade</th><td><?php wp_dropdown_pages( array( 'name' => 'pagina_privacidade_id', 'selected' => (int) $c['pagina_privacidade_id'], 'show_option_none' => '— nenhuma —', 'option_none_value' => 0 ) ); ?>
						<p class="description">Com as duas páginas publicadas, o cadastro passa a pedir o aceite.</p></td></tr>
				</table>
				<?php submit_button( 'Salvar' ); ?>
			</form>

			<h2>Registro de eventos</h2>
			<table class="widefat striped"><thead><tr><th style="width:150px">Quando</th><th style="width:60px">Tipo</th><th>Mensagem</th></tr></thead><tbody>
			<?php foreach ( Carteiraok_Log::recentes( 50 ) as $l ) : ?>
				<tr><td><?php echo esc_html( $l->criado_em ); ?></td><td><?php echo esc_html( $l->nivel ); ?></td><td><?php echo esc_html( $l->mensagem ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
	}
}
