<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WhatsApp do Carteiraok (WhatsApp Cloud API da Meta).
 *
 * Webhook: /wp-json/carteiraok/v1/whatsapp (GET = verificação; POST = mensagens, assinatura conferida com a chave secreta do app).
 * O aviso da Meta é respondido na hora (200) e a mensagem é processada em seguida, porque ler uma fatura leva até 1 minuto.
 *
 * O que o cliente pode mandar:
 * - foto ou PDF (fatura, nota, comprovante, extrato) → leitura pela IA → "Gravar tudo" ou link para conferir;
 * - texto ou áudio ("posto 120 no itaú") → lança na hora → botão "Desfazer";
 * - "resumo" → mês até agora; "ajuda" → como usar.
 * Número que não é de nenhuma carteira recebe o link para criar a conta. Nada da carteira é mostrado a ele.
 */
class Carteiraok_WhatsApp {

	const ROTA = 'whatsapp';

	public static function iniciar() {
		add_action( 'rest_api_init', array( __CLASS__, 'rotas' ) );
	}

	public static function configurado() {
		$c = Carteiraok_Util::config();
		return '' !== (string) $c['whatsapp_token'] && '' !== (string) $c['whatsapp_phone_id'];
	}

	public static function ligado() {
		return self::configurado() && (bool) Carteiraok_Util::config( 'whatsapp_ligado' ) && '' !== (string) Carteiraok_Util::config( 'whatsapp_app_secret' );
	}

	public static function url_webhook() {
		return rest_url( 'carteiraok/v1/' . self::ROTA );
	}

	public static function codigo_verificacao() {
		$c = (string) Carteiraok_Util::config( 'whatsapp_verify' );
		if ( '' === $c ) {
			$c = 'carteiraok-' . wp_generate_password( 16, false );
			Carteiraok_Util::salvar_config( array( 'whatsapp_verify' => $c ) );
		}
		return $c;
	}

	/* ---------------- Envio (Graph API) ---------------- */

	/** @return array|WP_Error */
	private static function chamar( $metodo, $caminho, $corpo = null ) {
		$c    = Carteiraok_Util::config();
		$args = array(
			'method'  => $metodo,
			'timeout' => 20,
			'headers' => array( 'Authorization' => 'Bearer ' . $c['whatsapp_token'], 'Content-Type' => 'application/json' ),
		);
		if ( null !== $corpo ) {
			$args['body'] = wp_json_encode( $corpo );
		}
		$resp = wp_remote_request( 'https://graph.facebook.com/' . rawurlencode( $c['whatsapp_api'] ) . '/' . $caminho, $args );
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'wa_rede', 'sem resposta da Meta.' );
		}
		$cod  = (int) wp_remote_retrieve_response_code( $resp );
		$json = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $cod >= 200 && $cod < 300 && is_array( $json ) ) {
			return $json;
		}
		$msg = is_array( $json ) && isset( $json['error']['message'] ) ? $json['error']['message'] : 'HTTP ' . $cod;
		return new WP_Error( 'wa_api', mb_substr( sanitize_text_field( $msg ), 0, 200 ) );
	}

	const META_ID = 'carteiraok_wa_id';

	/**
	 * Para onde mandar a um membro: o número de onde ele escreveu por último (o que a Meta conhece); senão o
	 * cadastrado, com 55 na frente quando veio só com DDD (10 ou 11 dígitos).
	 */
	public static function destino( $membro ) {
		$id = (string) get_user_meta( (int) $membro->user_id, self::META_ID, true );
		if ( '' !== $id ) {
			return $id;
		}
		$d = preg_replace( '/\D/', '', (string) $membro->whatsapp );
		return ( 10 === strlen( $d ) || 11 === strlen( $d ) ) ? '55' . $d : $d;
	}

	/** Pessoa com quem o robô está conversando agora: o que ele responde entra na memória da conversa. */
	private static $falando = array( 0, '' );

	private static function lembrar_resposta( $para, $texto ) {
		if ( self::$falando[0] && preg_replace( '/\D/', '', (string) $para ) === self::$falando[1] ) {
			Carteiraok_Assistente::anotar( self::$falando[0], 'robo', $texto );
		}
	}

	public static function enviar_texto( $para, $texto, $lembrar = true ) {
		if ( $lembrar ) {
			self::lembrar_resposta( $para, $texto );
		}
		$r = self::chamar( 'POST', rawurlencode( Carteiraok_Util::config( 'whatsapp_phone_id' ) ) . '/messages', array(
			'messaging_product' => 'whatsapp',
			'to'                => preg_replace( '/\D/', '', (string) $para ),
			'type'              => 'text',
			'text'              => array( 'preview_url' => false, 'body' => mb_substr( (string) $texto, 0, 4000 ) ),
		) );
		if ( is_wp_error( $r ) ) {
			Carteiraok_Log::aviso( 'WhatsApp: não consegui responder (' . $r->get_error_message() . ').' );
		}
		return $r;
	}

	/** Texto com até 3 botões (id => título de até 20 caracteres). */
	public static function enviar_botoes( $para, $texto, array $botoes ) {
		self::lembrar_resposta( $para, $texto );
		$lista = array();
		foreach ( array_slice( $botoes, 0, 3, true ) as $id => $titulo ) {
			$lista[] = array( 'type' => 'reply', 'reply' => array( 'id' => (string) $id, 'title' => mb_substr( (string) $titulo, 0, 20 ) ) );
		}
		$r = self::chamar( 'POST', rawurlencode( Carteiraok_Util::config( 'whatsapp_phone_id' ) ) . '/messages', array(
			'messaging_product' => 'whatsapp',
			'to'                => preg_replace( '/\D/', '', (string) $para ),
			'type'              => 'interactive',
			'interactive'       => array(
				'type'   => 'button',
				'body'   => array( 'text' => mb_substr( (string) $texto, 0, 1024 ) ),
				'action' => array( 'buttons' => $lista ),
			),
		) );
		if ( is_wp_error( $r ) ) {
			return self::enviar_texto( $para, $texto, false ); // sem botões, ao menos a mensagem chega
		}
		return $r;
	}

	/**
	 * Modelo aprovado na Meta (fora da janela de 24 h). $params = textos do corpo ({{1}}, {{2}}...), sem quebra de linha;
	 * $payload = o que volta quando a pessoa toca no 1º botão de resposta rápida do modelo.
	 */
	public static function enviar_modelo( $para, $modelo, array $params, $payload = '' ) {
		if ( '' === (string) $modelo ) {
			return new WP_Error( 'wa_modelo', 'falta o nome do modelo nas configurações.' );
		}
		$corpo = array();
		foreach ( $params as $p ) {
			$corpo[] = array( 'type' => 'text', 'text' => mb_substr( trim( preg_replace( '/\s+/', ' ', (string) $p ) ), 0, 500 ) );
		}
		$comp = array( array( 'type' => 'body', 'parameters' => $corpo ) );
		if ( '' !== $payload ) {
			$comp[] = array( 'type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0', 'parameters' => array( array( 'type' => 'payload', 'payload' => (string) $payload ) ) );
		}
		return self::chamar( 'POST', rawurlencode( Carteiraok_Util::config( 'whatsapp_phone_id' ) ) . '/messages', array(
			'messaging_product' => 'whatsapp',
			'to'                => preg_replace( '/\D/', '', (string) $para ),
			'type'              => 'template',
			'template'          => array(
				'name'       => (string) $modelo,
				'language'   => array( 'code' => (string) Carteiraok_Util::config( 'whatsapp_modelo_idioma' ) ),
				'components' => $comp,
			),
		) );
	}

	/** @return array|WP_Error [ bytes, mime ] */
	public static function baixar_midia( $media_id ) {
		$info = self::chamar( 'GET', rawurlencode( (string) $media_id ) );
		if ( is_wp_error( $info ) ) {
			return $info;
		}
		if ( empty( $info['url'] ) || (int) ( $info['file_size'] ?? 0 ) > Carteiraok_Leitura::MAX_BYTES ) {
			return new WP_Error( 'wa_midia', 'Arquivo grande demais (máximo 15 MB).' );
		}
		$resp = wp_remote_get( (string) $info['url'], array(
			'timeout'             => 40,
			'limit_response_size' => Carteiraok_Leitura::MAX_BYTES,
			'headers'             => array( 'Authorization' => 'Bearer ' . Carteiraok_Util::config( 'whatsapp_token' ) ),
		) );
		if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
			return new WP_Error( 'wa_midia', 'Não consegui baixar o arquivo do WhatsApp.' );
		}
		return array( 'bytes' => wp_remote_retrieve_body( $resp ), 'mime' => (string) ( $info['mime_type'] ?? '' ) );
	}

	/** Confere token e número (só leitura). */
	public static function testar() {
		if ( ! self::configurado() ) {
			return array( 'ok' => false, 'mensagem' => 'Falta o token ou o ID do número.' );
		}
		$r = self::chamar( 'GET', rawurlencode( Carteiraok_Util::config( 'whatsapp_phone_id' ) ) . '?fields=display_phone_number,verified_name,quality_rating' );
		if ( is_wp_error( $r ) ) {
			return array( 'ok' => false, 'mensagem' => $r->get_error_message() );
		}
		return array( 'ok' => true, 'mensagem' => sprintf( 'Conectado: %s (%s), qualidade %s.', $r['verified_name'] ?? '?', $r['display_phone_number'] ?? '?', $r['quality_rating'] ?? '?' ) );
	}

	/* ---------------- Webhook ---------------- */

	public static function rotas() {
		register_rest_route( 'carteiraok/v1', '/' . self::ROTA, array(
			array( 'methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'rota_verificar' ) ),
			array( 'methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => array( __CLASS__, 'rota_aviso' ) ),
		) );
	}

	public static function rota_verificar( WP_REST_Request $req ) {
		nocache_headers();
		$codigo  = (string) $req->get_param( 'hub_verify_token' );
		$desafio = (string) $req->get_param( 'hub_challenge' );
		if ( 'subscribe' === (string) $req->get_param( 'hub_mode' ) && '' !== $codigo && hash_equals( self::codigo_verificacao(), $codigo ) ) {
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo preg_replace( '/[^A-Za-z0-9_\-]/', '', $desafio ); // phpcs:ignore WordPress.Security.EscapeOutput
			exit;
		}
		return new WP_REST_Response( array( 'ok' => false ), 403 );
	}

	public static function rota_aviso( WP_REST_Request $req ) {
		nocache_headers();
		$corpo    = (string) $req->get_body();
		$segredo  = (string) Carteiraok_Util::config( 'whatsapp_app_secret' );
		$assinado = (string) $req->get_header( 'x_hub_signature_256' );
		$valido   = '' !== $segredo && hash_equals( 'sha256=' . hash_hmac( 'sha256', $corpo, $segredo ), $assinado );
		// Último aviso recebido (hora e se a assinatura bateu), para conferir a ligação com a Meta sem guardar conteúdo.
		update_option( 'carteiraok_wa_ultimo_aviso', array( 'quando' => gmdate( 'Y-m-d H:i:s' ), 'assinatura_ok' => $valido ), false );
		if ( ! $valido ) {
			if ( ! get_transient( 'carteiraok_wa_assinatura_ruim' ) ) {
				set_transient( 'carteiraok_wa_assinatura_ruim', 1, HOUR_IN_SECONDS );
				Carteiraok_Log::aviso( 'WhatsApp: aviso da Meta recusado (assinatura não confere; confira a chave secreta do app).' );
			}
			return new WP_REST_Response( array( 'ok' => false ), 403 );
		}
		$json = json_decode( $corpo, true );
		if ( ! is_array( $json ) || ! self::ligado() ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 );
		}
		$mensagens = array();
		foreach ( (array) ( $json['entry'] ?? array() ) as $e ) {
			foreach ( (array) ( $e['changes'] ?? array() ) as $mud ) {
				foreach ( (array) ( $mud['value']['messages'] ?? array() ) as $m ) {
					$mensagens[] = $m;
				}
			}
		}
		if ( ! $mensagens ) {
			return new WP_REST_Response( array( 'ok' => true ), 200 ); // avisos de entregue/lido
		}
		self::responder_meta_e_seguir();
		foreach ( $mensagens as $m ) {
			self::receber( $m );
		}
		exit;
	}

	/** Responde 200 para a Meta agora e continua trabalhando (a leitura pode levar até 1 minuto). */
	private static function responder_meta_e_seguir() {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Length: 11' );
		header( 'Connection: close' );
		echo '{"ok":true}';
		flush();
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
	}

	/* ---------------- Conversa ---------------- */

	public static function receber( array $m ) {
		$de    = preg_replace( '/\D/', '', (string) ( $m['from'] ?? '' ) );
		$wamid = (string) ( $m['id'] ?? '' );
		if ( '' === $de ) {
			return;
		}
		if ( '' !== $wamid ) {
			$chave = 'carteiraok_wa_' . md5( $wamid );
			if ( get_transient( $chave ) ) {
				return; // a Meta repetiu o aviso
			}
			set_transient( $chave, 1, DAY_IN_SECONDS );
		}
		$membro = Carteiraok_Carteira::membro_por_whatsapp( $de );
		if ( ! $membro ) {
			self::enviar_texto( $de, "Olá! Este número ainda não está ligado a uma conta do Carteiraok.\n\nCrie a sua em " . Carteiraok_Conta::url( array( 'aba' => 'criar' ) ) . ' usando este mesmo WhatsApp, e depois é só mandar suas notas e faturas por aqui.' );
			return;
		}
		$cid  = (int) $membro->carteira_id;
		$uid  = (int) $membro->user_id;
		$tipo = (string) ( $m['type'] ?? 'text' );
		// Guarda quando a pessoa falou por último: nas 24 h seguintes o aviso do dia sai de graça.
		global $wpdb;
		$wpdb->update( Carteiraok_DB::tabela( 'membros' ), array( 'wa_ultima' => Carteiraok_Util::agora() ), array( 'id' => (int) $membro->id ) );
		// O número exato que a Meta usa para essa pessoa (com 55, e às vezes sem o 9): é para ele que mandamos depois.
		update_user_meta( $uid, self::META_ID, preg_replace( '/\D/', '', (string) $de ) );

		self::$falando = array( $uid, $de );

		if ( 'interactive' === $tipo || 'button' === $tipo ) {
			Carteiraok_Assistente::anotar( $uid, 'pessoa', '(tocou em) ' . (string) ( $m['interactive']['button_reply']['title'] ?? ( $m['interactive']['list_reply']['title'] ?? ( $m['button']['text'] ?? '' ) ) ) );
			$id = (string) ( $m['interactive']['button_reply']['id'] ?? ( $m['interactive']['list_reply']['id'] ?? ( $m['button']['payload'] ?? '' ) ) );
			self::botao( $de, $cid, $uid, $id );
			return;
		}
		if ( 'document' === $tipo || 'image' === $tipo ) {
			Carteiraok_Assistente::anotar( $uid, 'pessoa', '(mandou ' . ( 'image' === $tipo ? 'uma foto' : 'um arquivo' ) . ') ' . (string) ( $m[ $tipo ]['caption'] ?? '' ) );
			self::arquivo( $de, $cid, $uid, (array) $m[ $tipo ] );
			return;
		}
		if ( 'audio' === $tipo || 'voice' === $tipo ) {
			$midia = self::baixar_midia( (string) ( $m[ $tipo ]['id'] ?? '' ) );
			if ( is_wp_error( $midia ) ) {
				self::enviar_texto( $de, 'Não consegui ouvir o áudio. Tente de novo ou escreva, por exemplo: posto 120 no itaú.' );
				return;
			}
			self::frase( $de, $cid, $uid, '', $midia, null, self::duvida_pendente( $uid ) );
			return;
		}
		if ( 'text' === $tipo ) {
			$texto = trim( (string) ( $m['text']['body'] ?? '' ) );
			$norm  = remove_accents( mb_strtolower( $texto ) );
			Carteiraok_Assistente::anotar( $uid, 'pessoa', $texto );
			if ( preg_match( '/^(resumo|extrato|como estou|quanto gastei)( (do|deste|este|esse|no) mes)?\W*$/', $norm ) ) {
				self::enviar_texto( $de, Carteiraok_Rapido::resumo_texto( $cid ) );
				return;
			}
			if ( preg_match( '/^(meu |ver )?(orcamento|limites?)( do mes)?\W*$/', $norm ) ) {
				self::enviar_texto( $de, Carteiraok_Orcamento::texto( $cid ) );
				return;
			}
			if ( preg_match( '/^([+\-]|\x{2212})\s*([12])\s*(mes|mês)?\W*$/u', $norm, $mm ) ) {
				self::mudar_mes( $de, $cid, ( '+' === $mm[1] ? 1 : -1 ) * (int) $mm[2] );
				return;
			}
			if ( preg_match( '/^(ajuda|menu|\?)\W*$/', $norm ) ) {
				self::enviar_texto( $de, self::ajuda( $uid ) );
				return;
			}
			if ( preg_match( '/^(oi|ola|opa|bom dia|boa tarde|boa noite|hoje|meu dia|agenda|o que vence( hoje)?)\W*$/', $norm ) ) {
				self::agenda( $de, $cid, $uid );
				return;
			}
			// "3x" / "em 3x" / "3 vezes": parcela a última compra do celular (o Apple Pay não manda as parcelas).
			if ( preg_match( '/^(?:foi\s+)?(?:em\s+)?(\d{1,2})\s*(?:x|vezes)\W*$/u', $norm, $mp ) ) {
				$ult = Carteiraok_Captura::ultima_a_vista( $cid, $uid );
				if ( $ult ) {
					$r = Carteiraok_Captura::parcelar( $cid, $ult, (int) $mp[1] );
					self::enviar_texto( $de, is_wp_error( $r ) ? $r->get_error_message() : $r[1] );
					return;
				}
			}
			// Resposta a "gastou no posto X?": lança com o nome do lugar e fecha a pendência.
			$pend = Carteiraok_Pendencias::texto_aguardado( $de, $cid, $uid, $norm );
			if ( true === $pend ) {
				return;
			}
			if ( $pend ) {
				self::frase( $de, $cid, $uid, Carteiraok_Pendencias::frase_com_lugar( $pend, $texto ) );
				Carteiraok_Pendencias::depois_da_frase( $cid, $uid, $pend );
				return;
			}
			self::frase( $de, $cid, $uid, $texto, null, self::e_quitacao( $norm ), self::duvida_pendente( $uid ) );
			return;
		}
		// Tipo que não abro (encaminhada com anexo estranho, figurinha, contato...): pede uma explicação em vez de só recusar.
		if ( Carteiraok_Robo::pergunta_ok( $uid, 'duvida' ) ) {
			self::guardar_duvida( $uid, '(mensagem do tipo "' . $tipo . '" que não consegui abrir)', 'Me explica em uma frase o que era?' );
			self::enviar_texto( $de, "Não consegui abrir esse tipo de mensagem. 🤔\n\nMe explica em uma frase o que era? Por exemplo: \"compra de 110 no cartão 3226 hoje, assinatura do Claude\". Eu lanço e guardo a explicação para as próximas vezes.\n\n(Dá para mandar texto, áudio, foto ou PDF.)" );
			return;
		}
		self::enviar_texto( $de, 'Por aqui eu entendo texto, áudio, foto e PDF. Mande "ajuda" para ver exemplos.' );
	}

	/** Guarda a dúvida por 30 min: a próxima mensagem da pessoa é a resposta e é lida junto com ela. */
	private static function guardar_duvida( $uid, $texto, $pergunta ) {
		set_transient( 'carteiraok_wa_duvida_' . (int) $uid, array( 'texto' => mb_substr( (string) $texto, 0, 600 ), 'pergunta' => mb_substr( (string) $pergunta, 0, 300 ) ), 30 * MINUTE_IN_SECONDS );
	}

	/** Texto "Eu disse: ... / Perguntei: ..." se a pessoa estava respondendo a uma dúvida; apaga o recado. */
	private static function duvida_pendente( $uid ) {
		$d = get_transient( 'carteiraok_wa_duvida_' . (int) $uid );
		if ( ! is_array( $d ) ) {
			return '';
		}
		delete_transient( 'carteiraok_wa_duvida_' . (int) $uid );
		return 'A pessoa tinha mandado: ' . $d['texto'] . ' | Perguntamos: ' . $d['pergunta'];
	}

	private static function agenda( $de, $cid, $uid ) {
		$u = get_userdata( $uid );
		Carteiraok_Avisos::enviar_agenda_whatsapp( $de, $cid, $u ? strtok( $u->display_name, ' ' ) : '' );
	}

	private static function ajuda( $uid ) {
		$u = get_userdata( $uid );
		return 'Oi' . ( $u ? ', ' . strtok( $u->display_name, ' ' ) : '' ) . "! Eu lanço tudo para você. Pode mandar:\n\n"
			. "✍️ *Texto ou áudio:* \"posto 120 no itaú\", \"recebi 5 mil da Roda\", \"geladeira 3600 em 10x no nubank\", \"almoço 45 pago pela Fawkes\"\n"
			. "📄 *Foto ou PDF:* fatura do cartão, nota fiscal, comprovante de Pix ou extrato do banco\n"
			. "💸 *Paguei / recebi:* \"paguei a luz 180\", \"recebi o salário\": se a conta já estava prevista, eu marco como paga em vez de lançar de novo (e pergunto por onde foi, se você não disser)\n"
			. "↔️ *Transferir:* \"transferi 500 do itaú pro nubank\", \"saquei 200 do itaú\" (só muda o saldo das contas)\n"
			. "🔎 *Perguntar:* \"quanto gastei com mercado este mês?\", \"qual a fatura do nubank?\", \"quanto tenho no itaú?\"\n"
			. "✏️ *Corrigir:* \"não, foi no inter\", \"era em 4x\", \"apaga a última\" (eu lembro do que a gente acabou de falar)\n"
			. "☀️ *bom dia:* o que vence hoje e amanhã (todo dia de manhã eu também aviso sozinho)\n"
			. "📊 *resumo:* como está o mês\n"
			. "🎯 *orçamento:* quanto ainda pode gastar em cada categoria\n\n"
			. 'Como usar cada tela: ' . Carteiraok_Painel::url( array( 'aba' => 'ajuda' ) ) . "\n"
			. 'Tudo aparece em ' . Carteiraok_Painel::url();
	}

	/** Texto ou áudio → lança na hora → botão Desfazer. */
	private static function frase( $de, $cid, $uid, $texto, $audio = null, $quitar = null, $antes = '' ) {
		$r = Carteiraok_Rapido::interpretar( $cid, $uid, $texto, $audio, $antes, Carteiraok_Assistente::historico( $uid, ! $audio ) );
		if ( is_wp_error( $r ) ) {
			self::enviar_texto( $de, $r->get_error_message() );
			return;
		}
		if ( $r['transcricao'] && $audio ) {
			Carteiraok_Assistente::anotar( $uid, 'pessoa', $r['transcricao'] );
		}
		// Pergunta, correção ou algo que o caminho rápido não resolveu: conversa com contexto e funções.
		// O menu de ajuda só sai para quem pediu: "ajuda" dita pela IA para outra coisa também vai para a conversa.
		$menu = 'ajuda' === $r['intencao'] && preg_match( '/\b(ajuda|menu|o que (voce|vc|tu) (sabe|faz|consegue|pode)|como (voce |vc )?funciona)\b/', remove_accents( mb_strtolower( (string) $texto . ' ' . $r['transcricao'] ) ) );
		if ( in_array( $r['intencao'], array( 'consultar', 'corrigir', 'outro' ), true ) || ( 'ajuda' === $r['intencao'] && ! $menu ) || ( ! $r['lancamentos'] && 'lancar' === $r['intencao'] && ! $r['pergunta'] ) ) {
			$dito = $audio ? $r['transcricao'] : $texto;
			if ( '' !== $dito && Carteiraok_Assistente::responder( $de, $cid, $uid, $dito, $audio ? '🎤 "' . $dito . "\"\n\n" : '' ) ) {
				return;
			}
			if ( in_array( $r['intencao'], array( 'consultar', 'corrigir' ), true ) ) {
				self::enviar_texto( $de, 'Não consegui ver isso agora. Tente de novo em alguns minutos ou abra o painel: ' . Carteiraok_Painel::url() );
				return;
			}
		}
		// Só guarda regra nova se a pessoa respondeu a uma dúvida nossa ou pediu ("aprenda...").
		$fala         = remove_accents( mb_strtolower( trim( (string) $texto ) ?: (string) $r['transcricao'] ) );
		$r['ensina']  = '' !== $antes || (bool) preg_match( '/^\W*(aprenda|lembre|anote|guarde)\b/', $fala );
		if ( 'resumo' === $r['intencao'] ) {
			self::enviar_texto( $de, Carteiraok_Rapido::resumo_texto( $cid ) );
			return;
		}
		if ( 'transferir' === $r['intencao'] && $r['transferencia'] ) {
			self::transferencia( $de, $cid, $uid, $r['transferencia'], $r['transcricao'] );
			return;
		}
		if ( 'ensinar' === $r['intencao'] && ! $r['lancamentos'] ) {
			if ( ! self::aprendeu( $de, $cid, $r['aprendizados'] ) ) {
				self::enviar_texto( $de, 'Não entendi o que guardar. Diga assim: "Anthropic é assinatura, cartão 3226".' );
			}
			return;
		}
		if ( 'ajuda' === $r['intencao'] || ( ! $r['lancamentos'] && 'outro' === $r['intencao'] && ! $r['pergunta'] ) ) {
			self::enviar_texto( $de, self::ajuda( $uid ) );
			return;
		}
		if ( ! $r['entendi'] || ! $r['lancamentos'] ) {
			if ( $r['pergunta'] ) {
				self::guardar_duvida( $uid, $texto ? $texto : $r['transcricao'], $r['pergunta'] );
				self::enviar_texto( $de, $r['pergunta'] );
			} elseif ( Carteiraok_Robo::pergunta_ok( $uid, 'duvida' ) ) {
				self::guardar_duvida( $uid, $texto ? $texto : $r['transcricao'], 'Não entendi o que lançar.' );
				self::enviar_texto( $de, 'Não entendi essa. 🤔 Me explica em uma frase? Ex.: "posto 120 no itaú". Eu lanço e guardo a explicação para as próximas vezes.' );
			} else {
				self::enviar_texto( $de, 'Não entendi o valor. Tente assim: posto 120 no itaú.' );
			}
			return;
		}
		if ( null === $quitar ) {
			$quitar = self::e_quitacao( remove_accents( mb_strtolower( $r['transcricao'] ) ) );
		}
		// Data esquisita (compra no futuro, ou muito antiga): confirma antes de gravar.
		if ( ! $quitar && Carteiraok_Robo::pergunta_ok( $uid, 'data' ) ) {
			$estranhas = Carteiraok_Rapido::datas_estranhas( $r['lancamentos'] );
			if ( $estranhas ) {
				$k = strtolower( wp_generate_password( 8, false, false ) );
				set_transient( 'carteiraok_data_' . $k, array( 'cid' => $cid, 'uid' => $uid, 'r' => $r, 'estranhas' => $estranhas ), 2 * HOUR_IN_SECONDS );
				$d0 = strtotime( $r['lancamentos'][ $estranhas[0] ]['data'] );
				self::enviar_botoes( $de, '📅 A data ficou *' . date_i18n( 'd/m/Y', $d0 ) . '* (' . ( $d0 > time() ? 'no futuro' : 'bem antiga' ) . '). Compra costuma ser de hoje ou de dias atrás, então confirmo antes de gravar: é isso mesmo?', array( 'datok:' . $k => 'Sim, gravar', 'dathoje:' . $k => 'Usar hoje', 'datno:' . $k => 'Cancelar' ) );
				return;
			}
		}
		self::processar( $de, $cid, $uid, $r, $quitar );
	}

	/** Grava o que foi entendido (depois de checagens) e responde com Desfazer. */
	private static function processar( $de, $cid, $uid, array $r, $quitar ) {
		// "Paguei ..." / "recebi ...": o que já estava previsto é marcado como pago; o resto é lançado como novo.
		$novos    = $r['lancamentos'];
		$quitados = array();
		if ( $quitar ) {
			Carteiraok_Lancamentos::gerar_fixas( $cid );
			$novos = array();
			foreach ( $r['lancamentos'] as $l ) {
				$p = $l['parcelas'] > 1 ? null : Carteiraok_Lancamentos::previsto_parecido( $cid, $l['tipo'], $l['valor'], $l['descricao'], $l['grupo_id'], $l['data'] );
				if ( $p ) {
					$quitados[] = array( $p, $l );
				} else {
					$novos[] = $l;
				}
			}
		}
		$ids    = array();
		$voltar = array();
		$linhas = array();
		$perg   = array();
		foreach ( $quitados as $q ) {
			list( $p, $l ) = $q;
			if ( $l['meio_id'] ) {
				$antes = Carteiraok_Lancamentos::pagar_previsto( $cid, (int) $p->id, $l['valor'], $l['meio_id'], $l['data'] );
				if ( ! is_wp_error( $antes ) ) {
					$voltar[ (int) $p->id ] = $antes;
					$linhas[]               = self::texto_pago( $cid, (int) $p->id, $antes );
				}
			} else {
				$perg[] = array( $p, $l ); // não disse por onde: pergunta antes de confirmar
			}
		}
		$faltam = array(); // disse "no pix" / "no cartão" mas há mais de uma conta/cartão que serve: pergunta depois de gravar
		if ( $novos ) {
			foreach ( $novos as $k => $l ) {
				if ( ! $l['meio_id'] && '' !== ( $l['forma'] ?? '' ) ) {
					$novos[ $k ]['meio_id'] = Carteiraok_Rapido::meio_pela_forma( $cid, $l['forma'] );
				}
			}
			$g      = Carteiraok_Rapido::gravar( $cid, $uid, $novos );
			$ids    = $g['ids'];
			$linhas = array_merge( $linhas, array_filter( explode( "\n", $g['texto'] ) ) );
			foreach ( $novos as $k => $l ) {
				if ( ! $novos[ $k ]['meio_id'] && '' !== ( $l['forma'] ?? '' ) && ! empty( $g['primeiros'][ $k ] ) ) {
					$faltam[] = array( $g['primeiros'][ $k ], $l );
				}
			}
		}
		$eco = $r['transcricao'] ? '🎤 "' . $r['transcricao'] . "\"\n\n" : '';
		if ( count( array_unique( array_filter( array_column( $novos, 'forma' ) ) ) ) > 1 && 1 === count( array_unique( array_map( 'mb_strtolower', array_column( $novos, 'descricao' ) ) ) ) ) {
			$soma  = array_sum( array_column( $novos, 'valor' ) );
			$eco  .= '🧾 Uma compra paga de ' . count( $novos ) . ' jeitos, total ' . Carteiraok_Util::moeda( $soma ) . ".\n";
		}
		if ( $ids || $voltar ) {
			$chave = strtolower( wp_generate_password( 8, false, false ) );
			set_transient( 'carteiraok_desfazer_' . $chave, array( 'cid' => $cid, 'ids' => $ids, 'voltar' => $voltar ), 2 * DAY_IN_SECONDS );
			$faixa = $ids ? Carteiraok_Leitura::faixa_cartao( $cid, $ids ) : null;
			if ( $faixa ) {
				$k = self::guardar_mes( $cid, array( 'ids' => $ids, 'desfazer' => $chave ) );
				self::enviar_botoes( $de, $eco . '*Já gravei' . ( count( $linhas ) > 1 ? ' os ' . count( $linhas ) . ' lançamentos' : '' ) . "* (não precisa confirmar):\n" . implode( "\n", $linhas ) . "\n\n📅 Se a sua fatura fechar diferente, toque em ◀ ou ▶ (ou responda -1 / +1). Se algo saiu errado, toque em Desfazer.", self::botoes_mes( $k, $chave ) );
			} else {
				self::enviar_botoes( $de, $eco . implode( "\n", $linhas ), array( 'desfazer:' . $chave => 'Desfazer' ) );
			}
			$eco = '';
		} elseif ( ! $perg ) {
			self::enviar_texto( $de, 'Não consegui lançar agora. Tente de novo em instantes.' );
			return;
		}
		foreach ( $perg as $q ) {
			self::perguntar_meio( $de, $cid, $q[0], $q[1]['valor'], $q[1]['data'], $q[1], $eco );
			$eco = '';
		}
		foreach ( $faltam as $f ) {
			self::perguntar_meio_lancado( $de, $cid, (int) $f[0], $f[1] );
		}
		if ( ! empty( $r['ensina'] ) && $r['aprendizados'] ) {
			self::aprendeu( $de, $cid, $r['aprendizados'] );
		}
		// Ficou sem categoria: pergunta (no máximo 2 por mensagem) e aprende a resposta.
		if ( $ids && Carteiraok_Robo::pergunta_ok( $uid, 'grupo' ) ) {
			$n = 0;
			foreach ( $ids as $lid ) {
				$l = Carteiraok_Lancamentos::um( $cid, (int) $lid );
				if ( $l && ! (int) $l->grupo_id && (int) $l->parcela <= 1 ) {
					self::perguntar_grupo( $de, $cid, $l );
					if ( ++$n >= 2 ) {
						break;
					}
				}
			}
		}
	}

	/** Guarda as regras que a pessoa ensinou e avisa o que aprendeu, com botão Esquecer. true se guardou alguma. */
	private static function aprendeu( $de, $cid, array $aprendizados ) {
		$algum = false;
		foreach ( $aprendizados as $a ) {
			$id = Carteiraok_Categorias::salvar_nota( $cid, $a['quando'], $a['explicacao'], $a['grupo_id'], $a['meio_id'], $a['titular_id'] );
			if ( ! $id ) {
				continue;
			}
			$algum = true;
			global $wpdb;
			$n = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'categorias_lugar' ) . " WHERE id = %d AND carteira_id = %d AND tipo = 'nota'", $id, $cid ) ); // phpcs:ignore
			if ( $n ) {
				self::enviar_botoes( $de, '📌 Aprendi: ' . Carteiraok_Categorias::descrever_nota( $cid, $n ) . "\n\nDa próxima vez eu já faço assim. Errei?", array( 'esq:' . (int) $id => 'Esquecer' ) );
			}
		}
		return $algum;
	}

	/** Lançamento ficou sem categoria: lista com as mais usadas; a resposta ensina a loja. */
	private static function perguntar_grupo( $de, $cid, $l ) {
		$opcoes = array();
		foreach ( Carteiraok_Captura::opcoes_grupo( $cid, $l->tipo, (int) $l->grupo_id ) as $g => $o ) {
			$opcoes[ 'capgs:' . (int) $l->id . ':' . $g ] = $o;
		}
		$editar = Carteiraok_Painel::url( array( 'aba' => 'editar', 'id' => (int) $l->id ) );
		if ( ! $opcoes ) {
			self::enviar_texto( $de, 'Escolha a categoria no painel: ' . $editar );
			return;
		}
		self::enviar_lista( $de, '🗂️ Ficou sem categoria: ' . $l->descricao . ' (' . Carteiraok_Util::moeda( abs( (int) $l->valor_centavos ) ) . ").\n\nEm qual coloco? Eu guardo a resposta para a próxima vez.\n\nNão está na lista? Edite: " . $editar, 'Escolher', $opcoes );
	}

	/** Lançado sem saber qual conta/cartão (só a forma): pergunta, e a resposta põe o meio e acerta a fatura. */
	private static function perguntar_meio_lancado( $de, $cid, $id, array $l ) {
		$credito = 'credito' === $l['forma'];
		$opcoes  = array();
		foreach ( Carteiraok_Rapido::meios_da_forma( $cid, $l['forma'] ) as $m ) {
			$opcoes[ 'meiol:' . (int) $id . ':' . (int) $m->id ] = array( $m->apelido . ( $m->final4 ? ' ' . $m->final4 : '' ), array( 'banco' => 'conta', 'dinheiro' => 'dinheiro', 'cartao' => 'cartão de crédito' )[ $m->tipo ] ?? '' );
		}
		$valor = Carteiraok_Util::moeda( $l['valor'] ) . ( $l['parcelas'] > 1 ? ' em ' . (int) $l['parcelas'] . 'x' : '' );
		$txt   = ( $credito ? 'Em qual cartão foram os ' : 'De onde saíram os ' ) . $valor . ' (' . $l['descricao'] . ')?';
		if ( ! $opcoes ) {
			self::enviar_texto( $de, $txt . ' Cadastre ' . ( $credito ? 'o cartão' : 'a conta' ) . ' e ajuste o lançamento no painel: ' . Carteiraok_Painel::url() );
			return;
		}
		if ( count( $opcoes ) <= 3 ) {
			$b = array();
			foreach ( $opcoes as $k => $o ) {
				$b[ $k ] = $o[0];
			}
			self::enviar_botoes( $de, $txt, $b );
			return;
		}
		self::enviar_lista( $de, $txt, 'Escolher', $opcoes );
	}

	/** "transferi 500 do itaú pro nubank": registra (só mexe nos saldos) e oferece Desfazer. */
	private static function transferencia( $de, $cid, $uid, array $t, $transcricao = '' ) {
		$eco = $transcricao ? '🎤 "' . $transcricao . "\"\n\n" : '';
		if ( $t['valor'] <= 0 || ! $t['de'] || ! $t['para'] ) {
			self::enviar_texto( $de, $eco . 'Para registrar a transferência, diga o valor e as duas contas. Ex.: transferi 500 do itaú pro nubank.' );
			return;
		}
		$id = Carteiraok_Transferencias::transferir( $cid, $t['de'], $t['para'], (int) $t['valor'], $t['data'], $uid, 'whatsapp' );
		if ( is_wp_error( $id ) ) {
			self::enviar_texto( $de, $eco . $id->get_error_message() );
			return;
		}
		$nomes = array();
		foreach ( Carteiraok_Carteira::meios( $cid, false ) as $m ) {
			$nomes[ (int) $m->id ] = $m->apelido;
		}
		$chave = strtolower( wp_generate_password( 8, false, false ) );
		set_transient( 'carteiraok_desfazer_' . $chave, array( 'cid' => $cid, 'ids' => array(), 'transf' => array( $id ) ), 2 * DAY_IN_SECONDS );
		self::enviar_botoes( $de, $eco . '↔️ Transferência: ' . Carteiraok_Util::moeda( (int) $t['valor'] ) . ' · ' . ( $nomes[ (int) $t['de'] ] ?? '?' ) . ' → ' . ( $nomes[ (int) $t['para'] ] ?? '?' )
			. "\nSó muda o saldo das duas contas: não conta como gasto nem como ganho.", array( 'desfazer:' . $chave => 'Desfazer' ) );
	}

	/** A mensagem começa com a palavra-chave de "já paguei/recebi"? */
	private static function e_quitacao( $norm ) {
		return (bool) preg_match( '/^\W*(paguei|quitei|recebi|ja paguei|ja recebi|caiu)\b/', (string) $norm );
	}

	/**
	 * "Por onde você pagou?": guarda o pedido por 2 dias e manda os meios como botões (até 3 opções) ou lista (até 10).
	 * $novo = o lançamento entendido na frase, para a opção "Não é essa conta" (null quando veio do botão da agenda).
	 */
	private static function perguntar_meio( $de, $cid, $p, $valor, $data, $novo = null, $eco = '' ) {
		$chave = strtolower( wp_generate_password( 8, false, false ) );
		set_transient( 'carteiraok_pagar_' . $chave, array( 'cid' => $cid, 'id' => (int) $p->id, 'valor' => (int) $valor, 'data' => $data, 'novo' => $novo ), 2 * DAY_IN_SECONDS );
		$entrada = 'entrada' === $p->tipo;
		$opcoes  = array();
		$meios   = Carteiraok_Carteira::meios( $cid );
		usort( $meios, function ( $a, $b ) use ( $p ) {
			return ( (int) $b->id === (int) $p->meio_id ) <=> ( (int) $a->id === (int) $p->meio_id ); // o de sempre primeiro
		} );
		foreach ( $meios as $m ) {
			if ( $entrada && 'cartao' === $m->tipo ) {
				continue; // ninguém recebe no cartão de crédito
			}
			$nome = $m->apelido . ( $m->final4 ? ' ' . $m->final4 : '' );
			$opcoes[ 'pagoem:' . $chave . ':' . (int) $m->id ] = array( $nome, (int) $m->id === (int) $p->meio_id ? 'o de sempre' : array( 'banco' => 'conta', 'dinheiro' => 'dinheiro', 'cartao' => 'cartão de crédito' )[ $m->tipo ] ?? '' );
		}
		$opcoes = array_slice( $opcoes, 0, $novo ? 8 : 9, true );
		$opcoes[ 'pagoem:' . $chave . ':0' ] = array( 'Não sei / outro', 'marca como pago sem a conta' );
		if ( $novo ) {
			$opcoes[ 'outra:' . $chave ] = array( 'Não é essa conta', 'lança como gasto novo' );
		}
		$valor_txt = Carteiraok_Util::moeda( $valor ? (int) $valor : (int) $p->valor_centavos );
		$txt       = $eco . '💡 Achei ' . ( $entrada ? 'a entrada prevista' : 'a conta prevista' ) . ' *' . $p->descricao . '* (' . Carteiraok_Util::moeda( (int) $p->valor_centavos ) . ', ' . date_i18n( 'd/m', strtotime( $p->data ) ) . ").\n\n"
			. ( $entrada ? 'Em qual conta caíram os ' . $valor_txt . '?' : 'Por onde você pagou os ' . $valor_txt . '?' );
		if ( count( $opcoes ) <= 3 ) {
			$b = array();
			foreach ( $opcoes as $id => $o ) {
				$b[ $id ] = $o[0];
			}
			self::enviar_botoes( $de, $txt, $b );
			return;
		}
		self::enviar_lista( $de, $txt, 'Escolher', $opcoes );
	}

	/** Lista de opções (até 10): id => [título até 24, descrição até 72]. */
	public static function enviar_lista( $para, $texto, $botao, array $opcoes ) {
		self::lembrar_resposta( $para, $texto );
		$linhas = array();
		foreach ( array_slice( $opcoes, 0, 10, true ) as $id => $o ) {
			$l = array( 'id' => (string) $id, 'title' => mb_substr( (string) $o[0], 0, 24 ) );
			if ( ! empty( $o[1] ) ) {
				$l['description'] = mb_substr( (string) $o[1], 0, 72 );
			}
			$linhas[] = $l;
		}
		$r = self::chamar( 'POST', rawurlencode( Carteiraok_Util::config( 'whatsapp_phone_id' ) ) . '/messages', array(
			'messaging_product' => 'whatsapp',
			'to'                => preg_replace( '/\D/', '', (string) $para ),
			'type'              => 'interactive',
			'interactive'       => array(
				'type'   => 'list',
				'body'   => array( 'text' => mb_substr( (string) $texto, 0, 1024 ) ),
				'action' => array(
					'button'   => mb_substr( (string) $botao, 0, 20 ),
					'sections' => array( array( 'title' => 'Opções', 'rows' => $linhas ) ),
				),
			),
		) );
		if ( is_wp_error( $r ) ) {
			Carteiraok_Log::aviso( 'WhatsApp: lista não saiu (' . $r->get_error_message() . ').' );
			return self::enviar_texto( $para, $texto . "\n\nMarque como paga no painel: " . Carteiraok_Painel::url(), false );
		}
		return $r;
	}

	/** "✅ Paga: Energia R$ 180,00 · Itaú (prevista R$ 175,00)" */
	private static function texto_pago( $cid, $id, array $antes ) {
		$l = Carteiraok_Lancamentos::um( $cid, $id );
		if ( ! $l ) {
			return '';
		}
		$meio = '';
		foreach ( Carteiraok_Carteira::meios( $cid, false ) as $m ) {
			if ( (int) $m->id === (int) $l->meio_id ) {
				$meio = $m->apelido;
			}
		}
		$rot = 'entrada' === $l->tipo ? 'Recebida' : 'Paga';
		$dif = (int) $antes['valor_centavos'] !== (int) $l->valor_centavos ? ' (prevista ' . Carteiraok_Util::moeda( (int) $antes['valor_centavos'] ) . ')' : '';
		return '✅ ' . $rot . ': ' . $l->descricao . ' ' . Carteiraok_Util::moeda( (int) $l->valor_centavos ) . ( $meio ? ' · ' . $meio : '' ) . $dif;
	}

	/** Foto ou PDF → leitura → resumo com "Gravar tudo" ou link para conferir. */
	/** "jan/27" a partir de "2027-01-01". */
	private static function mes_curto( $mes ) {
		$n = array( 1 => 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez' );
		return $n[ (int) substr( (string) $mes, 5, 2 ) ] . '/' . substr( (string) $mes, 2, 2 );
	}

	private static function arquivo( $de, $cid, $uid, array $midia_info ) {
		self::enviar_texto( $de, '📄 Recebi. Lendo… (até 1 minuto)' );
		$midia = self::baixar_midia( (string) ( $midia_info['id'] ?? '' ) );
		if ( is_wp_error( $midia ) ) {
			self::enviar_texto( $de, $midia->get_error_message() );
			return;
		}
		$doc_id = Carteiraok_Leitura::ler_conteudo( $cid, $uid, $midia['bytes'], (string) ( $midia_info['caption'] ?? '' ), 'whatsapp' );
		unset( $midia );
		if ( is_wp_error( $doc_id ) ) {
			self::enviar_texto( $de, $doc_id->get_error_message() );
			return;
		}
		self::resumo_leitura( $de, $cid, $doc_id );
	}

	/** Nome curto do meio: "Latam •0909", "Itaú". */
	private static function nome_meio( $cid, $id ) {
		foreach ( Carteiraok_Carteira::meios( $cid, false ) as $m ) {
			if ( (int) $m->id === (int) $id ) {
				return $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' );
			}
		}
		return '';
	}

	/** "1ª parcela na fatura de jan/27 (jan/27 a mai/27)" ou "cai na fatura de jan/27". */
	private static function texto_fatura( $ini, $fim ) {
		if ( ! $ini ) {
			return '';
		}
		return $fim && $fim !== $ini ? '1ª parcela na fatura de ' . self::mes_curto( $ini ) . ' (' . self::mes_curto( $ini ) . ' a ' . self::mes_curto( $fim ) . ')' : 'cai na fatura de ' . self::mes_curto( $ini );
	}

	/** Guarda o que o "-1 / +1" muda (o rascunho do documento ou lançamentos já gravados). Devolve a chave dos botões. */
	private static function guardar_mes( $cid, array $alvo, $chave = '' ) {
		$chave = $chave ? $chave : strtolower( wp_generate_password( 8, false, false ) );
		set_transient( 'carteiraok_mes_' . $chave, $alvo + array( 'cid' => (int) $cid ), 2 * DAY_IN_SECONDS );
		set_transient( 'carteiraok_mes_ultimo_' . (int) $cid, $chave, 2 * DAY_IN_SECONDS );
		return $chave;
	}

	/** Resumo da leitura: compras, parcelas e fatura em que caem, partes do pagamento dividido, conferência com o total. */
	private static function resumo_leitura( $de, $cid, $doc_id, $eco = '' ) {
		$doc  = Carteiraok_Leitura::documento( $cid, $doc_id );
		if ( ! $doc || 'lido' !== $doc->status ) {
			self::enviar_texto( $de, 'Este envio já foi gravado ou descartado.' );
			return;
		}
		$conf  = Carteiraok_Leitura::linhas_conferencia( $cid, $doc );
		$d     = $doc->dados;
		$nomes = array( 'fatura_cartao' => 'a fatura do cartão', 'nota_fiscal' => 'a nota fiscal', 'comprovante' => 'o comprovante', 'extrato_bancario' => 'o extrato', 'outro' => 'o documento' );
		$fatura   = 'fatura_cartao' === $d['tipo_documento'];
		$formas   = array( 'credito' => 'no cartão', 'debito' => 'no débito', 'pix' => 'no Pix', 'boleto' => 'no boleto', 'dinheiro' => 'em dinheiro', 'outro' => '' );
		$marcados = 0;
		$soma     = 0;
		$ja       = 0;
		$compras  = '';   // linhas de compra parcelada / à vista no cartão
		$partes   = '';   // pagamento dividido
		$falta    = null; // primeira parte sem conta/cartão
		$no_cartao  = false;
		$parc_sem_cartao = false;
		foreach ( $conf['linhas'] as $n => $l ) {
			if ( $l['incluir'] && ! $l['existe']['id'] ) {
				$marcados++;
				$mult  = Carteiraok_Leitura::multiplo( $l, $d );
				$soma += Carteiraok_Leitura::sinal( $l['tipo'] ) * $l['valor'] * $mult;
				$ini   = $l['no_cartao'] ? (string) $l['competencia'] : '';
				$fim   = $ini ? Carteiraok_Util::somar_meses( $ini, max( 1, $mult ) - 1 ) : '';
				if ( $l['no_cartao'] && ! $fatura ) {
					$no_cartao = true;
				}
				if ( $conf['dividido'] ) {
					$meio = $l['meio_item'] ? self::nome_meio( $cid, $l['meio_item'] ) : '';
					if ( ! $meio && null === $falta ) {
						$falta = $n;
					}
					$partes .= '   – ' . Carteiraok_Util::moeda( $l['valor'] * $mult ) . ( $mult > 1 ? ' em ' . $mult . 'x' : '' ) . ' ' . trim( ( $formas[ $l['pagamento'] ?? '' ] ?? '' ) ) . ( $meio ? ' · ' . $meio : ' · ❓ falta escolher ' . ( 'credito' === ( $l['pagamento'] ?? '' ) ? 'o cartão' : 'a conta' ) ) . ( $ini ? ' (' . self::texto_fatura( $ini, $fim ) . ')' : '' ) . "\n";
				} elseif ( $mult > 1 ) {
					$compras .= '• 1 compra parcelada: ' . Carteiraok_Util::moeda( $l['valor'] * $mult ) . ' em ' . $mult . 'x de ' . Carteiraok_Util::moeda( $l['valor'] ) . ( $ini ? "\n   " . self::texto_fatura( $ini, $fim ) : '' ) . "\n";
					if ( ! $l['no_cartao'] ) {
						$parc_sem_cartao = true;
					}
				} elseif ( $ini && ! $fatura && 1 === count( $conf['linhas'] ) ) {
					$compras .= '• No cartão: ' . self::texto_fatura( $ini, $ini ) . "\n";
				}
			} elseif ( $l['existe']['id'] && '' === $l['suspeito'] ) {
				$ja++;
			}
		}
		$s     = $conf['somas'];
		$parc  = substr_count( $compras, 'compra parcelada' );
		$linha = $parc && $parc === $marcados ? '' : '• ' . $marcados . ' lançamento' . ( 1 === $marcados ? '' : 's' ) . ' novo' . ( 1 === $marcados ? '' : 's' ) . ': ' . Carteiraok_Util::moeda( $soma ) . "\n";
		if ( $conf['dividido'] ) {
			$linha = '• Pago de ' . $marcados . ' jeitos, total ' . Carteiraok_Util::moeda( $soma ) . ":\n" . $partes;
		}
		$meio = $conf['dividido'] ? '' : self::nome_meio( $cid, $conf['meio_id'] );
		$link = Carteiraok_Painel::url( array( 'aba' => 'conferir', 'doc' => $doc_id ) );
		$txt  = $eco . 'Li ' . $nomes[ $d['tipo_documento'] ] . ( $d['emissor'] ? ' (' . $d['emissor'] . ')' : '' ) . ":\n"
			. $linha . $compras
			. ( $ja ? '• ' . $ja . ' já estava' . ( 1 === $ja ? '' : 'm' ) . " lançado(s) ou previsto(s)\n" : '' )
			. ( $meio ? '• Cartão/conta: ' . $meio . "\n" : '' )
			. ( $s['confere'] ? '• ' . $s['rotulo'] . ': ' . Carteiraok_Util::moeda( $s['total'] ) . ( $s['bateu'] ? ' ✓ bateu com a soma' : ' ⚠️ a soma deu ' . Carteiraok_Util::moeda( $s['total'] - $s['diferenca'] ) . ' (diferença de ' . Carteiraok_Util::moeda( abs( $s['diferenca'] ) ) . ')' ) . "\n" : '' )
			. ( $s['repetidos'] ? '• Deixei de fora ' . $s['repetidos'] . ( 1 === $s['repetidos'] ? ' item que parece repetido' : ' itens que parecem repetidos' ) . ' (seção de parcelados); dá para incluir pelo link' . "\n" : '' )
			. ( $no_cartao ? "\n📅 Se a sua fatura fechar diferente, responda *-1* para antecipar um mês ou *+1* para adiar.\n" : '' )
			. "\nConferir item por item: " . $link;
		if ( $no_cartao ) {
			self::guardar_mes( $cid, array( 'doc' => (int) $doc_id ), 'd' . (int) $doc_id );
		}
		$precisa_meio = in_array( $d['tipo_documento'], array( 'fatura_cartao', 'extrato_bancario' ), true ) && ! $conf['meio_id'];
		if ( null !== $falta ) {
			// Pagamento dividido sem saber de onde saiu uma parte: pergunta (cartões para crédito, contas para o resto).
			$l       = $conf['linhas'][ $falta ];
			$credito = 'credito' === ( $l['pagamento'] ?? '' );
			$opcoes  = array();
			foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
				if ( $credito === ( 'cartao' === $m->tipo ) ) {
					$opcoes[ 'parte:' . (int) $doc_id . ':' . (int) $falta . ':' . (int) $m->id ] = array( $m->apelido . ( $m->final4 ? ' ' . $m->final4 : '' ), array( 'banco' => 'conta', 'dinheiro' => 'dinheiro', 'cartao' => 'cartão de crédito' )[ $m->tipo ] ?? '' );
				}
			}
			$perg = "\n\n" . ( $credito ? 'Em qual cartão' : 'De qual conta saíram' ) . ' os ' . Carteiraok_Util::moeda( $l['valor'] * Carteiraok_Leitura::multiplo( $l, $d ) ) . ' ' . trim( $formas[ $l['pagamento'] ?? '' ] ?? '' ) . '?';
			if ( ! $opcoes ) {
				self::enviar_texto( $de, $txt . "\n\n⚠️ Falta cadastrar " . ( $credito ? 'o cartão de crédito' : 'a conta' ) . ' desta parte. Cadastre e grave pelo link.' );
				return;
			}
			if ( count( $opcoes ) <= 3 ) {
				$b = array();
				foreach ( $opcoes as $id => $o ) {
					$b[ $id ] = $o[0];
				}
				self::enviar_botoes( $de, $txt . $perg, $b );
				return;
			}
			self::enviar_lista( $de, $txt . $perg, 'Escolher', $opcoes );
			return;
		}
		if ( $parc_sem_cartao ) {
			self::enviar_texto( $de, $txt . "\n\n⚠️ Parece uma compra parcelada, mas não achei o cartão de crédito dela nos seus cadastros. Foi no cartão de crédito? Se foi, abra o link, escolha o cartão e grave por lá (assim cada parcela cai na fatura certa). Se não foi parcelado, corrija por lá também." );
			return;
		}
		if ( $precisa_meio ) {
			self::enviar_texto( $de, $txt . "\n\n⚠️ Não achei esse cartão/conta nos seus cadastros. Abra o link, escolha o cartão e grave por lá." );
			return;
		}
		self::enviar_botoes( $de, $txt, array( 'gravar:' . $doc_id => 'Gravar tudo', 'descartar:' . $doc_id => 'Descartar' ) );
	}

	/** "-1" / "+1" (ou os botões de mês): muda a fatura do rascunho ou da última compra gravada no cartão. */
	private static function mudar_mes( $de, $cid, $n, $chave = '' ) {
		$chave = $chave ? $chave : (string) get_transient( 'carteiraok_mes_ultimo_' . (int) $cid );
		$p     = $chave ? get_transient( 'carteiraok_mes_' . preg_replace( '/[^a-z0-9]/', '', $chave ) ) : false;
		if ( ! is_array( $p ) || (int) $p['cid'] !== (int) $cid ) {
			self::enviar_texto( $de, 'Não achei compra recente no cartão para mudar de fatura. Dá para ajustar no painel: ' . Carteiraok_Painel::url() );
			return;
		}
		if ( ! empty( $p['doc'] ) && empty( $p['ids'] ) ) {
			$r = Carteiraok_Leitura::ajustar( $cid, (int) $p['doc'], $n );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			self::resumo_leitura( $de, $cid, (int) $p['doc'], ( $n < 0 ? '◀ Antecipei' : '▶ Adiei' ) . ' ' . abs( $n ) . ' mês. Ainda não gravei:' . "\n\n" );
			return;
		}
		$r = Carteiraok_Leitura::mover_compras( $cid, (array) ( $p['ids'] ?? array() ), $n );
		if ( is_wp_error( $r ) ) {
			self::enviar_texto( $de, $r->get_error_message() );
			return;
		}
		self::enviar_botoes( $de, '✅ Mudei: agora ' . self::texto_fatura( substr( $r[0], 0, 7 ) . '-01', substr( $r[1], 0, 7 ) . '-01' ) . '.', self::botoes_mes( $chave, $p['desfazer'] ?? '' ) );
	}

	/** Botões depois de gravar no cartão: Desfazer (se houver) + mês anterior / seguinte. */
	/** Botões ◀ Fatura anterior / Fatura seguinte ▶ para lançamentos no cartão; vazio se não é cartão. */
	public static function botoes_fatura( $cid, array $ids ) {
		if ( ! Carteiraok_Leitura::faixa_cartao( $cid, $ids ) ) {
			return array();
		}
		$k = self::guardar_mes( $cid, array( 'ids' => $ids ) );
		return array(
			'mes:-1:' . $k => '◀ Fatura anterior',
			'mes:1:' . $k  => 'Fatura seguinte ▶',
		);
	}

	private static function botoes_mes( $chave, $desfazer = '' ) {
		$b = array();
		if ( $desfazer ) {
			$b[ 'desfazer:' . $desfazer ] = 'Desfazer';
		}
		$b[ 'mes:-1:' . $chave ] = '◀ Mês anterior';
		$b[ 'mes:1:' . $chave ]  = 'Mês seguinte ▶';
		return $b;
	}

	private static function botao( $de, $cid, $uid, $id ) {
		list( $acao, $arg ) = array_pad( explode( ':', $id, 2 ), 2, '' );
		if ( 'gravar' === $acao ) {
			$doc = Carteiraok_Leitura::documento( $cid, (int) $arg );
			if ( ! $doc || 'lido' !== $doc->status ) {
				self::enviar_texto( $de, 'Este envio já foi gravado ou descartado.' );
				return;
			}
			$conf   = Carteiraok_Leitura::linhas_conferencia( $cid, $doc );
			$linhas = array();
			foreach ( $conf['linhas'] as $n => $l ) {
				if ( $l['incluir'] ) {
					// Igual ao padrão da tela de conferência: compra parcelada grava também as próximas parcelas, como previstas.
					$linhas[ $n ] = array( 'incluir' => 1, 'futuras' => 1 );
				}
			}
			$r = Carteiraok_Leitura::gravar( $cid, $uid, (int) $arg, (int) $conf['meio_id'], $conf['competencia'] ? substr( $conf['competencia'], 0, 7 ) : '', $linhas );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			$txt   = '✅ Gravado: ' . $r['novos'] . ' novo(s)' . ( $r['confirmados'] ? ' e ' . $r['confirmados'] . ' previsto(s) confirmado(s)' : '' ) . ( ! empty( $r['transferencias'] ) ? ' e ' . $r['transferencias'] . ' transferência(s) entre suas contas' : '' ) . '.';
			$faixa = 'fatura_cartao' === $doc->dados['tipo_documento'] ? null : Carteiraok_Leitura::faixa_cartao( $cid, $r['ids'] );
			if ( $faixa ) {
				// Compra no cartão: dá para mudar de fatura logo depois de gravar, se o cartão fechar diferente.
				$d = strtolower( wp_generate_password( 8, false, false ) );
				set_transient( 'carteiraok_desfazer_' . $d, array( 'cid' => $cid, 'ids' => $r['ids'] ), 2 * DAY_IN_SECONDS );
				$k = self::guardar_mes( $cid, array( 'ids' => $r['ids'], 'desfazer' => $d ), 'd' . (int) $arg );
				self::enviar_botoes( $de, $txt . ' No cartão: ' . self::texto_fatura( $faixa[0], $faixa[1] ) . ".\n\nSe a sua fatura fechar diferente, toque em um dos botões (ou responda -1 / +1).", self::botoes_mes( $k, $d ) );
				return;
			}
			self::enviar_texto( $de, $txt . "\n\nSe algum grupo ficou errado, corrija em " . Carteiraok_Painel::url() . ' — da próxima vez eu acerto sozinho.' );
			return;
		}
		if ( in_array( $acao, array( 'pensim', 'penno', 'penja', 'pennada' ), true ) ) {
			Carteiraok_Pendencias::botao( $de, $cid, $uid, $acao, $arg );
			return;
		}
		if ( 'capok' === $acao || 'capno' === $acao ) {
			self::enviar_texto( $de, Carteiraok_Captura::botao( $cid, $acao, (int) $arg ) );
			return;
		}
		if ( 'capmais' === $acao ) {
			self::enviar_lista( $de, 'O que você quer ajustar?', 'Opções', array(
				'capg:' . (int) $arg    => array( 'Mudar categoria', 'grupo de conta' ),
				'capcart:' . (int) $arg => array( 'Trocar cartão', '' ),
				'capp:' . (int) $arg    => array( 'Parcelar', 'foi em 2x, 3x…' ),
				'capno:' . (int) $arg   => array( 'Apagar', 'não é meu / não aconteceu' ),
			) );
			return;
		}
		if ( 'capp' === $acao ) {
			$l = Carteiraok_Lancamentos::um( $cid, (int) $arg );
			if ( ! $l ) {
				self::enviar_texto( $de, 'Esse lançamento não existe mais. Veja no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			$opcoes = array();
			foreach ( array( 2, 3, 4, 5, 6, 7, 8, 10, 12 ) as $n ) {
				$opcoes[ 'cappn:' . (int) $l->id . ':' . $n ] = array( $n . 'x', Carteiraok_Util::moeda( intdiv( (int) $l->valor_centavos, $n ) ) . ' por mês' );
			}
			self::enviar_lista( $de, 'Em quantas vezes foi ' . $l->descricao . ' (' . Carteiraok_Util::moeda( abs( (int) $l->valor_centavos ) ) . ")?\n\nOutro número? Responda, por exemplo, 9x.", 'Escolher', $opcoes );
			return;
		}
		if ( 'cappn' === $acao ) {
			list( $lid, $n ) = array_pad( explode( ':', $arg, 2 ), 2, '0' );
			$r = Carteiraok_Captura::parcelar( $cid, (int) $lid, (int) $n );
			self::enviar_texto( $de, is_wp_error( $r ) ? $r->get_error_message() : $r[1] );
			return;
		}
		if ( 'capg' === $acao ) {
			$l = Carteiraok_Lancamentos::um( $cid, (int) $arg );
			if ( ! $l ) {
				self::enviar_texto( $de, 'Esse lançamento não existe mais. Veja no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			self::perguntar_grupo( $de, $cid, $l );
			return;
		}
		if ( 'datok' === $acao || 'dathoje' === $acao || 'datno' === $acao ) {
			$chave = 'carteiraok_data_' . preg_replace( '/[^a-z0-9]/', '', $arg );
			$p     = get_transient( $chave );
			if ( ! is_array( $p ) || (int) $p['cid'] !== $cid || (int) $p['uid'] !== $uid ) {
				self::enviar_texto( $de, 'Essa pergunta já foi respondida ou expirou. Mande a compra de novo, com a data.' );
				return;
			}
			delete_transient( $chave );
			if ( 'datno' === $acao ) {
				self::enviar_texto( $de, 'Combinado, não lancei nada.' );
				return;
			}
			$r = $p['r'];
			if ( 'dathoje' === $acao ) {
				foreach ( $p['estranhas'] as $k ) {
					$r['lancamentos'][ $k ]['data'] = Carteiraok_Util::agora( 'Y-m-d' );
				}
			}
			self::processar( $de, $cid, $uid, $r, false );
			return;
		}
		if ( 'apgsim' === $acao || 'apgnao' === $acao ) {
			Carteiraok_Assistente::botao_apagar( $de, $cid, $uid, $acao, $arg );
			return;
		}
		if ( 'esq' === $acao ) {
			Carteiraok_Categorias::apagar_nota( $cid, (int) $arg );
			self::enviar_texto( $de, '🧽 Esqueci essa regra.' );
			return;
		}
		if ( 'capgs' === $acao ) {
			list( $lid, $g ) = array_pad( explode( ':', $arg, 2 ), 2, '0' );
			$r = Carteiraok_Captura::mudar_grupo( $cid, (int) $lid, (int) $g );
			self::enviar_texto( $de, is_wp_error( $r ) ? $r->get_error_message() : $r );
			return;
		}
		if ( 'capcart' === $acao ) {
			$l = Carteiraok_Lancamentos::um( $cid, (int) $arg );
			if ( ! $l ) {
				self::enviar_texto( $de, 'Esse lançamento não existe mais. Veja no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			$opcoes = array();
			foreach ( Carteiraok_Captura::opcoes_cartao( $cid, $uid, (int) $l->meio_id ) as $mid => $o ) {
				$opcoes[ 'capm:' . (int) $l->id . ':' . $mid ] = $o;
			}
			if ( ! $opcoes ) {
				self::enviar_texto( $de, 'Não há outro cartão cadastrado. Edite no painel: ' . Carteiraok_Painel::url( array( 'aba' => 'editar', 'id' => (int) $l->id ) ) );
				return;
			}
			self::enviar_lista( $de, 'Em qual cartão foi ' . $l->descricao . ' (' . Carteiraok_Util::moeda( abs( (int) $l->valor_centavos ) ) . ')?', 'Escolher cartão', $opcoes );
			return;
		}
		if ( 'capm' === $acao ) {
			list( $lid, $meio ) = array_pad( explode( ':', $arg, 2 ), 2, '0' );
			$r = Carteiraok_Captura::trocar_cartao( $cid, $uid, (int) $lid, (int) $meio );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			if ( Carteiraok_Leitura::faixa_cartao( $cid, array( (int) $lid ) ) ) {
				self::enviar_botoes( $de, $r, self::botoes_mes( self::guardar_mes( $cid, array( 'ids' => array( (int) $lid ) ) ) ) );
				return;
			}
			self::enviar_texto( $de, $r );
			return;
		}
		if ( 'mes' === $acao ) {
			list( $n, $k ) = array_pad( explode( ':', $arg, 2 ), 2, '' );
			self::mudar_mes( $de, $cid, max( -2, min( 2, (int) $n ) ), $k );
			return;
		}
		if ( 'meiol' === $acao ) {
			list( $lid, $meio ) = array_pad( explode( ':', $arg, 2 ), 2, '0' );
			$r = Carteiraok_Rapido::definir_meio( $cid, (int) $lid, (int) $meio );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			if ( Carteiraok_Leitura::faixa_cartao( $cid, array( (int) $lid ) ) ) {
				self::enviar_botoes( $de, $r, self::botoes_mes( self::guardar_mes( $cid, array( 'ids' => array( (int) $lid ) ) ) ) );
				return;
			}
			self::enviar_texto( $de, $r );
			return;
		}
		if ( 'parte' === $acao ) {
			list( $doc_id, $n, $meio ) = array_pad( explode( ':', $arg, 3 ), 3, '0' );
			$r = Carteiraok_Leitura::escolher_meio_parte( $cid, (int) $doc_id, (int) $n, (int) $meio );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			self::resumo_leitura( $de, $cid, (int) $doc_id, '👍 Anotado: ' . self::nome_meio( $cid, (int) $meio ) . ".\n\n" );
			return;
		}
		if ( 'descartar' === $acao ) {
			Carteiraok_Leitura::descartar( $cid, (int) $arg );
			self::enviar_texto( $de, 'Descartado. Nada foi lançado.' );
			return;
		}
		if ( 'agenda' === $acao ) {
			self::agenda( $de, $cid, $uid );
			return;
		}
		if ( 'pago' === $acao ) {
			$l = Carteiraok_Lancamentos::um( $cid, (int) $arg );
			if ( ! $l ) {
				self::enviar_texto( $de, 'Não achei essa conta. Veja no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			if ( 'previsto' !== $l->status ) {
				self::enviar_texto( $de, '✅ ' . $l->descricao . ' (' . Carteiraok_Util::moeda( (int) $l->valor_centavos ) . ') já estava marcada como paga.' );
				return;
			}
			self::perguntar_meio( $de, $cid, $l, (int) $l->valor_centavos, Carteiraok_Util::agora( 'Y-m-d' ) );
			return;
		}
		if ( 'pagoem' === $acao || 'outra' === $acao ) {
			list( $k, $meio ) = array_pad( explode( ':', $arg, 2 ), 2, '0' );
			$chave = 'carteiraok_pagar_' . preg_replace( '/[^a-z0-9]/', '', $k );
			$p     = get_transient( $chave );
			if ( ! is_array( $p ) || (int) $p['cid'] !== $cid ) {
				self::enviar_texto( $de, 'Essa pergunta já foi respondida ou expirou. Confira no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			delete_transient( $chave );
			if ( 'outra' === $acao ) {
				$g = $p['novo'] ? Carteiraok_Rapido::gravar( $cid, $uid, array( $p['novo'] ) ) : array( 'ids' => array() );
				if ( ! $g['ids'] ) {
					self::enviar_texto( $de, 'Não consegui lançar agora. Tente de novo em instantes.' );
					return;
				}
				$d = strtolower( wp_generate_password( 8, false, false ) );
				set_transient( 'carteiraok_desfazer_' . $d, array( 'cid' => $cid, 'ids' => $g['ids'] ), 2 * DAY_IN_SECONDS );
				self::enviar_botoes( $de, $g['texto'], array( 'desfazer:' . $d => 'Desfazer' ) );
				return;
			}
			$antes = Carteiraok_Lancamentos::pagar_previsto( $cid, (int) $p['id'], (int) $p['valor'], (int) $meio, $p['data'] );
			if ( is_wp_error( $antes ) ) {
				self::enviar_texto( $de, $antes->get_error_message() );
				return;
			}
			$d = strtolower( wp_generate_password( 8, false, false ) );
			set_transient( 'carteiraok_desfazer_' . $d, array( 'cid' => $cid, 'ids' => array(), 'voltar' => array( (int) $p['id'] => $antes ) ), 2 * DAY_IN_SECONDS );
			self::enviar_botoes( $de, self::texto_pago( $cid, (int) $p['id'], $antes ), array( 'desfazer:' . $d => 'Desfazer' ) );
			return;
		}
		if ( 'desfazer' === $acao ) {
			$chave = 'carteiraok_desfazer_' . preg_replace( '/[^a-z0-9]/', '', $arg );
			$d     = get_transient( $chave );
			if ( ! is_array( $d ) || (int) $d['cid'] !== $cid ) {
				self::enviar_texto( $de, 'Não dá mais para desfazer por aqui. Apague no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			if ( ! empty( $d['assistente'] ) ) {
				$ok = Carteiraok_Assistente::desfazer( $cid, $d );
				if ( is_wp_error( $ok ) ) {
					self::enviar_texto( $de, $ok->get_error_message() );
					return;
				}
			}
			foreach ( (array) $d['ids'] as $lid ) {
				Carteiraok_Lancamentos::apagar( $cid, (int) $lid );
			}
			foreach ( (array) ( $d['transf'] ?? array() ) as $tid ) {
				Carteiraok_Transferencias::apagar( $cid, (int) $tid );
			}
			foreach ( (array) ( $d['voltar'] ?? array() ) as $lid => $antes ) {
				Carteiraok_Lancamentos::voltar( $cid, (int) $lid, (array) $antes ); // conta paga volta a ficar prevista
			}
			delete_transient( $chave );
			self::enviar_texto( $de, '↩️ Desfeito.' );
			return;
		}
		self::enviar_texto( $de, self::ajuda( $uid ) );
	}
}
