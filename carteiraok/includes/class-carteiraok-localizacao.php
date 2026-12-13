<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Localização (PROJETO-MCP-Localizacao.md, 0.32.0): o app OwnTracks do celular manda a posição para
 * POST /wp-json/carteiraok/v1/localizacao (modo HTTP, usuário e senha próprios, diferentes do login do Claude).
 *
 * Por pessoa e desligado por padrão (user meta carteiraok_local_ligado). Desligado: a rota responde [] sem gravar
 * e as ferramentas de localização somem do conector. Desligar não apaga o histórico; apagar é um botão à parte.
 * Retenção: pontos mais velhos que o prazo da pessoa (padrão 90 dias) são apagados uma vez por dia.
 * Endereço pelas coordenadas: Nominatim (OpenStreetMap), no máximo 1 consulta por segundo e cache de 30 dias
 * por posição arredondada em 4 casas. Coordenadas nunca vão para o log.
 */
class Carteiraok_Localizacao {

	const META_LIGADO   = 'carteiraok_local_ligado';
	const META_USUARIO  = 'carteiraok_local_usuario';
	const META_SENHA    = 'carteiraok_local_senha';
	const META_RETENCAO = 'carteiraok_local_retencao';
	const PRECISAO_MAX  = 200;   // metros: ponto pior que isso é descartado
	const POR_DIA       = 3000;  // pontos por pessoa por dia (o modo "Move" manda ~1 por segundo em movimento)
	const VELHA_MIN     = 30;    // minutos: posição mais velha que isso é "desatualizada"
	const RAIO_PARADA   = 150;   // metros
	const UA            = 'CarteiraOK/1.0 (+https://carteiraok.com.br)';

	public static function iniciar() {
		add_action( 'rest_api_init', array( __CLASS__, 'rotas' ) );
		// O WordPress tenta ler Basic Auth como "senha de aplicativo" e recusa o pedido inteiro se o usuário não existe.
		add_filter( 'application_password_is_api_request', array( __CLASS__, 'nao_e_senha_de_app' ) );
	}

	public static function nao_e_senha_de_app( $sim ) {
		return false !== strpos( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), 'carteiraok/v1/localizacao' ) ? false : $sim; // phpcs:ignore
	}

	public static function url() {
		return rest_url( 'carteiraok/v1/localizacao' );
	}

	public static function permitido() {
		return (bool) Carteiraok_Util::config( 'local_permitido' );
	}

	public static function ligado( $uid ) {
		return self::permitido() && $uid && '1' === (string) get_user_meta( (int) $uid, self::META_LIGADO, true );
	}

	public static function ligar( $uid, $sim ) {
		update_user_meta( (int) $uid, self::META_LIGADO, $sim ? '1' : '0' );
	}

	public static function retencao( $uid ) {
		$d = (int) get_user_meta( (int) $uid, self::META_RETENCAO, true );
		return $d >= 1 && $d <= 365 ? $d : 90;
	}

	/* ---------------- Credencial do OwnTracks ---------------- */

	private static function hash( $s ) {
		return hash_hmac( 'sha256', (string) $s, wp_salt( 'auth' ) );
	}

	/** Usuário (fixo por pessoa) e senha nova. Só o hash da senha fica guardado; a senha aparece uma vez. */
	public static function nova_senha( $uid ) {
		$usuario = 'cok' . (int) $uid;
		$senha   = wp_generate_password( 20, false, false );
		update_user_meta( (int) $uid, self::META_USUARIO, $usuario );
		update_user_meta( (int) $uid, self::META_SENHA, self::hash( $senha ) );
		return array( $usuario, $senha );
	}

	public static function tem_senha( $uid ) {
		return '' !== (string) get_user_meta( (int) $uid, self::META_SENHA, true );
	}

	/** Quem mandou, pelo Basic Auth (ou ?u=&p= na URL, se a hospedagem engolir o cabeçalho). */
	private static function dono( WP_REST_Request $req ) {
		$u    = '';
		$s    = '';
		$auth = (string) $req->get_header( 'authorization' );
		if ( '' === $auth && ! empty( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			$auth = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION']; // phpcs:ignore
		}
		if ( 0 === stripos( $auth, 'Basic ' ) ) {
			$par = base64_decode( trim( substr( $auth, 6 ) ), true );
			if ( false !== $par && false !== strpos( $par, ':' ) ) {
				list( $u, $s ) = explode( ':', $par, 2 );
			}
		} elseif ( ! empty( $_SERVER['PHP_AUTH_USER'] ) ) {
			$u = (string) $_SERVER['PHP_AUTH_USER']; // phpcs:ignore
			$s = (string) ( $_SERVER['PHP_AUTH_PW'] ?? '' ); // phpcs:ignore
		} elseif ( $req->get_param( 'u' ) ) {
			$u = (string) $req->get_param( 'u' );
			$s = (string) $req->get_param( 'p' );
		}
		if ( ! preg_match( '/^cok(\d+)$/', $u, $m ) || '' === $s ) {
			return 0;
		}
		$uid  = (int) $m[1];
		$hash = (string) get_user_meta( $uid, self::META_SENHA, true );
		return '' !== $hash && hash_equals( $hash, self::hash( $s ) ) ? $uid : 0;
	}

	/* ---------------- Recebimento ---------------- */

	public static function rotas() {
		register_rest_route( 'carteiraok/v1', '/localizacao', array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => array( __CLASS__, 'rota' ),
		) );
	}

	public static function rota( WP_REST_Request $req ) {
		nocache_headers();
		$uid = self::dono( $req );
		if ( ! $uid ) {
			$r = new WP_REST_Response( array( 'erro' => 'usuário ou senha errados' ), 401 );
			$r->header( 'WWW-Authenticate', 'Basic realm="Carteira OK"' );
			return $r;
		}
		$vazio = new WP_REST_Response( array(), 200 ); // o OwnTracks quer um JSON válido, senão reenvia
		if ( ! self::ligado( $uid ) ) {
			return $vazio;
		}
		$cid = Carteiraok_Carteira::da_pessoa( $uid );
		if ( ! $cid ) {
			return $vazio;
		}
		$corpo = json_decode( (string) $req->get_body(), true );
		$msgs  = is_array( $corpo ) && isset( $corpo[0] ) ? $corpo : array( $corpo );
		foreach ( array_slice( $msgs, 0, 50 ) as $m ) {
			try {
				$pos = self::gravar( $cid, $uid, (array) $m );
				if ( $pos ) {
					Carteiraok_Pendencias::ao_receber( $cid, $uid, $pos );
				}
			} catch ( Throwable $e ) {
				Carteiraok_Log::aviso( 'Localização: erro ao receber (' . get_class( $e ) . ').' ); // sem coordenadas
			}
		}
		return $vazio;
	}

	/** Grava uma mensagem "location". Devolve a posição gravada (objeto) ou null. */
	public static function gravar( $cid, $uid, array $m ) {
		global $wpdb;
		if ( 'location' !== ( $m['_type'] ?? '' ) || ! isset( $m['lat'], $m['lon'], $m['tst'] ) ) {
			return null;
		}
		$lat = (float) $m['lat'];
		$lon = (float) $m['lon'];
		$tst = (int) $m['tst'];
		$acc = isset( $m['acc'] ) ? (int) $m['acc'] : null;
		if ( abs( $lat ) > 90 || abs( $lon ) > 180 || ( 0.0 === $lat && 0.0 === $lon ) || ( null !== $acc && $acc > self::PRECISAO_MAX ) ) {
			return null;
		}
		if ( $tst < time() - 30 * DAY_IN_SECONDS || $tst > time() + HOUR_IN_SECONDS ) {
			return null;
		}
		$t   = Carteiraok_DB::tabela( 'posicoes' );
		$utc = gmdate( 'Y-m-d H:i:s', $tst );
		if ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE user_id = %d AND registrado_em = %s LIMIT 1", $uid, $utc ) ) ) { // phpcs:ignore
			return null; // o app reenviou
		}
		$conta = 'carteiraok_local_n_' . (int) $uid . '_' . gmdate( 'Ymd' );
		$n     = (int) get_transient( $conta );
		if ( $n >= self::POR_DIA ) {
			return null;
		}
		set_transient( $conta, $n + 1, DAY_IN_SECONDS );
		$linha = array(
			'carteira_id'   => (int) $cid,
			'user_id'       => (int) $uid,
			'lat'           => round( $lat, 6 ),
			'lon'           => round( $lon, 6 ),
			'precisao'      => null === $acc ? null : max( 0, min( 65535, $acc ) ),
			'velocidade'    => isset( $m['vel'] ) ? max( 0, min( 65535, (int) $m['vel'] ) ) : null,
			'bateria'       => isset( $m['batt'] ) ? max( 0, min( 100, (int) $m['batt'] ) ) : null,
			'registrado_em' => $utc,
			'recebido_em'   => gmdate( 'Y-m-d H:i:s' ),
		);
		$wpdb->insert( $t, $linha );
		self::reter_se_preciso();
		return (object) array_merge( $linha, array( 'id' => (int) $wpdb->insert_id ) );
	}

	/* ---------------- Leitura ---------------- */

	public static function ultima( $uid ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'posicoes' ) . ' WHERE user_id = %d ORDER BY registrado_em DESC LIMIT 1', $uid ) );
	}

	/** Pontos da pessoa entre dois momentos UTC, em ordem. */
	public static function pontos( $uid, $de_utc, $ate_utc, $limite = 20000 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT lat, lon, precisao, registrado_em FROM ' . Carteiraok_DB::tabela( 'posicoes' ) . ' WHERE user_id = %d AND registrado_em BETWEEN %s AND %s ORDER BY registrado_em LIMIT %d',
			$uid, $de_utc, $ate_utc, $limite
		) );
	}

	/** "AAAA-MM-DD HH:MM:SS" UTC → horário de Salvador. */
	public static function bahia( $utc, $formato = 'd/m/Y H:i' ) {
		$d = new DateTime( $utc, new DateTimeZone( 'UTC' ) );
		$d->setTimezone( new DateTimeZone( 'America/Bahia' ) );
		return $d->format( $formato );
	}

	/** Dia em Salvador (AAAA-MM-DD) → [início UTC, fim UTC]. */
	public static function dia_utc( $dia ) {
		$i = new DateTime( $dia . ' 00:00:00', new DateTimeZone( 'America/Bahia' ) );
		$f = new DateTime( $dia . ' 23:59:59', new DateTimeZone( 'America/Bahia' ) );
		$i->setTimezone( new DateTimeZone( 'UTC' ) );
		$f->setTimezone( new DateTimeZone( 'UTC' ) );
		return array( $i->format( 'Y-m-d H:i:s' ), $f->format( 'Y-m-d H:i:s' ) );
	}

	/** Distância em metros (haversine). */
	public static function distancia( $lat1, $lon1, $lat2, $lon2 ) {
		$r  = 6371000;
		$p1 = deg2rad( (float) $lat1 );
		$p2 = deg2rad( (float) $lat2 );
		$dp = $p2 - $p1;
		$dl = deg2rad( (float) $lon2 - (float) $lon1 );
		$a  = sin( $dp / 2 ) ** 2 + cos( $p1 ) * cos( $p2 ) * sin( $dl / 2 ) ** 2;
		return (int) round( 2 * $r * atan2( sqrt( $a ), sqrt( 1 - $a ) ) );
	}

	/**
	 * Paradas: pontos seguidos a até 150 m do primeiro do grupo. Vale como parada se ficou 5 min ou mais
	 * (entre o primeiro e o último ponto do grupo) ou se o próximo ponto só veio 10 min depois (no modo que
	 * economiza bateria o celular quase não manda nada enquanto está parado).
	 * @return array de [lat, lon, chegada_utc, saida_utc, saida_aprox(bool)]
	 */
	public static function paradas( array $pts ) {
		$grupos = array();
		$g      = null;
		foreach ( $pts as $p ) {
			if ( $g && self::distancia( $g['lat'], $g['lon'], $p->lat, $p->lon ) <= self::RAIO_PARADA ) {
				$g['fim'] = $p->registrado_em;
				continue;
			}
			if ( $g ) {
				$g['prox'] = $p->registrado_em;
				$grupos[]  = $g;
			}
			$g = array( 'lat' => (float) $p->lat, 'lon' => (float) $p->lon, 'ini' => $p->registrado_em, 'fim' => $p->registrado_em, 'prox' => null );
		}
		if ( $g ) {
			$grupos[] = $g;
		}
		$out = array();
		foreach ( $grupos as $x ) {
			$ficou = strtotime( $x['fim'] ) - strtotime( $x['ini'] );
			$gap   = $x['prox'] ? strtotime( $x['prox'] ) - strtotime( $x['fim'] ) : 0;
			if ( $ficou >= 5 * MINUTE_IN_SECONDS ) {
				$out[] = array( $x['lat'], $x['lon'], $x['ini'], $x['fim'], false );
			} elseif ( $gap >= 10 * MINUTE_IN_SECONDS ) {
				$out[] = array( $x['lat'], $x['lon'], $x['ini'], $x['prox'], true );
			} elseif ( ! $x['prox'] && $x === end( $grupos ) && count( $grupos ) > 1 ) {
				$out[] = array( $x['lat'], $x['lon'], $x['ini'], null, false ); // onde está agora
			}
		}
		return $out;
	}

	/* ---------------- Endereço (Nominatim) ---------------- */

	private static function nominatim( $caminho, array $q ) {
		// 1 consulta por segundo no site inteiro (política de uso do OpenStreetMap).
		for ( $i = 0; $i < 3 && get_transient( 'carteiraok_nominatim_trava' ); $i++ ) {
			usleep( 1100000 );
		}
		set_transient( 'carteiraok_nominatim_trava', 1, 2 );
		$r = wp_remote_get( 'https://nominatim.openstreetmap.org/' . $caminho . '?' . http_build_query( $q ), array(
			'timeout' => 6,
			'headers' => array( 'User-Agent' => self::UA, 'Accept-Language' => 'pt-BR' ),
		) );
		if ( is_wp_error( $r ) || 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			return null;
		}
		return json_decode( wp_remote_retrieve_body( $r ), true );
	}

	/** Endereço aproximado: [texto, rua, bairro, cidade] ou null. */
	public static function endereco( $lat, $lon ) {
		$k = 'carteiraok_geo_' . md5( sprintf( '%.4f,%.4f', $lat, $lon ) );
		$c = get_transient( $k );
		if ( is_array( $c ) ) {
			return $c ?: null;
		}
		$j = self::nominatim( 'reverse', array( 'format' => 'jsonv2', 'lat' => sprintf( '%.6f', $lat ), 'lon' => sprintf( '%.6f', $lon ), 'zoom' => 18, 'addressdetails' => 1 ) );
		if ( ! is_array( $j ) || empty( $j['address'] ) ) {
			set_transient( $k, array(), HOUR_IN_SECONDS );
			return null;
		}
		$a      = $j['address'];
		$rua    = trim( ( $a['road'] ?? ( $a['pedestrian'] ?? '' ) ) . ( ! empty( $a['house_number'] ) ? ', ' . $a['house_number'] : '' ) );
		$bairro = $a['suburb'] ?? ( $a['neighbourhood'] ?? ( $a['quarter'] ?? '' ) );
		$cidade = $a['city'] ?? ( $a['town'] ?? ( $a['village'] ?? ( $a['municipality'] ?? '' ) ) );
		$lugar  = $j['name'] ?? '';
		$texto  = implode( ' · ', array_filter( array( $lugar && $lugar !== ( $a['road'] ?? '' ) ? $lugar : '', $rua, $bairro, $cidade . ( ! empty( $a['state'] ) ? ' - ' . $a['state'] : '' ) ) ) );
		$out    = array( 'texto' => $texto, 'rua' => $rua, 'bairro' => $bairro, 'cidade' => $cidade );
		set_transient( $k, $out, 30 * DAY_IN_SECONDS );
		return $out;
	}

	/** Endereço em texto → [lat, lon, nome] ou null. Perto da última posição, se houver. */
	public static function coordenadas( $texto, $perto = null ) {
		$texto = trim( (string) $texto );
		if ( '' === $texto ) {
			return null;
		}
		$k = 'carteiraok_geob_' . md5( mb_strtolower( $texto ) . ( $perto ? sprintf( '%.1f,%.1f', $perto->lat, $perto->lon ) : '' ) );
		$c = get_transient( $k );
		if ( is_array( $c ) ) {
			return $c ?: null;
		}
		$q = array( 'format' => 'jsonv2', 'q' => $texto, 'countrycodes' => 'br', 'limit' => 1 );
		if ( $perto ) {
			$q['viewbox'] = sprintf( '%.4f,%.4f,%.4f,%.4f', $perto->lon - 0.5, $perto->lat + 0.5, $perto->lon + 0.5, $perto->lat - 0.5 );
		}
		$j = self::nominatim( 'search', $q );
		if ( empty( $j[0]['lat'] ) ) {
			set_transient( $k, array(), HOUR_IN_SECONDS );
			return null;
		}
		$out = array( (float) $j[0]['lat'], (float) $j[0]['lon'], (string) ( $j[0]['display_name'] ?? $texto ) );
		set_transient( $k, $out, 30 * DAY_IN_SECONDS );
		return $out;
	}

	/* ---------------- Retenção e apagar ---------------- */

	/** Uma vez por dia (no primeiro ponto recebido do dia): apaga o que passou do prazo de cada pessoa. */
	public static function reter_se_preciso() {
		$hoje = gmdate( 'Y-m-d' );
		if ( get_option( 'carteiraok_local_retido' ) === $hoje ) {
			return;
		}
		update_option( 'carteiraok_local_retido', $hoje, false );
		self::reter();
	}

	public static function reter() {
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'posicoes' );
		foreach ( (array) $wpdb->get_col( "SELECT DISTINCT user_id FROM {$t}" ) as $uid ) { // phpcs:ignore
			$limite = gmdate( 'Y-m-d H:i:s', time() - self::retencao( $uid ) * DAY_IN_SECONDS );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE user_id = %d AND registrado_em < %s", $uid, $limite ) ); // phpcs:ignore
		}
	}

	/** Apaga o histórico da pessoa (tudo, ou de um dia até outro, datas de Salvador). Devolve quantos pontos. */
	public static function apagar( $uid, $de = '', $ate = '' ) {
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'posicoes' );
		if ( ! $de && ! $ate ) {
			return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE user_id = %d", $uid ) ); // phpcs:ignore
		}
		$i = $de ? self::dia_utc( $de )[0] : '1970-01-01 00:00:00';
		$f = $ate ? self::dia_utc( $ate )[1] : '2999-12-31 23:59:59';
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE user_id = %d AND registrado_em BETWEEN %s AND %s", $uid, $i, $f ) ); // phpcs:ignore
	}
}
