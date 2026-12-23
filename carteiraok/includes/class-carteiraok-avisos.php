<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Agenda do dia e avisos automáticos.
 *
 * Agenda (de uma carteira, num dia): contas que vencem hoje e amanhã (previstas, fora do cartão), o que deve entrar hoje,
 * fatura que fecha hoje, fatura que vence hoje ou em 2 dias (com o valor que falta pagar) e, no dia 1º, como o mês anterior fechou.
 *
 * Aviso: uma vez por dia, a partir da hora que a pessoa escolheu, e só quando a agenda tem algo.
 * - WhatsApp: se a pessoa falou com o robô nas últimas 24 h, vai a agenda inteira de graça (com botões "Paguei");
 *   senão vai o modelo aprovado na Meta (pago, ~R$ 0,04) com o botão "Ver meu dia", que abre a janela grátis.
 * - E-mail: quando a pessoa escolheu e-mail, ou quando o WhatsApp não está ligado ou falhou.
 * Relógio: WP-Cron de hora em hora (gancho carteiraok_avisos); um cron de verdade no hPanel chama o wp-cron.php.
 */
class Carteiraok_Avisos {

	const GANCHO = 'carteiraok_avisos';
	const CANAIS = array( 'whatsapp' => 'WhatsApp', 'email' => 'E-mail' );
	const DIAS   = array( 'domingo', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado' );

	public static function iniciar() {
		add_action( self::GANCHO, array( __CLASS__, 'rodar' ) );
		if ( ! wp_next_scheduled( self::GANCHO ) ) {
			wp_schedule_event( time() + 120, 'hourly', self::GANCHO );
		}
	}

	/* ---------------- Agenda ---------------- */

	/** "quarta (10/12)" */
	public static function dia_curto( $data ) {
		$ts = strtotime( $data . ' 12:00:00' );
		return self::DIAS[ (int) gmdate( 'w', $ts ) ] . ' (' . gmdate( 'd/m', $ts ) . ')';
	}

	/** Dia do mês em que cai o dia N (dia 31 em mês de 30 vira 30). */
	private static function dia_no_mes( $n, $data ) {
		return min( max( 1, (int) $n ), (int) gmdate( 't', strtotime( $data . ' 12:00:00' ) ) );
	}

	/**
	 * Agenda de uma carteira num dia (AAAA-MM-DD, padrão hoje).
	 * @return array vence_hoje, vence_amanha, entra_hoje (listas de {id, descricao, valor, auto}), cartoes (lista de textos),
	 *               mes_passado (resumo ou null), tem_algo.
	 */
	public static function agenda( $carteira_id, $dia = null ) {
		global $wpdb;
		$cid    = (int) $carteira_id;
		$hoje   = $dia ? $dia : Carteiraok_Util::agora( 'Y-m-d' );
		$amanha = gmdate( 'Y-m-d', strtotime( $hoje . ' 12:00:00 +1 day' ) );
		$em3    = gmdate( 'Y-m-d', strtotime( $hoje . ' 12:00:00 +3 days' ) );
		$l      = Carteiraok_DB::tabela( 'lancamentos' );
		$m      = Carteiraok_DB::tabela( 'meios' );
		$r      = Carteiraok_DB::tabela( 'recorrentes' );
		$linhas = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.id, l.tipo, l.data, l.descricao, l.valor_centavos, l.status, COALESCE(r.automatico, 0) AS auto
			 FROM {$l} l LEFT JOIN {$m} m ON m.id = l.meio_id LEFT JOIN {$r} r ON r.id = l.recorrente_id
			 WHERE l.carteira_id = %d AND l.data IN (%s, %s, %s) AND l.tipo IN ('saida', 'entrada')
			   AND (m.id IS NULL OR m.tipo <> 'cartao') AND l.origem <> 'captura'
			   AND (l.status = 'previsto' OR (r.automatico = 1 AND l.data = %s))
			 ORDER BY l.valor_centavos DESC, l.id",
			$cid,
			$hoje,
			$amanha,
			$em3,
			$hoje
		) );
		$a = array( 'dia' => $hoje, 'vence_hoje' => array(), 'vence_amanha' => array(), 'vence_em3' => array(), 'em3' => $em3, 'entra_hoje' => array(), 'cartoes' => array(), 'mes_passado' => null );
		foreach ( $linhas as $x ) {
			$item = array( 'id' => (int) $x->id, 'descricao' => (string) $x->descricao, 'valor' => (int) $x->valor_centavos, 'auto' => (bool) $x->auto, 'previsto' => 'previsto' === $x->status );
			if ( 'entrada' === $x->tipo ) {
				if ( $x->data === $hoje && $item['previsto'] ) {
					$a['entra_hoje'][] = $item;
				}
			} elseif ( $x->data === $hoje ) {
				$a['vence_hoje'][] = $item;
			} elseif ( $x->data === $amanha && $item['previsto'] ) {
				$a['vence_amanha'][] = $item;
			} elseif ( $x->data === $em3 && $item['previsto'] && ! $item['auto'] ) {
				$a['vence_em3'][] = $item; // lembrete 3 dias antes (débito automático não precisa)
			}
		}

		// Cartões: fecha hoje; vence hoje ou daqui a 2 dias (só se ainda falta pagar).
		$em2 = gmdate( 'Y-m-d', strtotime( $hoje . ' 12:00:00 +2 days' ) );
		foreach ( Carteiraok_Carteira::meios( $cid ) as $c ) {
			if ( 'cartao' !== $c->tipo || ! $c->dia_fechamento || ! $c->dia_vencimento ) {
				continue;
			}
			$nome = $c->apelido . ( $c->final4 ? ' •' . $c->final4 : '' );
			if ( (int) gmdate( 'j', strtotime( $hoje ) ) === self::dia_no_mes( $c->dia_fechamento, $hoje ) ) {
				$comp  = Carteiraok_Util::mes_fatura( $hoje, $c->dia_fechamento, $c->dia_vencimento );
				$total = self::total_fatura( $cid, (int) $c->id, $comp );
				$a['cartoes'][] = array( 'curto' => 'a fatura do ' . $nome . ' fecha hoje', 'texto' => 'A fatura do *' . $nome . '* fecha hoje' . ( $total > 0 ? ' (' . Carteiraok_Util::moeda( $total ) . ' lançados até agora)' : '' ) . '. Quando ela chegar, mande o PDF {onde} que eu confiro.' );
			}
			foreach ( array( $hoje => 'hoje', $em2 => self::dia_curto( $em2 ) ) as $data => $quando ) {
				if ( (int) gmdate( 'j', strtotime( $data ) ) !== self::dia_no_mes( $c->dia_vencimento, $data ) ) {
					continue;
				}
				$comp  = gmdate( 'Y-m-01', strtotime( $data ) );
				$falta = self::total_fatura( $cid, (int) $c->id, $comp ) - self::pago_fatura( $cid, (int) $c->id, $comp );
				if ( $falta > 0 ) {
					$a['cartoes'][] = array( 'curto' => 'a fatura do ' . $nome . ' vence ' . ( 'hoje' === $quando ? 'hoje' : strtok( $quando, ' ' ) ) . ' (' . Carteiraok_Util::moeda( $falta ) . ')', 'texto' => 'A fatura do *' . $nome . '* vence ' . $quando . ': ' . Carteiraok_Util::moeda( $falta ) . '.' );
				}
			}
		}

		if ( '01' === substr( $hoje, 8, 2 ) ) {
			$mes = Carteiraok_Util::somar_meses( substr( $hoje, 0, 7 ) . '-01', -1 );
			$rm  = Carteiraok_Lancamentos::resumo_mes( $cid, $mes );
			if ( $rm['entrada'] || $rm['saida'] ) {
				$a['mes_passado'] = array( 'mes' => $mes, 'entrada' => $rm['entrada'], 'saida' => $rm['saida'], 'sobra' => $rm['sobra'] );
			}
		}
		$a['tem_algo'] = $a['vence_hoje'] || $a['vence_amanha'] || $a['vence_em3'] || $a['entra_hoje'] || $a['cartoes'] || $a['mes_passado'];
		return $a;
	}

	private static function total_fatura( $cid, $cartao_id, $comp ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COALESCE(SUM(valor_centavos), 0) FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . " WHERE carteira_id = %d AND meio_id = %d AND competencia = %s AND tipo = 'saida'",
			$cid, $cartao_id, $comp
		) );
	}

	private static function pago_fatura( $cid, $cartao_id, $comp ) {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COALESCE(SUM(valor_centavos), 0) FROM ' . Carteiraok_DB::tabela( 'pagamentos' ) . ' WHERE carteira_id = %d AND cartao_id = %d AND competencia = %s',
			$cid, $cartao_id, $comp
		) );
	}

	private static function item_txt( array $i ) {
		return '• ' . $i['descricao'] . ' ' . Carteiraok_Util::moeda( $i['valor'] ) . ( $i['auto'] ? ' (débito automático)' : '' );
	}

	private static function nome_mes( $mes ) {
		$n = array( 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro' );
		return $n[ (int) substr( $mes, 5, 2 ) - 1 ];
	}

	/** Agenda em texto para o WhatsApp (negrito com *). $nome = primeiro nome. */
	public static function texto( array $a, $nome = '', $email = false ) {
		$t = '☀️ *Bom dia' . ( $nome ? ', ' . $nome : '' ) . '!* Hoje é ' . self::dia_curto( $a['dia'] ) . ".\n";
		if ( ! $a['tem_algo'] ) {
			return $t . "\nNada vence hoje nem amanhã. 👍";
		}
		$blocos = array(
			'vence_hoje'   => 'Vence hoje',
			'vence_amanha' => 'Vence amanhã',
			'vence_em3'    => 'Vence ' . self::dia_curto( $a['em3'] ?? $a['dia'] ),
			'entra_hoje'   => 'Deve entrar hoje',
		);
		foreach ( $blocos as $k => $titulo ) {
			if ( ! empty( $a[ $k ] ) ) {
				$t .= "\n*" . $titulo . "*\n";
				foreach ( $a[ $k ] as $i ) {
					$t .= self::item_txt( $i ) . "\n";
				}
			}
		}
		if ( $a['cartoes'] ) {
			$t .= "\n*Cartões*\n";
			foreach ( $a['cartoes'] as $c ) {
				$t .= '• ' . str_replace( '{onde}', $email ? 'pelo WhatsApp ou pelo painel' : 'por aqui', $c['texto'] ) . "\n";
			}
		}
		if ( $a['mes_passado'] ) {
			$p  = $a['mes_passado'];
			$t .= "\n📊 *" . self::nome_mes( $p['mes'] ) . ' fechou:* entrou ' . Carteiraok_Util::moeda( $p['entrada'] ) . ', saiu ' . Carteiraok_Util::moeda( $p['saida'] ) . ', ' . ( $p['sobra'] >= 0 ? 'sobrou ' : 'faltou ' ) . Carteiraok_Util::moeda( abs( $p['sobra'] ) ) . ".\n";
		}
		return rtrim( $t );
	}

	/** Uma linha só (sem quebra), para o modelo da Meta: "Luz (R$ 180,00) vence hoje; 2 contas vencem amanhã; ...". */
	public static function curto( array $a ) {
		$p = array();
		$n = count( $a['vence_hoje'] );
		if ( 1 === $n ) {
			$p[] = $a['vence_hoje'][0]['descricao'] . ' (' . Carteiraok_Util::moeda( $a['vence_hoje'][0]['valor'] ) . ') vence hoje';
		} elseif ( $n ) {
			$p[] = $n . ' contas vencem hoje (' . Carteiraok_Util::moeda( array_sum( wp_list_pluck( $a['vence_hoje'], 'valor' ) ) ) . ')';
		}
		$n = count( $a['vence_amanha'] );
		if ( $n ) {
			$p[] = 1 === $n ? $a['vence_amanha'][0]['descricao'] . ' vence amanhã' : $n . ' contas vencem amanhã';
		}
		$n = count( $a['vence_em3'] ?? array() );
		if ( $n ) {
			$p[] = ( 1 === $n ? $a['vence_em3'][0]['descricao'] . ' vence' : $n . ' contas vencem' ) . ' ' . strtok( self::dia_curto( $a['em3'] ), ' ' );
		}
		foreach ( $a['cartoes'] as $c ) {
			$p[] = $c['curto'];
		}
		if ( $a['entra_hoje'] ) {
			$p[] = count( $a['entra_hoje'] ) . ( 1 === count( $a['entra_hoje'] ) ? ' entrada prevista' : ' entradas previstas' ) . ' para hoje';
		}
		if ( $a['mes_passado'] ) {
			$p[] = self::nome_mes( $a['mes_passado']['mes'] ) . ' fechou com ' . ( $a['mes_passado']['sobra'] >= 0 ? 'sobra de ' : 'falta de ' ) . Carteiraok_Util::moeda( abs( $a['mes_passado']['sobra'] ) );
		}
		$t = ucfirst( implode( '; ', $p ) );
		return mb_substr( preg_replace( '/\s+/', ' ', $t ), 0, 500 );
	}

	/** Botões "Paguei" das contas previstas que vencem hoje (até 3). id => título. */
	public static function botoes_paguei( array $a ) {
		$b = array();
		foreach ( $a['vence_hoje'] as $i ) {
			if ( $i['previsto'] && ! $i['auto'] && count( $b ) < 3 ) {
				$b[ 'pago:' . $i['id'] ] = mb_substr( 'Paguei ' . $i['descricao'], 0, 20 );
			}
		}
		return $b;
	}

	/** Agenda no WhatsApp (dentro da janela de 24 h): texto + botões Paguei. */
	public static function enviar_agenda_whatsapp( $para, $carteira_id, $nome ) {
		Carteiraok_Lancamentos::gerar_fixas( $carteira_id );
		$a = self::agenda( $carteira_id );
		$t = self::texto( $a, $nome );
		$b = self::botoes_paguei( $a );
		if ( $b ) {
			return Carteiraok_WhatsApp::enviar_botoes( $para, $t . "\n\nJá pagou? Toque abaixo que eu marco como pago.", $b );
		}
		return Carteiraok_WhatsApp::enviar_texto( $para, $t . ( $a['tem_algo'] ? '' : "\n\nMande \"ajuda\" para ver o que eu sei fazer." ) );
	}

	/* ---------------- Envio diário ---------------- */

	/** Preferências de um membro (com padrões). */
	public static function prefs( $membro ) {
		return array(
			'ligado' => ! isset( $membro->avisos ) || (int) $membro->avisos,
			'canal'  => isset( $membro->avisos_canal ) && isset( self::CANAIS[ $membro->avisos_canal ] ) ? $membro->avisos_canal : 'whatsapp',
			'hora'   => isset( $membro->avisos_hora ) && null !== $membro->avisos_hora ? max( 5, min( 12, (int) $membro->avisos_hora ) ) : 8,
		);
	}

	/** Roda de hora em hora: manda o aviso do dia para quem já passou da hora escolhida e ainda não recebeu. */
	public static function rodar() {
		global $wpdb;
		if ( ! (int) Carteiraok_Util::config( 'avisos_ligados' ) ) {
			return;
		}
		$hoje = Carteiraok_Util::agora( 'Y-m-d' );
		$hora = (int) Carteiraok_Util::agora( 'G' );
		self::rodar_semana();
		if ( $hora >= 20 ) {
			return; // tarde demais para "bom dia"; amanhã tem de novo
		}
		$membros = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE avisos = 1 AND avisos_hora <= %d AND (aviso_dia IS NULL OR aviso_dia < %s) LIMIT 200',
			$hora,
			$hoje
		) );
		foreach ( $membros as $m ) {
			// Marca antes de enviar: se algo travar no meio, não manda duas vezes no mesmo dia.
			$wpdb->update( Carteiraok_DB::tabela( 'membros' ), array( 'aviso_dia' => $hoje ), array( 'id' => (int) $m->id ) );
			self::avisar( $m );
		}
	}

	/** Manda o aviso do dia para um membro (se a agenda tiver algo). Devolve o canal usado, 'nada' ou 'erro'. */
	public static function avisar( $m ) {
		$cid = (int) $m->carteira_id;
		$u   = get_userdata( (int) $m->user_id );
		if ( ! $u ) {
			return 'erro';
		}
		Carteiraok_Lancamentos::gerar_fixas( $cid );
		$a = self::agenda( $cid );
		if ( ! $a['tem_algo'] ) {
			return 'nada';
		}
		$nome = strtok( $u->display_name, ' ' );
		$p    = self::prefs( $m );
		if ( 'whatsapp' === $p['canal'] && $m->whatsapp && Carteiraok_WhatsApp::ligado() ) {
			$janela = ! empty( $m->wa_ultima ) && strtotime( $m->wa_ultima ) > strtotime( Carteiraok_Util::agora() ) - 23 * HOUR_IN_SECONDS;
			if ( $janela ) {
				$r = self::enviar_agenda_whatsapp( Carteiraok_WhatsApp::destino( $m ), $cid, $nome );
				if ( ! is_wp_error( $r ) ) {
					return 'whatsapp';
				}
			} else {
				$r = Carteiraok_WhatsApp::enviar_modelo( Carteiraok_WhatsApp::destino( $m ), (string) Carteiraok_Util::config( 'whatsapp_modelo_agenda' ), array( $nome, self::curto( $a ) ), 'agenda' );
				if ( ! is_wp_error( $r ) ) {
					return 'whatsapp_modelo';
				}
			}
			Carteiraok_Log::aviso( 'Aviso do dia: WhatsApp falhou (' . $r->get_error_message() . '), fui pelo e-mail.' );
		}
		return self::enviar_email( $u, $a, $nome ) ? 'email' : 'erro';
	}

	public static function enviar_email( $u, array $a, $nome ) {
		$assunto = 'Carteiraok: ' . self::curto( $a );
		$assunto = mb_strlen( $assunto ) > 90 ? mb_substr( $assunto, 0, 87 ) . '…' : $assunto;
		$texto   = str_replace( '*', '', self::texto( $a, $nome, true ) );
		$texto  .= "\n\nVer tudo: " . Carteiraok_Painel::url() . "\nPara mudar o horário ou parar estes avisos: " . Carteiraok_Painel::url( array( 'aba' => 'conta' ) );
		return wp_mail( $u->user_email, $assunto, $texto );
	}

	/* ---------------- Contas a vencer e resumo da semana (melhoria 5, 0.34.0) ---------------- */

	const META_SEMANA    = 'carteiraok_resumo_semana';     // '0' = não quero o resumo de domingo
	const META_SEMANA_EM = 'carteiraok_resumo_semana_dia'; // último domingo em que recebeu (nunca 2 no dia)

	public static function quer_semana( $uid ) {
		return '0' !== (string) get_user_meta( (int) $uid, self::META_SEMANA, true );
	}

	/**
	 * Contas e faturas que vencem de $de a $ate (inclusive): contas previstas fora do cartão e faturas de cartão com valor a pagar.
	 * @return array contas (id, data, descricao, valor, auto), faturas (cartao, data, valor), total.
	 */
	public static function a_vencer( $cid, $de, $ate ) {
		global $wpdb;
		$l = Carteiraok_DB::tabela( 'lancamentos' );
		$m = Carteiraok_DB::tabela( 'meios' );
		$r = Carteiraok_DB::tabela( 'recorrentes' );
		$x = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.id, l.data, l.descricao, l.valor_centavos, COALESCE(r.automatico, 0) AS auto
			 FROM {$l} l LEFT JOIN {$m} m ON m.id = l.meio_id LEFT JOIN {$r} r ON r.id = l.recorrente_id
			 WHERE l.carteira_id = %d AND l.tipo = 'saida' AND l.status = 'previsto' AND l.data BETWEEN %s AND %s
			   AND (m.id IS NULL OR m.tipo <> 'cartao') AND l.origem <> 'captura'
			 ORDER BY l.data, l.valor_centavos DESC LIMIT 100",
			$cid, $de, $ate
		) );
		$out = array( 'contas' => array(), 'faturas' => array(), 'total' => 0 );
		foreach ( $x as $c ) {
			$out['contas'][] = array( 'id' => (int) $c->id, 'data' => $c->data, 'descricao' => (string) $c->descricao, 'valor' => (int) $c->valor_centavos, 'auto' => (bool) $c->auto );
			$out['total']   += (int) $c->valor_centavos;
		}
		foreach ( Carteiraok_Carteira::meios( $cid ) as $c ) {
			if ( 'cartao' !== $c->tipo || ! $c->dia_vencimento ) {
				continue;
			}
			// Cada mês tocado pelo período tem um vencimento.
			for ( $mes = substr( $de, 0, 7 ) . '-01'; $mes <= $ate; $mes = Carteiraok_Util::somar_meses( $mes, 1 ) ) {
				$venc = substr( $mes, 0, 8 ) . sprintf( '%02d', self::dia_no_mes( $c->dia_vencimento, $mes ) );
				if ( $venc < $de || $venc > $ate ) {
					continue;
				}
				$falta = self::total_fatura( $cid, (int) $c->id, $mes ) - self::pago_fatura( $cid, (int) $c->id, $mes );
				if ( $falta > 0 ) {
					$out['faturas'][] = array( 'cartao' => $c->apelido . ( $c->final4 ? ' •' . $c->final4 : '' ), 'data' => $venc, 'valor' => $falta );
					$out['total']    += $falta;
				}
			}
		}
		usort( $out['faturas'], function ( $a, $b ) {
			return strcmp( $a['data'], $b['data'] );
		} );
		return $out;
	}

	/** Gasto de saída de $de a $ate: o que já aconteceu (confirmado, compras no cartão e avisos do celular), estornos descontam. */
	private static function gasto( $cid, $de, $ate ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			'SELECT COALESCE(p.id, g.id, 0) AS gid, COALESCE(p.nome, g.nome, %s) AS nome, SUM(l.valor_centavos) AS total
			 FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' l
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'grupos' ) . ' p ON p.id = g.pai_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'meios' ) . " m ON m.id = l.meio_id
			 WHERE l.carteira_id = %d AND l.tipo = 'saida' AND l.data BETWEEN %s AND %s
			   AND (l.status = 'confirmado' OR (l.compra_id IS NOT NULL AND m.tipo = 'cartao') OR l.origem = 'captura')
			 GROUP BY gid, nome ORDER BY total DESC",
			'Sem categoria', $cid, $de, $ate
		) );
	}

	/**
	 * Resumo da semana de segunda a domingo que contém $dia (padrão: hoje).
	 * total, anterior (semana de antes), top (3 categorias), pendencias (abertas, se $uid), proxima (a_vencer da semana seguinte).
	 */
	public static function semana( $cid, $uid = 0, $dia = null ) {
		$dia = $dia ? $dia : Carteiraok_Util::agora( 'Y-m-d' );
		$ts  = strtotime( $dia . ' 12:00:00' );
		$seg = gmdate( 'Y-m-d', $ts - ( ( (int) gmdate( 'N', $ts ) ) - 1 ) * DAY_IN_SECONDS );
		$dom = gmdate( 'Y-m-d', strtotime( $seg . ' 12:00:00 +6 days' ) );
		$at  = self::gasto( $cid, $seg, $dom );
		$an  = self::gasto( $cid, gmdate( 'Y-m-d', strtotime( $seg . ' 12:00:00 -7 days' ) ), gmdate( 'Y-m-d', strtotime( $seg . ' 12:00:00 -1 day' ) ) );
		$s   = array(
			'de'         => $seg,
			'ate'        => $dom,
			'total'      => (int) array_sum( wp_list_pluck( $at, 'total' ) ),
			'anterior'   => (int) array_sum( wp_list_pluck( $an, 'total' ) ),
			'top'        => array(),
			'pendencias' => array(),
			'proxima'    => self::a_vencer( $cid, gmdate( 'Y-m-d', strtotime( $dom . ' 12:00:00 +1 day' ) ), gmdate( 'Y-m-d', strtotime( $dom . ' 12:00:00 +7 days' ) ) ),
		);
		foreach ( array_slice( $at, 0, 3 ) as $g ) {
			if ( (int) $g->total > 0 ) {
				$s['top'][] = array( 'categoria' => (string) $g->nome, 'valor' => (int) $g->total );
			}
		}
		if ( $uid && class_exists( 'Carteiraok_Pendencias' ) ) {
			foreach ( Carteiraok_Pendencias::abertas( $cid, $uid ) as $p ) {
				$s['pendencias'][] = (string) $p->estabelecimento;
			}
		}
		return $s;
	}

	/** "10/12" */
	private static function dm( $data ) {
		return gmdate( 'd/m', strtotime( $data . ' 12:00:00' ) );
	}

	/** Resumo da semana em texto para o WhatsApp (negrito com *). */
	public static function texto_semana( array $s, $nome = '' ) {
		$t  = '📊 *Sua semana' . ( $nome ? ', ' . $nome : '' ) . '* (' . self::dm( $s['de'] ) . ' a ' . self::dm( $s['ate'] ) . ")\n\n";
		$t .= 'Você gastou *' . Carteiraok_Util::moeda( $s['total'] ) . '*';
		if ( $s['anterior'] > 0 ) {
			$dif = $s['total'] - $s['anterior'];
			$pct = (int) round( abs( $dif ) * 100 / $s['anterior'] );
			$t  .= 0 === $pct ? ', o mesmo da semana passada.' : ', ' . $pct . '% ' . ( $dif > 0 ? 'a mais' : 'a menos' ) . ' que a semana passada (' . Carteiraok_Util::moeda( $s['anterior'] ) . ').';
		} else {
			$t .= '.';
		}
		$t .= "\n";
		if ( $s['top'] ) {
			$t .= "\n*Onde mais gastou*\n";
			foreach ( $s['top'] as $i => $g ) {
				$t .= ( $i + 1 ) . '. ' . $g['categoria'] . ' ' . Carteiraok_Util::moeda( $g['valor'] ) . "\n";
			}
		}
		if ( $s['pendencias'] ) {
			$t .= "\n*Lugares sem resposta:* " . implode( ', ', array_slice( $s['pendencias'], 0, 5 ) ) . ". Gastou lá? Me diga o valor.\n";
		}
		$p = $s['proxima'];
		if ( $p['contas'] || $p['faturas'] ) {
			$t .= "\n*Vence na próxima semana* (" . Carteiraok_Util::moeda( $p['total'] ) . ")\n";
			foreach ( $p['contas'] as $c ) {
				$t .= '• ' . self::dm( $c['data'] ) . ' ' . $c['descricao'] . ' ' . Carteiraok_Util::moeda( $c['valor'] ) . ( $c['auto'] ? ' (débito automático)' : '' ) . "\n";
			}
			foreach ( $p['faturas'] as $f ) {
				$t .= '• ' . self::dm( $f['data'] ) . ' fatura ' . $f['cartao'] . ' ' . Carteiraok_Util::moeda( $f['valor'] ) . "\n";
			}
		} else {
			$t .= "\nNada vence na próxima semana. 👍\n";
		}
		return rtrim( $t );
	}

	/** Domingo, das 18h até antes do silêncio: manda o resumo da semana a cada membro que quer (uma vez por domingo). */
	public static function rodar_semana( $agora = null, $so_carteira = 0 ) {
		global $wpdb;
		$agora = $agora ? $agora : Carteiraok_Util::agora();
		$hoje  = substr( $agora, 0, 10 );
		if ( '0' !== gmdate( 'w', strtotime( $hoje . ' 12:00:00' ) ) || (int) substr( $agora, 11, 2 ) < 18 ) {
			return 0;
		}
		$n = 0;
		$sql = 'SELECT * FROM ' . Carteiraok_DB::tabela( 'membros' ) . ( $so_carteira ? $wpdb->prepare( ' WHERE carteira_id = %d', $so_carteira ) : '' ) . ' LIMIT 500';
		foreach ( $wpdb->get_results( $sql ) as $m ) {
			$uid = (int) $m->user_id;
			if ( ! self::quer_semana( $uid ) || get_user_meta( $uid, self::META_SEMANA_EM, true ) === $hoje ) {
				continue;
			}
			if ( class_exists( 'Carteiraok_Pendencias' ) && Carteiraok_Pendencias::silencio( $uid, $agora ) ) {
				continue;
			}
			update_user_meta( $uid, self::META_SEMANA_EM, $hoje ); // marca antes: nunca 2 no mesmo domingo
			if ( 'nada' !== self::enviar_semana( $m ) ) {
				++$n;
			}
		}
		return $n;
	}

	/** Manda o resumo da semana a um membro: WhatsApp se estiver na janela grátis de 23 h, senão e-mail. */
	public static function enviar_semana( $m ) {
		$cid = (int) $m->carteira_id;
		$u   = get_userdata( (int) $m->user_id );
		if ( ! $u ) {
			return 'erro';
		}
		Carteiraok_Lancamentos::gerar_fixas( $cid );
		$s = self::semana( $cid, (int) $m->user_id );
		if ( ! $s['total'] && ! $s['anterior'] && ! $s['proxima']['contas'] && ! $s['proxima']['faturas'] && ! $s['pendencias'] ) {
			return 'nada'; // carteira parada: não incomoda
		}
		$nome  = strtok( $u->display_name, ' ' );
		$texto = self::texto_semana( $s, $nome );
		$janela = $m->whatsapp && ! empty( $m->wa_ultima ) && Carteiraok_WhatsApp::ligado()
			&& strtotime( $m->wa_ultima ) > strtotime( Carteiraok_Util::agora() ) - 23 * HOUR_IN_SECONDS;
		if ( $janela ) {
			$r = Carteiraok_WhatsApp::enviar_texto( Carteiraok_WhatsApp::destino( $m ), $texto );
			if ( ! is_wp_error( $r ) ) {
				return 'whatsapp';
			}
		}
		$corpo = str_replace( '*', '', $texto ) . "\n\nVer tudo: " . Carteiraok_Painel::url() . "\nPara parar este resumo: " . Carteiraok_Painel::url( array( 'aba' => 'conta' ) );
		return wp_mail( $u->user_email, 'Carteiraok: sua semana, ' . Carteiraok_Util::moeda( $s['total'] ) . ' gastos', $corpo ) ? 'email' : 'erro';
	}
}
