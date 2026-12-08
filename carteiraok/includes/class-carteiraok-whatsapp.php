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

	public static function enviar_texto( $para, $texto ) {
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
			return self::enviar_texto( $para, $texto ); // sem botões, ao menos a mensagem chega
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

		if ( 'interactive' === $tipo || 'button' === $tipo ) {
			$id = (string) ( $m['interactive']['button_reply']['id'] ?? ( $m['button']['payload'] ?? '' ) );
			self::botao( $de, $cid, $uid, $id );
			return;
		}
		if ( 'document' === $tipo || 'image' === $tipo ) {
			self::arquivo( $de, $cid, $uid, (array) $m[ $tipo ] );
			return;
		}
		if ( 'audio' === $tipo || 'voice' === $tipo ) {
			$midia = self::baixar_midia( (string) ( $m[ $tipo ]['id'] ?? '' ) );
			if ( is_wp_error( $midia ) ) {
				self::enviar_texto( $de, 'Não consegui ouvir o áudio. Tente de novo ou escreva, por exemplo: posto 120 no itaú.' );
				return;
			}
			self::frase( $de, $cid, $uid, '', $midia );
			return;
		}
		if ( 'text' === $tipo ) {
			$texto = trim( (string) ( $m['text']['body'] ?? '' ) );
			$norm  = remove_accents( mb_strtolower( $texto ) );
			if ( preg_match( '/^(resumo|saldo|extrato|como estou|quanto gastei)\b/', $norm ) ) {
				self::enviar_texto( $de, Carteiraok_Rapido::resumo_texto( $cid ) );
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
			self::frase( $de, $cid, $uid, $texto );
			return;
		}
		self::enviar_texto( $de, 'Por aqui eu entendo texto, áudio, foto e PDF. Mande "ajuda" para ver exemplos.' );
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
			. "☀️ *bom dia:* o que vence hoje e amanhã (todo dia de manhã eu também aviso sozinho)\n"
			. "📊 *resumo:* como está o mês\n\n"
			. 'Tudo aparece em ' . Carteiraok_Painel::url();
	}

	/** Texto ou áudio → lança na hora → botão Desfazer. */
	private static function frase( $de, $cid, $uid, $texto, $audio = null ) {
		$r = Carteiraok_Rapido::interpretar( $cid, $uid, $texto, $audio );
		if ( is_wp_error( $r ) ) {
			self::enviar_texto( $de, $r->get_error_message() );
			return;
		}
		if ( 'resumo' === $r['intencao'] ) {
			self::enviar_texto( $de, Carteiraok_Rapido::resumo_texto( $cid ) );
			return;
		}
		if ( 'ajuda' === $r['intencao'] || ( ! $r['lancamentos'] && 'outro' === $r['intencao'] && ! $r['pergunta'] ) ) {
			self::enviar_texto( $de, self::ajuda( $uid ) );
			return;
		}
		if ( ! $r['entendi'] || ! $r['lancamentos'] ) {
			self::enviar_texto( $de, $r['pergunta'] ? $r['pergunta'] : 'Não entendi o valor. Tente assim: posto 120 no itaú.' );
			return;
		}
		$g = Carteiraok_Rapido::gravar( $cid, $uid, $r['lancamentos'] );
		if ( ! $g['ids'] ) {
			self::enviar_texto( $de, 'Não consegui lançar agora. Tente de novo em instantes.' );
			return;
		}
		$chave = strtolower( wp_generate_password( 8, false, false ) );
		set_transient( 'carteiraok_desfazer_' . $chave, array( 'cid' => $cid, 'ids' => $g['ids'] ), 2 * DAY_IN_SECONDS );
		$txt = ( $r['transcricao'] ? '🎤 "' . $r['transcricao'] . "\"\n\n" : '' ) . $g['texto'];
		self::enviar_botoes( $de, $txt, array( 'desfazer:' . $chave => 'Desfazer' ) );
	}

	/** Foto ou PDF → leitura → resumo com "Gravar tudo" ou link para conferir. */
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
		$doc  = Carteiraok_Leitura::documento( $cid, $doc_id );
		$conf = Carteiraok_Leitura::linhas_conferencia( $cid, $doc );
		$d    = $doc->dados;
		$nomes = array( 'fatura_cartao' => 'fatura do cartão', 'nota_fiscal' => 'nota fiscal', 'comprovante' => 'comprovante', 'extrato_bancario' => 'extrato', 'outro' => 'documento' );
		$marcados = 0;
		$soma     = 0;
		$ja       = 0;
		foreach ( $conf['linhas'] as $l ) {
			if ( $l['incluir'] && ! $l['existe']['id'] ) {
				$marcados++;
				$soma += Carteiraok_Leitura::sinal( $l['tipo'] ) * $l['valor'];
			} elseif ( $l['existe']['id'] && '' === $l['suspeito'] ) {
				$ja++;
			}
		}
		$s = $conf['somas'];
		$meio = '';
		foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
			if ( (int) $m->id === (int) $conf['meio_id'] ) {
				$meio = $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' );
			}
		}
		$link = Carteiraok_Painel::url( array( 'aba' => 'conferir', 'doc' => $doc_id ) );
		$txt  = 'Li a ' . $nomes[ $d['tipo_documento'] ] . ( $d['emissor'] ? ' (' . $d['emissor'] . ')' : '' ) . ":\n"
			. '• ' . $marcados . ' lançamento' . ( 1 === $marcados ? '' : 's' ) . ' novo' . ( 1 === $marcados ? '' : 's' ) . ': ' . Carteiraok_Util::moeda( $soma ) . "\n"
			. ( $ja ? '• ' . $ja . ' já estava' . ( 1 === $ja ? '' : 'm' ) . " lançado(s) ou previsto(s)\n" : '' )
			. ( $meio ? '• Cartão/conta: ' . $meio . "\n" : '' )
			. ( $s['confere'] ? '• Total do PDF: ' . Carteiraok_Util::moeda( $s['total'] ) . ( abs( $s['diferenca'] ) <= 1 ? ' ✓ bateu com a soma' : ' ⚠️ a soma deu ' . Carteiraok_Util::moeda( $s['total'] - $s['diferenca'] ) . ' (diferença de ' . Carteiraok_Util::moeda( abs( $s['diferenca'] ) ) . ')' ) . "\n" : '' )
			. ( $s['repetidos'] ? '• Deixei de fora ' . $s['repetidos'] . ( 1 === $s['repetidos'] ? ' item que parece repetido' : ' itens que parecem repetidos' ) . ' (seção de parcelados); dá para incluir pelo link' . "\n" : '' )
			. "\nConferir item por item: " . $link;
		$precisa_meio = in_array( $d['tipo_documento'], array( 'fatura_cartao', 'extrato_bancario' ), true ) && ! $conf['meio_id'];
		if ( $precisa_meio ) {
			self::enviar_texto( $de, $txt . "\n\n⚠️ Não achei esse cartão/conta nos seus cadastros. Abra o link, escolha o cartão e grave por lá." );
			return;
		}
		self::enviar_botoes( $de, $txt, array( 'gravar:' . $doc_id => 'Gravar tudo', 'descartar:' . $doc_id => 'Descartar' ) );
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
					$linhas[ $n ] = array( 'incluir' => 1 );
				}
			}
			$r = Carteiraok_Leitura::gravar( $cid, $uid, (int) $arg, (int) $conf['meio_id'], $conf['competencia'] ? substr( $conf['competencia'], 0, 7 ) : '', $linhas );
			if ( is_wp_error( $r ) ) {
				self::enviar_texto( $de, $r->get_error_message() );
				return;
			}
			self::enviar_texto( $de, '✅ Gravado: ' . $r['novos'] . ' novo(s)' . ( $r['confirmados'] ? ' e ' . $r['confirmados'] . ' previsto(s) confirmado(s)' : '' ) . ".\n\nSe algum grupo ficou errado, corrija em " . Carteiraok_Painel::url() . ' — da próxima vez eu acerto sozinho.' );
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
			if ( 'previsto' === $l->status ) {
				Carteiraok_Lancamentos::confirmar( $cid, (int) $l->id );
			}
			self::enviar_texto( $de, '✅ ' . $l->descricao . ' (' . Carteiraok_Util::moeda( (int) $l->valor_centavos ) . ') marcada como paga.' );
			return;
		}
		if ( 'desfazer' === $acao ) {
			$chave = 'carteiraok_desfazer_' . preg_replace( '/[^a-z0-9]/', '', $arg );
			$d     = get_transient( $chave );
			if ( ! is_array( $d ) || (int) $d['cid'] !== $cid ) {
				self::enviar_texto( $de, 'Não dá mais para desfazer por aqui. Apague no painel: ' . Carteiraok_Painel::url() );
				return;
			}
			foreach ( (array) $d['ids'] as $lid ) {
				Carteiraok_Lancamentos::apagar( $cid, (int) $lid );
			}
			delete_transient( $chave );
			self::enviar_texto( $de, '↩️ Desfeito.' );
			return;
		}
		self::enviar_texto( $de, self::ajuda( $uid ) );
	}
}
