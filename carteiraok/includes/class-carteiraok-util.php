<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Configurações e funções de apoio.
 */
class Carteiraok_Util {

	const OPCAO = 'carteiraok_config';

	/** Configurações com valores padrão. Chaves de API ficam só no banco. */
	public static function config( $chave = null ) {
		$padrao = array(
			'gemini_chave'        => '',
			'gemini_modelo_leve'  => '',
			'gemini_modelo_pdf'   => '',
			'whatsapp_token'      => '',
			'whatsapp_phone_id'   => '',
			'whatsapp_app_secret' => '',
			'whatsapp_verify'     => '',
			'whatsapp_api'        => 'v23.0',
			'whatsapp_modelo_agenda' => 'carteiraok_agenda', // modelo aprovado na Meta para o aviso do dia
			'whatsapp_modelo_idioma' => 'pt_BR',
			'avisos_ligados'      => 1, // aviso do dia (WhatsApp ou e-mail) para quem tem algo vencendo
			'whatsapp_ligado'     => 0, // liga o robô do WhatsApp (precisa de token, ID do número e chave secreta do app)
			'captura_ligada'      => 1, // compras e Pix capturados do celular (Atalhos do iPhone / MacroDroid), cada pessoa com a sua chave
			'local_permitido'     => 1, // módulo Localização (OwnTracks); cada pessoa liga o seu, desligado por padrão
			'mcp_ligado'          => 1, // conector dos assistentes de IA (MCP + login OAuth ou chave); cada pessoa liga o seu
			'whatsapp_numero'     => '5571936185107', // número do robô, para o link "abrir a conversa" da Ajuda
			'telegram_token'      => '',
			'telegram_chat'       => '',
			'ia_leituras_dia'     => 30, // leituras de arquivo por carteira por dia (0 = sem limite)
			'ia_frases_dia'       => 200, // frases e áudios (WhatsApp) por carteira por dia (0 = sem limite)
			'max_membros'         => 2, // pessoas que lançam na mesma carteira
			'pagina_painel_id'    => 0,
			'pagina_entrar_id'    => 0,
			'pagina_inicio_id'    => 0,
			'pagina_termos_id'    => 0,
			'pagina_privacidade_id' => 0,
		);
		$salvo  = get_option( self::OPCAO, array() );
		$config = wp_parse_args( is_array( $salvo ) ? $salvo : array(), $padrao );
		if ( null === $chave ) {
			return $config;
		}
		return isset( $config[ $chave ] ) ? $config[ $chave ] : null;
	}

	/**
	 * Entrega a resposta ao navegador agora e continua trabalhando por trás.
	 * Testado na Hostinger (02/12/2026): o processo segue vivo ~120 s depois disso.
	 */
	public static function seguir_por_tras() {
		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 150 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( function_exists( 'session_write_close' ) ) {
			session_write_close();
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		} elseif ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
	}

	public static function salvar_config( array $novos ) {
		update_option( self::OPCAO, array_merge( self::config(), $novos ), false );
	}

	/** Fuso de todo o plugin: horário de Brasília, independente do WordPress. */
	public static function fuso() {
		return new DateTimeZone( 'America/Bahia' );
	}

	public static function agora( $formato = 'Y-m-d H:i:s' ) {
		$dt = new DateTime( 'now', self::fuso() );
		return $dt->format( $formato );
	}

	public static function apenas_digitos( $valor ) {
		return preg_replace( '/\D+/', '', (string) $valor );
	}

	/** Só os 4 últimos dígitos de um cartão ou conta (nunca guardamos o número completo). */
	public static function final4( $valor ) {
		$d = self::apenas_digitos( $valor );
		return strlen( $d ) >= 4 ? substr( $d, -4 ) : '';
	}

	/**
	 * Converte "1.234,56", "1234.56", "R$ 80" ou 80 em centavos (inteiro).
	 * Dinheiro nunca é guardado em ponto flutuante.
	 */
	public static function para_centavos( $valor ) {
		if ( is_int( $valor ) ) {
			return $valor * 100;
		}
		$t   = trim( str_replace( array( 'R$', ' ', "\xc2\xa0" ), '', (string) $valor ) );
		$neg = ( '' !== $t && ( '-' === $t[0] || '(' === $t[0] ) );
		$t   = preg_replace( '/[^\d,\.]/', '', $t );
		if ( '' === $t ) {
			return 0;
		}
		$ult_virgula = strrpos( $t, ',' );
		$ult_ponto   = strrpos( $t, '.' );
		if ( false !== $ult_virgula && ( false === $ult_ponto || $ult_virgula > $ult_ponto ) ) {
			// Formato brasileiro: ponto separa milhar, vírgula separa centavos.
			$t = str_replace( '.', '', $t );
			$t = str_replace( ',', '.', $t );
		} elseif ( false !== $ult_ponto && ( substr_count( $t, '.' ) > 1 || preg_match( '/^\d{1,3}\.\d{3}$/', $t ) ) ) {
			$t = str_replace( '.', '', $t ); // "1.234.567" ou "1.234": ponto de milhar, sem centavos
		} else {
			$t = str_replace( ',', '', $t );
		}
		$partes   = explode( '.', $t, 2 );
		$reais    = (int) $partes[0];
		$centavos = isset( $partes[1] ) ? (int) str_pad( substr( $partes[1], 0, 2 ), 2, '0' ) : 0;
		$total    = $reais * 100 + $centavos;
		return $neg ? -$total : $total;
	}

	/** Centavos para "R$ 1.234,56". */
	public static function moeda( $centavos ) {
		$c   = (int) $centavos;
		$sin = $c < 0 ? '-' : '';
		$c   = abs( $c );
		return $sin . 'R$ ' . number_format( intdiv( $c, 100 ), 0, ',', '.' ) . ',' . str_pad( (string) ( $c % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/** Primeiro dia do mês ("2026-12-01") a partir de qualquer data. */
	public static function mes( $data ) {
		$ts = strtotime( (string) $data );
		return $ts ? gmdate( 'Y-m-01', $ts ) : null;
	}

	/**
	 * Lê o "Até" de uma conta que repete e devolve o mês final "AAAA-MM-01" (ou null se não entendeu).
	 * Aceita "2030-12", "12/2030" e, contando a partir do primeiro mês: "60", "60x", "60 parcelas"
	 * (parcelas, respeitando de quanto em quanto tempo repete) e "60 meses" (meses corridos).
	 */
	public static function fim_da_fixa( $texto, $inicio, $passo = 1 ) {
		$t = trim( mb_strtolower( (string) $texto ) );
		$passo = max( 1, (int) $passo );
		if ( preg_match( '/^(\d{4})-(\d{1,2})(?:-\d{1,2})?$/', $t, $m ) && (int) $m[2] >= 1 && (int) $m[2] <= 12 ) {
			return sprintf( '%04d-%02d-01', $m[1], $m[2] );
		}
		if ( preg_match( '#^(\d{1,2})\s*[/.-]\s*(\d{4})$#', $t, $m ) && (int) $m[1] >= 1 && (int) $m[1] <= 12 ) {
			return sprintf( '%04d-%02d-01', $m[2], $m[1] );
		}
		if ( preg_match( '/^(\d{1,3})\s*(m[eê]s(?:es)?|parcelas?|vezes|x)?$/u', $t, $m ) ) {
			$n = (int) $m[1];
			$mes_corrido = isset( $m[2] ) && 0 === strpos( $m[2], 'm' );
			if ( $n < 1 || $n > ( $mes_corrido ? 240 : 120 ) ) {
				return null;
			}
			return self::somar_meses( $inicio, $mes_corrido ? $n - 1 : ( $n - 1 ) * $passo );
		}
		return null;
	}

	/** Soma N meses a um mês "AAAA-MM-01". */
	public static function somar_meses( $mes, $n ) {
		$dt = DateTime::createFromFormat( '!Y-m-d', (string) $mes, self::fuso() );
		if ( ! $dt ) {
			return null;
		}
		$dt->modify( ( $n >= 0 ? '+' : '' ) . (int) $n . ' months' );
		return $dt->format( 'Y-m-01' );
	}

	/**
	 * Em qual fatura cai uma compra no cartão: compras até o dia de fechamento
	 * entram na fatura que vence neste mês ou no próximo, conforme os dias do cartão.
	 * Devolve o mês de vencimento da fatura ("AAAA-MM-01").
	 */
	public static function mes_fatura( $data_compra, $dia_fechamento, $dia_vencimento ) {
		$ts = strtotime( (string) $data_compra );
		if ( ! $ts ) {
			return null;
		}
		$dia     = (int) gmdate( 'j', $ts );
		$mes     = gmdate( 'Y-m-01', $ts );
		$fech    = max( 1, min( 31, (int) $dia_fechamento ) );
		$venc    = max( 1, min( 31, (int) $dia_vencimento ) );
		// Depois do fechamento, a compra vai para o ciclo seguinte.
		$ciclo   = $dia > $fech ? self::somar_meses( $mes, 1 ) : $mes;
		// Se o vencimento é antes do fechamento no calendário (ex.: fecha 28, vence 5), a fatura vence no mês seguinte ao ciclo.
		return $venc <= $fech ? self::somar_meses( $ciclo, 1 ) : $ciclo;
	}
}
