<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Google Gemini: escolha automática do modelo, chamada com resposta em JSON (responseSchema),
 * limite diário por carteira e registro de custo (tabela ia_uso).
 * A chave fica só em carteiraok_config; nunca em código ou log.
 */
class Carteiraok_IA {

	const BASE = 'https://generativelanguage.googleapis.com/v1beta';

	public static function ativa() {
		return '' !== trim( (string) Carteiraok_Util::config( 'gemini_chave' ) );
	}

	private static function chave() {
		return trim( (string) Carteiraok_Util::config( 'gemini_chave' ) );
	}

	/** Modelos do Gemini que aceitam generateContent. */
	public static function listar_modelos() {
		$r = wp_remote_get( self::BASE . '/models?pageSize=200', array(
			'timeout' => 20,
			'headers' => array( 'x-goog-api-key' => self::chave() ),
		) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$json = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return new WP_Error( 'gemini', $json['error']['message'] ?? ( 'HTTP ' . wp_remote_retrieve_response_code( $r ) ) );
		}
		$lista = array();
		foreach ( (array) ( $json['models'] ?? array() ) as $m ) {
			if ( in_array( 'generateContent', (array) ( $m['supportedGenerationMethods'] ?? array() ), true ) ) {
				$lista[] = preg_replace( '#^models/#', '', $m['name'] );
			}
		}
		return $lista;
	}

	/** Mesmo critério do Visaolance: flash (estável e mais novo) lê documentos; flash-lite faz o leve. */
	public static function escolher_modelos( array $lista ) {
		$candidatos = array_filter( $lista, function ( $m ) {
			return false !== strpos( $m, 'gemini' ) && false !== strpos( $m, 'flash' )
				&& ! preg_match( '/image|tts|audio|live|embedding|thinking|exp|computer|robotics|native/', $m );
		} );
		$versao = function ( $m ) {
			return preg_match( '/gemini-(\d+(?:\.\d+)?)/', $m, $x ) ? (float) $x[1] : 0;
		};
		usort( $candidatos, function ( $a, $b ) use ( $versao ) {
			$pa = false !== strpos( $a, 'preview' ) ? 1 : 0;
			$pb = false !== strpos( $b, 'preview' ) ? 1 : 0;
			if ( $pa !== $pb ) {
				return $pa - $pb;
			}
			return $versao( $b ) <=> $versao( $a );
		} );
		$leve = '';
		$pdf  = '';
		foreach ( $candidatos as $m ) {
			if ( ! $leve && false !== strpos( $m, 'flash-lite' ) ) {
				$leve = $m;
			}
			if ( ! $pdf && false === strpos( $m, 'lite' ) ) {
				$pdf = $m;
			}
		}
		// Preferidos por teste real (02/12/2026, fatura Nubank de 10 linhas): o 3.5-flash acertou tudo em 16–23 s;
		// o 3.8-flash levou de 7 a 126 s (passa do corte de ~60 s da hospedagem). Só troca se o preferido sumir.
		foreach ( array( 'pdf' => 'gemini-3.5-flash', 'leve' => 'gemini-3.5-flash-lite' ) as $papel => $preferido ) {
			if ( in_array( $preferido, $lista, true ) ) {
				${$papel} = $preferido;
			}
		}
		return array( 'leve' => $leve ? $leve : $pdf, 'pdf' => $pdf ? $pdf : $leve );
	}

	/** Detecta e grava os modelos. Devolve array leve/pdf ou WP_Error. */
	public static function detectar_modelos() {
		$lista = self::listar_modelos();
		if ( is_wp_error( $lista ) ) {
			return $lista;
		}
		$esc = self::escolher_modelos( $lista );
		Carteiraok_Util::salvar_config( array( 'gemini_modelo_leve' => $esc['leve'], 'gemini_modelo_pdf' => $esc['pdf'] ) );
		return $esc;
	}

	/** Frase e áudio (modelo leve, rápido e barato) contam num limite; leitura de arquivo, no outro. */
	const TIPOS_FRASE = array( 'texto', 'audio', 'conversa' );

	public static function eh_frase( $tipo ) {
		return in_array( (string) $tipo, self::TIPOS_FRASE, true );
	}

	/** Usos de hoje de uma carteira; $frase = true conta frases/áudios, false conta o resto (leituras), null tudo. */
	public static function usos_hoje( $carteira_id, $frase = null ) {
		global $wpdb;
		$sql  = 'SELECT COUNT(*) FROM ' . Carteiraok_DB::tabela( 'ia_uso' ) . ' WHERE carteira_id = %d AND criado_em >= %s';
		$args = array( $carteira_id, Carteiraok_Util::agora( 'Y-m-d 00:00:00' ) );
		if ( null !== $frase ) {
			$sql .= ' AND tipo ' . ( $frase ? '' : 'NOT ' ) . "IN ('" . implode( "','", self::TIPOS_FRASE ) . "')";
		}
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL
	}

	/**
	 * Chama o Gemini.
	 * @return array status ok|limite|erro, dados (JSON) ou mensagem.
	 */
	public static function gerar( $modelo, array $partes, array $esquema, $carteira_id, $user_id, $tipo, $timeout = 55 ) {
		if ( ! self::ativa() ) {
			return array( 'status' => 'erro', 'mensagem' => 'A leitura automática ainda não foi ligada (falta configurar a IA).' );
		}
		if ( ! $modelo ) {
			$esc = self::detectar_modelos();
			if ( is_wp_error( $esc ) ) {
				return array( 'status' => 'erro', 'mensagem' => 'Não consegui falar com a IA agora. Tente em alguns minutos.' );
			}
			$modelo = $esc['pdf'];
		}
		$frase  = self::eh_frase( $tipo );
		$limite = (int) Carteiraok_Util::config( $frase ? 'ia_frases_dia' : 'ia_leituras_dia' );
		if ( $limite > 0 && self::usos_hoje( $carteira_id, $frase ) >= $limite ) {
			return array( 'status' => 'limite', 'mensagem' => $frase
				? 'Você chegou ao limite de ' . $limite . ' mensagens por dia. Amanhã libera de novo; até lá, lance pelo painel.'
				: 'Você chegou ao limite de ' . $limite . ' leituras de arquivo por dia. Amanhã libera de novo.' );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $timeout + 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$corpo = array(
			'contents'         => array( array( 'role' => 'user', 'parts' => $partes ) ),
			'generationConfig' => array(
				'temperature'      => 0.1,
				'responseMimeType' => 'application/json',
				'responseSchema'   => $esquema,
			),
		);
		$inicio = microtime( true );
		$r      = wp_remote_post( self::BASE . '/models/' . rawurlencode( $modelo ) . ':generateContent', array(
			'timeout' => $timeout,
			'headers' => array(
				'Content-Type'   => 'application/json',
				'x-goog-api-key' => self::chave(),
			),
			'body'    => wp_json_encode( $corpo ),
		) );
		if ( is_wp_error( $r ) ) {
			Carteiraok_Log::aviso( 'IA: falha de conexão (' . $r->get_error_code() . ').' );
			return array( 'status' => 'erro', 'mensagem' => 'A leitura demorou demais ou a conexão caiu. Tente de novo; se o arquivo for grande, mande só as páginas com os lançamentos.' );
		}
		$codigo = (int) wp_remote_retrieve_response_code( $r );
		$json   = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( 200 === $codigo ) {
			self::registrar( $carteira_id, $user_id, $tipo, $modelo, (array) ( $json['usageMetadata'] ?? array() ), microtime( true ) - $inicio );
		}
		if ( 429 === $codigo ) {
			return array( 'status' => 'limite', 'mensagem' => 'A IA está com muitos pedidos agora. Tente em alguns minutos.' );
		}
		if ( 200 !== $codigo ) {
			Carteiraok_Log::erro( 'IA: Gemini HTTP ' . $codigo . ': ' . mb_substr( (string) ( $json['error']['message'] ?? '' ), 0, 200 ) );
			if ( 404 === $codigo ) {
				Carteiraok_Util::salvar_config( array( 'gemini_modelo_pdf' => '', 'gemini_modelo_leve' => '' ) ); // modelo saiu do ar: detecta de novo na próxima
			}
			return array( 'status' => 'erro', 'mensagem' => 'A IA não conseguiu ler agora. Tente de novo em alguns minutos.' );
		}
		$texto = '';
		foreach ( (array) ( $json['candidates'][0]['content']['parts'] ?? array() ) as $p ) {
			if ( isset( $p['text'] ) && empty( $p['thought'] ) ) {
				$texto .= $p['text'];
			}
		}
		$dados = json_decode( trim( $texto ), true );
		if ( null === $dados ) {
			return array( 'status' => 'erro', 'mensagem' => 'Não consegui entender este arquivo. Confira se ele abre normalmente e tente de novo.' );
		}
		return array( 'status' => 'ok', 'dados' => $dados );
	}

	/** Ainda cabe conversa hoje? (mesmo limite das frases) */
	public static function pode_conversar( $carteira_id ) {
		$limite = (int) Carteiraok_Util::config( 'ia_frases_dia' );
		return self::ativa() && ( $limite <= 0 || self::usos_hoje( $carteira_id, true ) < $limite );
	}

	/**
	 * Uma rodada de conversa com funções. $conteudos no formato da API; devolve o "content" do modelo como objeto
	 * (para voltar igual na rodada seguinte) ou WP_Error. Soma os tokens em $uso; quem chama registra no fim.
	 */
	public static function conversar( $sistema, array $conteudos, array $funcoes, $timeout, array &$uso ) {
		$modelo = (string) Carteiraok_Util::config( 'gemini_modelo_pdf' );
		if ( ! $modelo ) {
			$esc = self::detectar_modelos();
			if ( is_wp_error( $esc ) ) {
				return $esc;
			}
			$modelo = $esc['pdf'];
		}
		$uso['modelo'] = $modelo;
		$r = wp_remote_post( self::BASE . '/models/' . rawurlencode( $modelo ) . ':generateContent', array(
			'timeout' => $timeout,
			'headers' => array( 'Content-Type' => 'application/json', 'x-goog-api-key' => self::chave() ),
			'body'    => wp_json_encode( array(
				'systemInstruction' => array( 'parts' => array( array( 'text' => $sistema ) ) ),
				'contents'          => $conteudos,
				'tools'             => array( array( 'functionDeclarations' => $funcoes ) ),
				'generationConfig'  => array( 'temperature' => 0.2, 'thinkingConfig' => array( 'thinkingLevel' => 'low' ) ),
			) ),
		) );
		if ( is_wp_error( $r ) ) {
			Carteiraok_Log::aviso( 'IA (conversa): falha de conexão (' . $r->get_error_code() . ').' );
			return $r;
		}
		$codigo = (int) wp_remote_retrieve_response_code( $r );
		$json   = json_decode( wp_remote_retrieve_body( $r ) );
		if ( 200 !== $codigo ) {
			Carteiraok_Log::erro( 'IA (conversa): Gemini HTTP ' . $codigo . ': ' . mb_substr( (string) ( $json->error->message ?? '' ), 0, 200 ) );
			return new WP_Error( 'ia', 'HTTP ' . $codigo );
		}
		foreach ( array( 'promptTokenCount', 'candidatesTokenCount', 'thoughtsTokenCount' ) as $k ) {
			$uso[ $k ] = (int) ( $uso[ $k ] ?? 0 ) + (int) ( $json->usageMetadata->$k ?? 0 );
		}
		$c = $json->candidates[0]->content ?? null;
		return $c && ! empty( $c->parts ) ? $c : new WP_Error( 'ia', 'resposta vazia' );
	}

	public static function registrar_conversa( $carteira_id, $user_id, array $uso, $segundos ) {
		if ( ! empty( $uso['promptTokenCount'] ) ) {
			self::registrar( $carteira_id, $user_id, 'conversa', $uso['modelo'], $uso, $segundos );
		}
	}

	private static function registrar( $carteira_id, $user_id, $tipo, $modelo, array $uso, $segundos ) {
		global $wpdb;
		$wpdb->insert( Carteiraok_DB::tabela( 'ia_uso' ), array(
			'carteira_id'       => (int) $carteira_id,
			'user_id'           => (int) $user_id,
			'tipo'              => mb_substr( (string) $tipo, 0, 30 ),
			'modelo'            => mb_substr( (string) $modelo, 0, 60 ),
			'tokens_entrada'    => (int) ( $uso['promptTokenCount'] ?? 0 ),
			'tokens_saida'      => (int) ( $uso['candidatesTokenCount'] ?? 0 ),
			'tokens_pensamento' => (int) ( $uso['thoughtsTokenCount'] ?? 0 ),
			'segundos'          => round( $segundos, 1 ),
			'criado_em'         => Carteiraok_Util::agora(),
		) );
	}

	/** Resumo de uso para a tela do administrador: [ dias => [chamadas, entrada, saida] ]. */
	public static function uso_periodo( $dias = 30 ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare(
			'SELECT COUNT(*) AS chamadas, SUM(tokens_entrada) AS entrada, SUM(tokens_saida + tokens_pensamento) AS saida, AVG(segundos) AS media_seg
			 FROM ' . Carteiraok_DB::tabela( 'ia_uso' ) . ' WHERE criado_em >= %s',
			gmdate( 'Y-m-d H:i:s', strtotime( Carteiraok_Util::agora() ) - (int) $dias * DAY_IN_SECONDS )
		) );
	}
}
