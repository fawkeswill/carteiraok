<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pendências (PROJETO-MCP-Localizacao.md, seção 4.1, 0.32.0): quando o Claude indica um lugar onde a pessoa pode
 * gastar (posto, restaurante, loja, estacionamento...), ele grava uma pendência. Depois alguém pergunta
 * "gastou lá? quer registrar?":
 * - o próprio Claude, ao abrir a conversa (listar_pendencias) ou por tarefa agendada no app dele;
 * - o robô do WhatsApp: 40 min depois (ou antes, se a localização mostrar que a pessoa parou perto e saiu),
 *   de novo 3 h depois, e um resumo às 20h. Nunca no horário de silêncio (padrão 21h às 7h), só na janela
 *   grátis de 23 h (wa_ultima) e no máximo 2 perguntas por pendência antes do resumo.
 * Sem resposta em 48 h: "expirada" (lista de possíveis gastos não lançados em Minha conta).
 * Respostas: valor ("45 no Nubank") lança pelo fluxo normal de frases; "não gastei" descarta; "já registrei"
 * procura um lançamento parecido do mesmo dia e só fecha.
 */
class Carteiraok_Pendencias {

	const GANCHO       = 'carteiraok_pendencias';
	const META_SIL     = 'carteiraok_pend_silencio';   // "21-7"
	const META_WA      = 'carteiraok_pend_whatsapp';   // '0' = não perguntar pelo WhatsApp
	const META_RESUMO  = 'carteiraok_pend_resumo';     // dia do último resumo das 20h
	const PRIMEIRA_MIN = 40;
	const SEGUNDA_H    = 3;
	const EXPIRA_H     = 48;

	public static function iniciar() {
		add_filter( 'cron_schedules', array( __CLASS__, 'intervalo' ) );
		add_action( self::GANCHO, array( __CLASS__, 'rodar' ) );
		add_action( 'init', array( __CLASS__, 'agendar' ) );
	}

	public static function intervalo( $s ) {
		$s['carteiraok_5min'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'A cada 5 minutos (Carteiraok)' );
		return $s;
	}

	public static function agendar() {
		if ( ! wp_next_scheduled( self::GANCHO ) ) {
			wp_schedule_event( time() + 60, 'carteiraok_5min', self::GANCHO );
		}
	}

	private static function t() {
		return Carteiraok_DB::tabela( 'pendencias' );
	}

	private static function mais( $data, $segundos ) {
		return gmdate( 'Y-m-d H:i:s', strtotime( $data ) + $segundos );
	}

	/* ---------------- Gravar e consultar ---------------- */

	/** Categoria pelo tipo do lugar, entre as que a carteira tem (pelo nome). */
	public static function grupo_pelo_tipo( $cid, $texto ) {
		$n     = remove_accents( mb_strtolower( (string) $texto ) );
		$mapa  = array(
			'/posto|abastec|gasolina|etanol|combust/'                  => array( 'combustivel' ),
			'/estaciona/'                                              => array( 'estacionamento', 'automovel', 'transporte' ),
			'/oficina|mecanic|borrach|lava.?jato|autopeca/'            => array( 'manutencao', 'automovel' ),
			'/restaurante|lanchonete|pizzaria|hamburg|bar\b|cafe|almoc|jantar|lanche|sorvet/' => array( 'restaurante', 'lanche', 'alimentacao' ),
			'/supermercado|mercado|atacad|padaria|acougue|hortifruti|feira/' => array( 'supermercado', 'mercado', 'padaria', 'alimentacao' ),
			'/farmacia|drogaria/'                                      => array( 'farmacia', 'remedio', 'saude' ),
			'/construc|vidrac|ferragem|eletric|madeireira|tinta/'      => array( 'manutencao', 'reforma', 'moradia' ),
			'/pet ?shop|veterin/'                                      => array( 'pet', 'animais' ),
		);
		$folhas = array();
		foreach ( Carteiraok_Carteira::grupos( $cid, 'saida' ) as $g ) {
			foreach ( $g->filhos as $f ) {
				$folhas[ (int) $f->id ] = remove_accents( mb_strtolower( $f->nome ) );
			}
			$folhas[ (int) $g->id ] = remove_accents( mb_strtolower( $g->nome ) );
		}
		foreach ( $mapa as $re => $nomes ) {
			if ( ! preg_match( $re, $n ) ) {
				continue;
			}
			foreach ( $nomes as $nome ) {
				foreach ( $folhas as $id => $f ) {
					if ( false !== strpos( $f, $nome ) ) {
						return $id;
					}
				}
			}
		}
		return 0;
	}

	public static function criar( $cid, $uid, array $d ) {
		global $wpdb;
		$agora = Carteiraok_Util::agora();
		$wpdb->insert( self::t(), array(
			'carteira_id'     => (int) $cid,
			'user_id'         => (int) $uid,
			'tipo'            => mb_substr( sanitize_text_field( (string) ( $d['tipo'] ?? '' ) ), 0, 40 ),
			'estabelecimento' => mb_substr( sanitize_text_field( (string) ( $d['estabelecimento'] ?? '' ) ), 0, 120 ),
			'endereco'        => isset( $d['endereco'] ) && '' !== $d['endereco'] ? mb_substr( sanitize_text_field( (string) $d['endereco'] ), 0, 200 ) : null,
			'lat'             => isset( $d['lat'] ) && is_numeric( $d['lat'] ) ? round( (float) $d['lat'], 6 ) : null,
			'lon'             => isset( $d['lon'] ) && is_numeric( $d['lon'] ) ? round( (float) $d['lon'], 6 ) : null,
			'grupo_id'        => ! empty( $d['grupo_id'] ) ? (int) $d['grupo_id'] : null,
			'varios'          => ! empty( $d['varios'] ) ? 1 : 0,
			'status'          => 'aberta',
			'perguntas'       => 0,
			'proxima_em'      => self::mais( $agora, self::PRIMEIRA_MIN * MINUTE_IN_SECONDS ),
			'origem'          => in_array( $d['origem'] ?? '', array( 'claude', 'whatsapp', 'manual' ), true ) ? $d['origem'] : 'claude',
			'criado_em'       => $agora,
		) );
		return (int) $wpdb->insert_id;
	}

	public static function uma( $cid, $uid, $id, $aberta = true ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t() . ' WHERE id = %d AND carteira_id = %d AND user_id = %d' . ( $aberta ? " AND status = 'aberta'" : '' ), $id, $cid, $uid ) ); // phpcs:ignore
	}

	public static function abertas( $cid, $uid ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE carteira_id = %d AND user_id = %d AND status = 'aberta' ORDER BY criado_em", $cid, $uid ) );
	}

	/** Expiradas sem resposta: possíveis gastos não lançados. */
	public static function expiradas( $cid, $uid, $dias = 30 ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t() . " WHERE carteira_id = %d AND user_id = %d AND status = 'expirada' AND criado_em >= %s ORDER BY criado_em DESC LIMIT 30", $cid, $uid, self::mais( Carteiraok_Util::agora(), -$dias * DAY_IN_SECONDS ) ) );
	}

	/** status: lancada | descartada | expirada. $ids = lançamentos ligados. */
	public static function fechar( $cid, $pend, $status, array $ids = array() ) {
		global $wpdb;
		$antes = array_filter( array_map( 'intval', explode( ',', (string) $pend->lancamentos ) ) );
		$todos = array_values( array_unique( array_merge( $antes, array_map( 'intval', $ids ) ) ) );
		$wpdb->update( self::t(), array(
			'status'      => $status,
			'fechado_em'  => Carteiraok_Util::agora(),
			'proxima_em'  => null,
			'lancamentos' => $todos ? implode( ',', array_slice( $todos, 0, 30 ) ) : null,
		), array( 'id' => (int) $pend->id, 'carteira_id' => (int) $cid ) );
		if ( $ids ) {
			self::marcar_local( $cid, $ids, $pend );
		}
		delete_transient( 'carteiraok_pend_aguarda_' . (int) $pend->user_id );
	}

	/** Lugar com várias lojas: liga os lançamentos e deixa a pendência aberta para mais. */
	public static function juntar( $cid, $pend, array $ids ) {
		global $wpdb;
		$antes = array_filter( array_map( 'intval', explode( ',', (string) $pend->lancamentos ) ) );
		$todos = array_values( array_unique( array_merge( $antes, array_map( 'intval', $ids ) ) ) );
		$wpdb->update( self::t(), array( 'lancamentos' => implode( ',', array_slice( $todos, 0, 30 ) ), 'proxima_em' => null ), array( 'id' => (int) $pend->id, 'carteira_id' => (int) $cid ) );
		self::marcar_local( $cid, $ids, $pend );
	}

	/** Grava o local (nome, endereço, coordenadas) nos lançamentos. $l: objeto com estabelecimento/endereco/lat/lon. */
	public static function marcar_local( $cid, array $ids, $l ) {
		global $wpdb;
		$d = array_filter( array(
			'local_nome'     => isset( $l->estabelecimento ) && '' !== $l->estabelecimento ? mb_substr( (string) $l->estabelecimento, 0, 120 ) : null,
			'local_endereco' => isset( $l->endereco ) && '' !== (string) $l->endereco ? mb_substr( (string) $l->endereco, 0, 200 ) : null,
			'lat'            => isset( $l->lat ) && null !== $l->lat ? round( (float) $l->lat, 6 ) : null,
			'lon'            => isset( $l->lon ) && null !== $l->lon ? round( (float) $l->lon, 6 ) : null,
		), function ( $v ) {
			return null !== $v;
		} );
		if ( ! $d ) {
			return;
		}
		foreach ( array_map( 'intval', $ids ) as $id ) {
			$wpdb->update( Carteiraok_DB::tabela( 'lancamentos' ), $d, array( 'id' => $id, 'carteira_id' => (int) $cid ) );
		}
	}

	/** "Já registrei": lançamento de saída do mesmo dia (ou do seguinte) com nome parecido ou mesma categoria. */
	public static function ja_registrado( $cid, $pend ) {
		global $wpdb;
		$dia = substr( $pend->criado_em, 0, 10 );
		$ls  = $wpdb->get_results( $wpdb->prepare(
			'SELECT id, descricao, grupo_id, valor_centavos FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . " WHERE carteira_id = %d AND tipo = 'saida' AND data BETWEEN %s AND %s AND criado_em >= %s ORDER BY id DESC LIMIT 50",
			$cid, $dia, gmdate( 'Y-m-d', strtotime( $dia . ' 12:00:00 +1 day' ) ), self::mais( $pend->criado_em, -2 * HOUR_IN_SECONDS )
		) );
		$pal = array_filter( preg_split( '/\W+/u', remove_accents( mb_strtolower( $pend->estabelecimento ) ) ), function ( $p ) {
			return mb_strlen( $p ) >= 4 && ! in_array( $p, array( 'posto', 'loja', 'restaurante', 'mercado', 'farmacia', 'shopping', 'lanchonete' ), true );
		} );
		foreach ( $ls as $l ) {
			$d = remove_accents( mb_strtolower( $l->descricao ) );
			foreach ( $pal as $p ) {
				if ( false !== strpos( $d, $p ) ) {
					return $l;
				}
			}
		}
		foreach ( $ls as $l ) {
			if ( $pend->grupo_id && (int) $l->grupo_id === (int) $pend->grupo_id ) {
				return $l;
			}
		}
		return null;
	}

	/* ---------------- Perguntar ---------------- */

	public static function silencio( $uid, $agora = null ) {
		$s = (string) get_user_meta( (int) $uid, self::META_SIL, true );
		list( $ini, $fim ) = preg_match( '/^(\d{1,2})-(\d{1,2})$/', $s, $m ) ? array( (int) $m[1], (int) $m[2] ) : array( 21, 7 );
		$h = (int) substr( $agora ? $agora : Carteiraok_Util::agora(), 11, 2 );
		return $ini > $fim ? ( $h >= $ini || $h < $fim ) : ( $h >= $ini && $h < $fim );
	}

	public static function pelo_whatsapp( $uid ) {
		return '0' !== (string) get_user_meta( (int) $uid, self::META_WA, true );
	}

	/** Número de WhatsApp da pessoa, só se ela falou com o robô nas últimas 23 h (mensagem grátis). */
	public static function whatsapp_na_janela( $cid, $uid ) {
		if ( ! Carteiraok_WhatsApp::ligado() ) {
			return '';
		}
		foreach ( Carteiraok_Carteira::membros( $cid ) as $m ) {
			if ( (int) $m->user_id === (int) $uid && $m->whatsapp && $m->wa_ultima && strtotime( Carteiraok_Util::agora() ) - strtotime( $m->wa_ultima ) <= 23 * HOUR_IN_SECONDS ) {
				return $m->whatsapp;
			}
		}
		return '';
	}

	/** Manda a pergunta. Devolve true se saiu. */
	public static function perguntar( $pend ) {
		if ( ! self::pelo_whatsapp( $pend->user_id ) ) {
			return false;
		}
		$para = self::whatsapp_na_janela( (int) $pend->carteira_id, (int) $pend->user_id );
		if ( ! $para ) {
			return false;
		}
		$onde = '*' . $pend->estabelecimento . '*';
		$txt  = $pend->varios
			? '🛍️ Comprou alguma coisa no ' . $onde . '? Se sim, toque em *Sim* e me mande um gasto por mensagem (ex.: 89 de tênis no Nubank).'
			: '📍 Passou no ' . $onde . '? Gastou alguma coisa lá? Se sim, toque em *Sim* e me diga o valor e como pagou (ex.: 45 no Nubank).';
		Carteiraok_WhatsApp::enviar_botoes( $para, $txt, array(
			'pensim:' . (int) $pend->id => 'Sim, registrar',
			'penno:' . (int) $pend->id  => 'Não gastei',
			'penja:' . (int) $pend->id  => 'Já registrei',
		) );
		return true;
	}

	/** Relógio (a cada 5 min): expira, faz as 2 perguntas no tempo certo e o resumo das 20h. */
	public static function rodar() {
		global $wpdb;
		try {
			$t     = self::t();
			$agora = Carteiraok_Util::agora();
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'expirada', proxima_em = NULL, fechado_em = %s WHERE status = 'aberta' AND criado_em < %s", $agora, self::mais( $agora, -self::EXPIRA_H * HOUR_IN_SECONDS ) ) ); // phpcs:ignore
			$vez = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE status = 'aberta' AND perguntas < 2 AND proxima_em IS NOT NULL AND proxima_em <= %s ORDER BY proxima_em LIMIT 50", $agora ) ); // phpcs:ignore
			foreach ( $vez as $p ) {
				if ( self::silencio( $p->user_id, $agora ) ) {
					continue; // fica para depois do silêncio
				}
				self::perguntar( $p ); // fora da janela do WhatsApp conta do mesmo jeito: nada de pergunta atrasada depois
				$n = (int) $p->perguntas + 1;
				$wpdb->update( $t, array( 'perguntas' => $n, 'proxima_em' => 1 === $n ? self::mais( $agora, self::SEGUNDA_H * HOUR_IN_SECONDS ) : null ), array( 'id' => (int) $p->id ) );
			}
			if ( (int) substr( $agora, 11, 2 ) >= 20 ) {
				self::resumos( substr( $agora, 0, 10 ) );
			}
		} catch ( Throwable $e ) {
			Carteiraok_Log::aviso( 'Pendências: erro no relógio (' . get_class( $e ) . ').' );
		}
	}

	/** Resumo do dia (20h), uma vez por pessoa. */
	public static function resumos( $hoje ) {
		global $wpdb;
		$quem = $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT carteira_id, user_id FROM ' . self::t() . " WHERE status = 'aberta' AND criado_em >= %s", $hoje . ' 00:00:00' ) );
		foreach ( $quem as $q ) {
			if ( get_user_meta( (int) $q->user_id, self::META_RESUMO, true ) === $hoje || self::silencio( $q->user_id ) ) {
				continue;
			}
			update_user_meta( (int) $q->user_id, self::META_RESUMO, $hoje ); // antes de enviar: nunca 2 no dia
			self::enviar_resumo( (int) $q->carteira_id, (int) $q->user_id, $hoje );
		}
	}

	public static function enviar_resumo( $cid, $uid, $hoje ) {
		if ( ! self::pelo_whatsapp( $uid ) ) {
			return false;
		}
		$para = self::whatsapp_na_janela( $cid, $uid );
		$ps   = array_values( array_filter( self::abertas( $cid, $uid ), function ( $p ) use ( $hoje ) {
			return 0 === strpos( $p->criado_em, $hoje );
		} ) );
		if ( ! $para || ! $ps ) {
			return false;
		}
		$nomes = array_map( function ( $p ) {
			return $p->estabelecimento;
		}, $ps );
		$txt   = '🌙 Hoje ' . ( 1 === count( $ps ) ? 'ficou 1 pendência' : 'ficaram ' . count( $ps ) . ' pendências' ) . ': ' . implode( ', ', $nomes ) . '. Quer registrar?';
		if ( 1 === count( $ps ) ) {
			self::perguntar( $ps[0] );
			return true;
		}
		$op = array();
		foreach ( array_slice( $ps, 0, 9 ) as $p ) {
			$op[ 'pensim:' . (int) $p->id ] = array( $p->estabelecimento, 'Registrar um gasto aqui' );
		}
		$op[ 'pennada:' . $hoje ] = array( 'Não gastei em nenhum', 'Fecha todas as de hoje' );
		Carteiraok_WhatsApp::enviar_lista( $para, $txt, 'Ver pendências', $op );
		return true;
	}

	/**
	 * Posição nova chegou: se a pessoa parou perto de um lugar pendente (até 150 m) e agora está longe (mais de 300 m),
	 * pergunta já, sem esperar os 40 min.
	 */
	public static function ao_receber( $cid, $uid, $pos ) {
		global $wpdb;
		$ps = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::t() . " WHERE carteira_id = %d AND user_id = %d AND status = 'aberta' AND perguntas = 0 AND lat IS NOT NULL AND criado_em >= %s",
			$cid, $uid, self::mais( Carteiraok_Util::agora(), -6 * HOUR_IN_SECONDS )
		) );
		foreach ( $ps as $p ) {
			if ( Carteiraok_Localizacao::distancia( $p->lat, $p->lon, $pos->lat, $pos->lon ) <= 300 ) {
				continue;
			}
			$criado_utc = ( new DateTime( $p->criado_em, new DateTimeZone( 'America/Bahia' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			$perto      = null;
			foreach ( Carteiraok_Localizacao::pontos( $uid, $criado_utc, $pos->registrado_em, 2000 ) as $pt ) {
				if ( Carteiraok_Localizacao::distancia( $p->lat, $p->lon, $pt->lat, $pt->lon ) <= Carteiraok_Localizacao::RAIO_PARADA ) {
					$perto = $pt;
					break;
				}
			}
			if ( ! $perto || strtotime( $pos->registrado_em ) - strtotime( $perto->registrado_em ) < 5 * MINUTE_IN_SECONDS || self::silencio( $uid ) ) {
				continue;
			}
			self::perguntar( $p );
			$wpdb->update( self::t(), array( 'perguntas' => 1, 'proxima_em' => self::mais( Carteiraok_Util::agora(), self::SEGUNDA_H * HOUR_IN_SECONDS ) ), array( 'id' => (int) $p->id ) );
		}
	}

	/* ---------------- Respostas no WhatsApp ---------------- */

	public static function botao( $de, $cid, $uid, $acao, $arg ) {
		if ( 'pennada' === $acao ) {
			$n = 0;
			foreach ( self::abertas( $cid, $uid ) as $p ) {
				if ( 0 === strpos( $p->criado_em, (string) $arg ) ) {
					self::fechar( $cid, $p, 'descartada' );
					$n++;
				}
			}
			Carteiraok_WhatsApp::enviar_texto( $de, $n ? '👍 Anotado: nada gasto ' . ( $n > 1 ? 'nesses ' . $n . ' lugares' : 'lá' ) . '.' : 'Não há pendências abertas de hoje.' );
			return;
		}
		$p = self::uma( $cid, $uid, (int) $arg );
		if ( ! $p ) {
			Carteiraok_WhatsApp::enviar_texto( $de, 'Essa pendência já foi resolvida.' );
			return;
		}
		if ( 'penno' === $acao ) {
			self::fechar( $cid, $p, 'descartada' );
			Carteiraok_WhatsApp::enviar_texto( $de, '👍 Anotado: nada gasto no ' . $p->estabelecimento . '.' );
			return;
		}
		if ( 'penja' === $acao ) {
			self::responder_ja( $de, $cid, $uid, $p );
			return;
		}
		set_transient( 'carteiraok_pend_aguarda_' . (int) $uid, (int) $p->id, 3 * HOUR_IN_SECONDS );
		Carteiraok_WhatsApp::enviar_texto( $de, $p->varios ? 'Pode mandar: um gasto por mensagem (ex.: 89 de tênis no Nubank). Quando terminar, é só parar.' : 'Quanto foi e como pagou? Ex.: *45 no Nubank* (ou "não gastei").' );
	}

	private static function responder_ja( $de, $cid, $uid, $p ) {
		$l = self::ja_registrado( $cid, $p );
		if ( $l ) {
			self::fechar( $cid, $p, 'lancada', array( (int) $l->id ) );
			Carteiraok_WhatsApp::enviar_texto( $de, '✅ Achei: ' . $l->descricao . ' ' . Carteiraok_Util::moeda( abs( (int) $l->valor_centavos ) ) . '. Pendência do ' . $p->estabelecimento . ' fechada.' );
			return;
		}
		set_transient( 'carteiraok_pend_aguarda_' . (int) $uid, (int) $p->id, 3 * HOUR_IN_SECONDS );
		Carteiraok_WhatsApp::enviar_texto( $de, 'Não achei nenhum lançamento de hoje parecido com ' . $p->estabelecimento . '. Me manda o valor e como pagou que eu lanço (ou "não gastei").' );
	}

	/**
	 * Texto que chega enquanto o robô espera a resposta de uma pendência.
	 * @return true (já respondido), objeto da pendência (lançar a frase e ligar a ela) ou null (segue normal).
	 */
	public static function texto_aguardado( $de, $cid, $uid, $norm ) {
		$pid = (int) get_transient( 'carteiraok_pend_aguarda_' . (int) $uid );
		if ( ! $pid ) {
			return null;
		}
		$p = self::uma( $cid, $uid, $pid );
		if ( ! $p ) {
			delete_transient( 'carteiraok_pend_aguarda_' . (int) $uid );
			return null;
		}
		if ( preg_match( '/^(nao|n)\b|^nada\b/', $norm ) && ! preg_match( '/\d/', $norm ) ) {
			if ( $p->varios && $p->lancamentos ) {
				self::fechar( $cid, $p, 'lancada' );
				Carteiraok_WhatsApp::enviar_texto( $de, '👍 Fechei as compras do ' . $p->estabelecimento . '.' );
			} else {
				self::fechar( $cid, $p, 'descartada' );
				Carteiraok_WhatsApp::enviar_texto( $de, '👍 Anotado: nada gasto no ' . $p->estabelecimento . '.' );
			}
			return true;
		}
		if ( preg_match( '/^ja (registrei|lancei|anotei|lancado|registrado)/', $norm ) ) {
			self::responder_ja( $de, $cid, $uid, $p );
			return true;
		}
		return preg_match( '/\d/', $norm ) ? $p : null;
	}

	/** "sim, 45 no nubank" → "Posto Shell: 45 no nubank" (a IA usa o nome do lugar na descrição). */
	public static function frase_com_lugar( $p, $texto ) {
		$t = preg_replace( '/^\s*(sim|s|foi|gastei|paguei)\b[\s,.:;-]*/iu', '', (string) $texto );
		return false !== mb_stripos( $t, $p->estabelecimento ) ? $t : $p->estabelecimento . ': ' . $t;
	}

	/** Depois que a frase foi lançada: liga os lançamentos novos da pessoa à pendência. */
	public static function depois_da_frase( $cid, $uid, $p ) {
		global $wpdb;
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			'SELECT id FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . " WHERE carteira_id = %d AND lancado_por = %d AND origem = 'whatsapp' AND criado_em >= %s AND ( parcela IS NULL OR parcela = 1 )",
			$cid, $uid, self::mais( Carteiraok_Util::agora(), -3 * MINUTE_IN_SECONDS )
		) ) );
		if ( ! $ids ) {
			return;
		}
		if ( $p->varios ) {
			self::juntar( $cid, $p, $ids );
			set_transient( 'carteiraok_pend_aguarda_' . (int) $uid, (int) $p->id, HOUR_IN_SECONDS );
		} else {
			self::fechar( $cid, $p, 'lancada', $ids );
		}
	}

	/** Para o Claude e o painel. */
	public static function descrever( $p ) {
		$r = array(
			'id'              => (int) $p->id,
			'tipo'            => $p->tipo,
			'estabelecimento' => $p->estabelecimento,
			'criada_em'       => mysql2date( 'd/m/Y H:i', $p->criado_em ),
			'situacao'        => $p->status,
		);
		if ( $p->endereco ) {
			$r['endereco'] = $p->endereco;
		}
		if ( $p->grupo_id ) {
			$cats = Carteiraok_Carteira::grupos( (int) $p->carteira_id, 'saida' );
			foreach ( $cats as $g ) {
				if ( (int) $g->id === (int) $p->grupo_id ) {
					$r['categoria_sugerida'] = $g->nome;
				}
				foreach ( $g->filhos as $f ) {
					if ( (int) $f->id === (int) $p->grupo_id ) {
						$r['categoria_sugerida'] = $g->nome . ' > ' . $f->nome;
					}
				}
			}
		}
		if ( $p->varios ) {
			$r['varias_compras'] = true;
		}
		if ( $p->lancamentos ) {
			$r['lancamentos'] = array_map( 'intval', explode( ',', $p->lancamentos ) );
		}
		if ( 'aberta' === $p->status ) {
			$r['perguntas_feitas_no_whatsapp'] = (int) $p->perguntas;
		}
		return $r;
	}
}
