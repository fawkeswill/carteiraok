<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aviso de manutenção programada da hospedagem (Hostinger) no painel do cliente.
 *
 * A Hostinger publica as manutenções na página de status (statuspage.hostinger.com, Atlassian Statuspage),
 * com uma consulta pública em JSON que funciona mesmo quando a página fica fora do ar. A lista é de TODOS os
 * clientes deles (registros de domínio, VPS, outros países); aqui fica só o que atinge o nosso servidor,
 * descoberto pelo nome da máquina (ex.: us-phx-web1137 = hospedagem compartilhada nos EUA, Phoenix).
 *
 * Lembretes no painel: 7 dias antes, 2 dias antes, 1 dia antes e no dia (horário de Brasília); manutenção
 * anunciada em cima da hora aparece também no dia em que foi descoberta. Durante a janela: "em andamento".
 *
 * Quando o banco de dados cai (como na manutenção de 07/12/2026), o WordPress não consegue nem abrir o plugin:
 * por isso o plugin copia uma página própria para wp-content/db-error.php, que o WordPress mostra no lugar do
 * "Error establishing a database connection", e grava as manutenções em wp-content/manutencao-hospedagem.json
 * para essa página dizer até que horas vai.
 */
class Carteiraok_Manutencao {

	const API       = 'https://statuspage.hostinger.com/api/v2/scheduled-maintenances.json';
	const OPCAO     = 'carteiraok_manutencoes';
	const GANCHO    = 'carteiraok_manutencao_buscar';
	const LEMBRETES = array( 7, 2, 1, 0 );
	const ARQ_JSON  = 'manutencao-hospedagem.json';
	const MARCA_PAG = 'carteiraok-db-error'; // marca na página db-error.php: só trocamos a página se ela for nossa

	public static function iniciar() {
		add_action( self::GANCHO, array( __CLASS__, 'atualizar' ) );
		add_action( 'init', array( __CLASS__, 'preparar' ) );
	}

	/** Agenda a busca (duas vezes ao dia) e instala/atualiza a página de "banco fora do ar". */
	public static function preparar() {
		if ( ! wp_next_scheduled( self::GANCHO ) ) {
			wp_schedule_event( time() + 60, 'twicedaily', self::GANCHO );
		}
		if ( get_option( 'carteiraok_db_error_versao' ) !== CARTEIRAOK_VERSION ) {
			self::instalar_pagina();
			update_option( 'carteiraok_db_error_versao', CARTEIRAOK_VERSION, false );
		}
	}

	private static function instalar_pagina() {
		$destino = WP_CONTENT_DIR . '/db-error.php';
		$origem  = CARTEIRAOK_DIR . 'public/pagina-sem-banco.php';
		if ( file_exists( $destino ) && false === strpos( (string) file_get_contents( $destino ), self::MARCA_PAG ) ) { // phpcs:ignore
			return; // alguém pôs uma página própria: não mexe
		}
		@copy( $origem, $destino ); // phpcs:ignore
	}

	/** Busca de novo se a última busca tem mais de 6 horas (sem esperar: roda no WP-Cron da mesma visita). */
	public static function atualizar_se_preciso( $agora_mesmo = false ) {
		$o = get_option( self::OPCAO );
		if ( is_array( $o ) && ! empty( $o['em'] ) && $o['em'] > time() - 6 * HOUR_IN_SECONDS ) {
			return;
		}
		if ( $agora_mesmo ) {
			self::atualizar();
		} elseif ( ! get_transient( 'carteiraok_manut_pedida' ) ) {
			set_transient( 'carteiraok_manut_pedida', 1, 10 * MINUTE_IN_SECONDS );
			wp_schedule_single_event( time(), self::GANCHO, array( 'avulsa' ) );
		}
	}

	/** Nome curto do servidor (ex.: us-phx-web1137). */
	public static function servidor() {
		return strtolower( (string) strtok( (string) gethostname(), '.' ) );
	}

	/** Palavras da região do servidor, como a Hostinger escreve (us → North America / United States). */
	private static function regiao( $servidor ) {
		$mapa = array(
			'us' => array( 'north america', 'united states', 'usa' ),
			'br' => array( 'brazil', 'brasil' ),
			'nl' => array( 'europe', 'netherlands' ),
			'uk' => array( 'europe', 'united kingdom' ),
			'lt' => array( 'europe', 'lithuania' ),
			'fr' => array( 'europe', 'france' ),
			'de' => array( 'europe', 'germany' ),
			'in' => array( 'asia', 'india' ),
			'sg' => array( 'asia', 'singapore' ),
			'my' => array( 'asia', 'malaysia' ),
			'id' => array( 'asia', 'indonesia' ),
		);
		$p = (string) strtok( $servidor, '-' );
		return $mapa[ $p ] ?? array();
	}

	/**
	 * A manutenção atinge o nosso servidor? 'certa', 'possivel' (alguns servidores da nossa região) ou '' (não).
	 * Público para teste: classificar( texto, 'us-phx-web1137' ).
	 */
	public static function classificar( $texto, $servidor ) {
		$t = ' ' . strtolower( preg_replace( '/\s+/', ' ', (string) $texto ) ) . ' ';
		if ( false !== strpos( $t, 'registry' ) ) {
			return ''; // registro de domínio (.com, .org...): não derruba o site
		}
		$num = preg_match( '/web(\d+)/', $servidor, $m ) ? $m[1] : '';
		if ( ( '' !== $num && preg_match( '/\bweb' . $num . '\b/', $t ) ) || false !== strpos( $t, $servidor ) ) {
			return 'certa';
		}
		// Outra máquina citada pelo nome (web1749, node297, us-1509, pve...): não é a nossa.
		if ( preg_match( '/\b(web\d+|node\d+|[a-z]{2}-\d{2,}|[a-z]{2}-[a-z0-9]+-(web|pve|srv)[\w-]*)\b/', $t ) ) {
			return '';
		}
		$de_site = preg_match( '/website|shared|web hosting|cloud and agency/', $t );
		if ( ! $de_site ) {
			return ''; // só VPS, 1-click apps, e-mail...
		}
		$todas = array( 'north america', 'united states', 'usa', 'brazil', 'europe', 'asia', 'india', 'singapore', 'malaysia', 'indonesia', 'netherlands', 'united kingdom', 'lithuania', 'france', 'germany' );
		$cita  = array_filter( $todas, function ( $r ) use ( $t ) {
			return false !== strpos( $t, $r );
		} );
		if ( ! $cita ) {
			return preg_match( '/shared|all (our )?(web )?hosting/', $t ) ? 'certa' : '';
		}
		if ( ! array_intersect( $cita, self::regiao( $servidor ) ) ) {
			return '';
		}
		return preg_match( '/some servers|alguns servidores/', $t ) ? 'possivel' : 'certa';
	}

	/** Lê a página de status da Hostinger e guarda só o que nos atinge e ainda não terminou. */
	public static function atualizar() {
		$r = wp_remote_get( self::API, array( 'timeout' => 10 ) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return false;
		}
		$d = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( ! is_array( $d ) || ! isset( $d['scheduled_maintenances'] ) ) {
			return false;
		}
		$antes    = get_option( self::OPCAO );
		$vistos   = array();
		foreach ( (array) ( $antes['lista'] ?? array() ) as $m ) {
			$vistos[ $m['id'] ] = $m['visto_em'];
		}
		$servidor = self::servidor();
		$lista    = array();
		foreach ( (array) $d['scheduled_maintenances'] as $m ) {
			$fim = strtotime( (string) ( $m['scheduled_until'] ?? '' ) );
			$ini = strtotime( (string) ( $m['scheduled_for'] ?? '' ) );
			if ( ! $ini || ! $fim || $fim < time() || in_array( $m['status'] ?? '', array( 'completed' ), true ) ) {
				continue;
			}
			$texto = (string) ( $m['name'] ?? '' );
			foreach ( (array) ( $m['incident_updates'] ?? array() ) as $u ) {
				$texto .= ' ' . (string) ( $u['body'] ?? '' );
			}
			$certeza = self::classificar( $texto, $servidor );
			if ( '' === $certeza ) {
				continue;
			}
			$id      = sanitize_key( (string) ( $m['id'] ?? md5( $texto ) ) );
			$lista[] = array(
				'id'       => $id,
				'nome'     => sanitize_text_field( (string) ( $m['name'] ?? '' ) ),
				'inicio'   => $ini,
				'fim'      => $fim,
				'certeza'  => $certeza,
				'visto_em' => $vistos[ $id ] ?? time(),
			);
		}
		usort( $lista, function ( $a, $b ) {
			return $a['inicio'] - $b['inicio'];
		} );
		update_option( self::OPCAO, array( 'em' => time(), 'servidor' => $servidor, 'lista' => $lista ), true );
		// Para a página de "banco fora do ar", que não consegue ler o banco.
		@file_put_contents( WP_CONTENT_DIR . '/' . self::ARQ_JSON, wp_json_encode( array_map( function ( $m ) { // phpcs:ignore
			return array( 'inicio' => $m['inicio'], 'fim' => $m['fim'] );
		}, $lista ) ) );
		return $lista;
	}

	/** Dia (AAAA-MM-DD) de um horário, em Brasília. */
	private static function dia( $ts ) {
		return wp_date( 'Y-m-d', $ts, new DateTimeZone( 'America/Bahia' ) );
	}

	/** Hora "5h" ou "7h30", em Brasília. */
	private static function hora( $ts ) {
		$h = wp_date( 'G\hi', $ts, new DateTimeZone( 'America/Bahia' ) );
		return preg_replace( '/h00$/', 'h', $h );
	}

	/**
	 * O aviso que vale agora, ou null: [ 'id', 'quando' (agora|hoje|amanha|dias), 'dias', 'texto' ].
	 * $agora e $lista só para teste.
	 */
	public static function aviso( $agora = null, $lista = null ) {
		$agora = $agora ? $agora : time();
		if ( null === $lista ) {
			$o     = get_option( self::OPCAO );
			$lista = (array) ( $o['lista'] ?? array() );
		}
		$hoje = new DateTime( self::dia( $agora ) );
		foreach ( $lista as $m ) {
			if ( $m['fim'] <= $agora ) {
				continue;
			}
			$dias = (int) $hoje->diff( new DateTime( self::dia( $m['inicio'] ) ) )->format( '%r%a' );
			$novo = self::dia( (int) $m['visto_em'] ) === self::dia( $agora ) && $dias > 0 && $dias < 7;
			if ( $m['inicio'] > $agora && ! in_array( $dias, self::LEMBRETES, true ) && ! $novo ) {
				continue;
			}
			$semana = array( 'domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado' );
			$data   = $semana[ (int) wp_date( 'w', $m['inicio'], new DateTimeZone( 'America/Bahia' ) ) ] . ', ' . wp_date( 'd/m', $m['inicio'], new DateTimeZone( 'America/Bahia' ) );
			$fim_dt = self::dia( $m['fim'] ) !== self::dia( $m['inicio'] ) ? ' de ' . wp_date( 'd/m', $m['fim'], new DateTimeZone( 'America/Bahia' ) ) : '';
			$janela = 'das ' . self::hora( $m['inicio'] ) . ' às ' . self::hora( $m['fim'] ) . $fim_dt . ' (horário de Brasília)';
			$pode   = 'possivel' === $m['certeza'] ? 'pode passar por manutenção' : 'passa por manutenção programada';
			if ( $m['inicio'] <= $agora ) {
				return array(
					'id'     => $m['id'],
					'quando' => 'agora',
					'dias'   => 0,
					'texto'  => 'Manutenção da nossa hospedagem em andamento até as ' . self::hora( $m['fim'] ) . $fim_dt . ' (horário de Brasília). Se alguma tela não carregar, espere alguns minutos e tente de novo. Seus dados estão seguros.',
				);
			}
			$quando = 0 === $dias ? 'Hoje' : ( 1 === $dias ? 'Amanhã' : 'Daqui a ' . $dias . ' dias' );
			return array(
				'id'     => $m['id'],
				'quando' => 0 === $dias ? 'hoje' : ( 1 === $dias ? 'amanha' : 'dias' ),
				'dias'   => $dias,
				'texto'  => $quando . ' (' . $data . '), ' . $janela . ', a nossa hospedagem ' . $pode . '. O Carteiraok pode ficar fora do ar por alguns minutos nesse período. Seus dados ficam guardados com segurança.',
			);
		}
		return null;
	}

	/** Faixa no topo do painel. "Entendi" esconde até o próximo lembrete (guarda no navegador). */
	public static function faixa() {
		self::atualizar_se_preciso();
		$a = self::aviso();
		if ( ! $a ) {
			return '';
		}
		$chave = 'carteiraok-manut-' . $a['id'] . '-' . $a['quando'] . '-' . $a['dias'];
		return '<div class="cok-manutencao' . ( 'agora' === $a['quando'] ? ' cok-manutencao-agora' : '' ) . '" data-chave="' . esc_attr( $chave ) . '" role="status">'
			. '<span aria-hidden="true">🔧</span><p>' . esc_html( $a['texto'] ) . '</p>'
			. '<button type="button" class="cok-manutencao-ok">Entendi</button></div>'
			. '<script>(function(){var d=document.currentScript.previousElementSibling,k=d.getAttribute("data-chave");try{if(localStorage.getItem(k)){d.hidden=true;}}catch(e){}d.querySelector("button").addEventListener("click",function(){d.hidden=true;try{localStorage.setItem(k,"1");}catch(e){}});})();</script>';
	}
}
