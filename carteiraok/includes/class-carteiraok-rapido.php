<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lançamento rápido por frase ou áudio: "posto 120 no itaú", "recebi 5 mil da Roda", "geladeira 3600 em 10x no nubank".
 * A IA (modelo leve) transforma em lançamentos usando os grupos, pessoas e cartões do cliente; o sistema grava
 * direto e devolve o resumo, com a opção de desfazer. Pensado para quem não quer abrir o app.
 */
class Carteiraok_Rapido {

	public static function esquema() {
		return array(
			'type'       => 'OBJECT',
			'properties' => array(
				'entendi'      => array( 'type' => 'BOOLEAN', 'description' => 'false se a mensagem não é um lançamento ou falta o valor.' ),
				'intencao'     => array( 'type' => 'STRING', 'enum' => array( 'lancar', 'transferir', 'resumo', 'consultar', 'corrigir', 'ajuda', 'ensinar', 'outro' ) ),
				'aprendizados' => array(
					'type'        => 'ARRAY',
					'description' => 'Regras que a pessoa ensinou para as próximas vezes (só o que ela disse).',
					'items'       => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'quando'     => array( 'type' => 'STRING', 'description' => 'Nome curto da loja ou palavra que dispara a regra: "Anthropic".' ),
							'explicacao' => array( 'type' => 'STRING', 'description' => 'Uma frase curta com o que ela explicou.' ),
							'grupo_id'   => array( 'type' => 'INTEGER' ),
							'meio_id'    => array( 'type' => 'INTEGER' ),
							'titular_id' => array( 'type' => 'INTEGER' ),
						),
						'required'   => array( 'quando' ),
					),
				),
				'transferencia' => array(
					'type'        => 'OBJECT',
					'description' => 'Só se intencao=transferir.',
					'properties'  => array(
						'valor'        => array( 'type' => 'NUMBER', 'description' => 'Valor em reais, positivo.' ),
						'de_meio_id'   => array( 'type' => 'INTEGER', 'description' => 'Conta de onde SAIU (da lista); 0 se não disser.' ),
						'para_meio_id' => array( 'type' => 'INTEGER', 'description' => 'Conta para onde FOI (da lista); 0 se não disser.' ),
						'data'         => array( 'type' => 'STRING', 'description' => 'AAAA-MM-DD; hoje se não disser.' ),
					),
				),
				'pergunta'     => array( 'type' => 'STRING', 'description' => 'Se entendi=false e for um lançamento incompleto: pergunta curta pedindo o que falta.' ),
				'transcricao'  => array( 'type' => 'STRING', 'description' => 'Se veio áudio: o que a pessoa disse.' ),
				'lancamentos'  => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'tipo'       => array( 'type' => 'STRING', 'enum' => array( 'saida', 'entrada', 'investimento' ) ),
							'valor'      => array( 'type' => 'NUMBER', 'description' => 'Valor TOTAL em reais, positivo.' ),
							'descricao'  => array( 'type' => 'STRING', 'description' => 'Curta, com inicial maiúscula: "Posto", "Feira", "Pró-labore Roda".' ),
							'data'       => array( 'type' => 'STRING', 'description' => 'AAAA-MM-DD; hoje se não disser ("ontem" = dia anterior).' ),
							'grupo_id'   => array( 'type' => 'INTEGER' ),
							'titular_id' => array( 'type' => 'INTEGER', 'description' => 'id da pessoa/empresa; 0 se não disser.' ),
							'meio_id'    => array( 'type' => 'INTEGER', 'description' => 'id do cartão/banco citado; 0 se não disser.' ),
							'parcelas'   => array( 'type' => 'INTEGER', 'description' => 'Número de parcelas ("10x"), ou 1.' ),
							'forma'      => array( 'type' => 'STRING', 'enum' => array( 'nao_disse', 'credito', 'debito', 'pix', 'boleto', 'dinheiro' ), 'description' => 'Como pagou, se disser: "no cartão" = credito, "no pix" = pix, "no débito" = debito, "em dinheiro" = dinheiro. nao_disse se não disser.' ),
							'reembolsavel' => array( 'type' => 'BOOLEAN', 'description' => 'true se disser que a empresa/alguém vai devolver.' ),
						),
						'required'   => array( 'tipo', 'valor', 'descricao', 'data' ),
					),
				),
			),
			'required'   => array( 'entendi', 'intencao', 'lancamentos' ),
		);
	}

	public static function contexto( $carteira_id, $user_id ) {
		$eu     = self::titular_da_pessoa( $carteira_id, $user_id );
		$linhas = array( 'Hoje: ' . Carteiraok_Util::agora( 'Y-m-d' ) . ' (' . Carteiraok_Util::agora( 'l' ) . ').', 'Quem está falando: ' . ( $eu ? 'a pessoa de titular_id ' . $eu : 'não sei' ) . '.', '', 'Pessoas e empresas (titular_id):' );
		foreach ( Carteiraok_Carteira::titulares( $carteira_id ) as $t ) {
			$linhas[] = $t->id . ': ' . $t->nome . ( 'empresa' === $t->tipo ? ' (empresa)' : '' );
		}
		$linhas[] = '';
		$linhas[] = 'Cartões e bancos (meio_id):';
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			$linhas[] = $m->id . ': ' . $m->apelido . ( $m->instituicao ? ' ' . $m->instituicao : '' ) . ( $m->final4 ? ' final ' . $m->final4 : '' ) . ' (' . $m->tipo . ')';
		}
		$linhas[] = '';
		$linhas[] = 'Grupos (grupo_id):';
		foreach ( array( 'saida', 'entrada', 'investimento' ) as $tipo ) {
			foreach ( Carteiraok_Carteira::grupos( $carteira_id, $tipo ) as $g ) {
				if ( ! $g->filhos ) {
					$linhas[] = $g->id . ': [' . $tipo . '] ' . $g->nome;
				}
				foreach ( $g->filhos as $f ) {
					$linhas[] = $f->id . ': [' . $tipo . '] ' . $g->nome . ' > ' . $f->nome;
				}
			}
		}
		$notas = Carteiraok_Categorias::notas_para_ia( $carteira_id );
		if ( '' !== $notas ) {
			$linhas[] = '';
			$linhas[] = 'Regras que a pessoa já ensinou (valem mais que o seu palpite; aplique grupo_id, meio_id e titular_id delas quando a descrição citar a palavra):';
			$linhas[] = $notas;
		}
		return implode( "\n", $linhas );
	}

	/** Alguma data muito à frente (> 7 dias) ou muito atrás (> 60 dias)? Devolve os índices. */
	public static function datas_estranhas( array $lancamentos ) {
		$hoje = strtotime( Carteiraok_Util::agora( 'Y-m-d' ) );
		$out  = array();
		foreach ( $lancamentos as $k => $l ) {
			$d = strtotime( (string) ( $l['data'] ?? '' ) );
			if ( $d && ( $d > $hoje + 7 * DAY_IN_SECONDS || $d < $hoje - 60 * DAY_IN_SECONDS ) ) {
				$out[] = $k;
			}
		}
		return $out;
	}

	/**
	 * Interpreta texto (ou áudio em $audio = [bytes, mime]). Não grava nada.
	 * @return array|WP_Error dados limpos: entendi, intencao, pergunta, transcricao, lancamentos[]
	 */
	public static function interpretar( $carteira_id, $user_id, $texto, $audio = null, $antes = '', $historico = '' ) {
		$instr = "Você é o assistente do Carteiraok, um app de controle financeiro. A pessoa mandou uma mensagem pelo WhatsApp.\n"
			. "Se for um gasto, ganho ou investimento, transforme em lançamentos (pode haver mais de um: \"almoço 45 e uber 20\").\n"
			. "Valores: \"5 mil\" = 5000; \"1,5k\" = 1500; \"120 conto\" = 120. Parcelado (\"em 10x\"): valor TOTAL e parcelas=10 (se disser \"10x de 360\", valor = 3600).\n"
			. "GRUPO: escolha sempre o grupo mais parecido PELO SENTIDO, mesmo que o nome seja diferente (\"manutenção do carro/veículo/moto\", \"oficina\", \"pneu\" = Automóvel > Revisão e peças; \"mercado\" = Alimentação; \"farmácia\" = Saúde). Atenção ao contexto: \"manutenção\" de carro não é manutenção da casa. Só deixe grupo_id=0 se nenhum grupo servir.\n"
			. "Escolha titular_id e meio_id SÓ da lista abaixo (0 se não houver um claro); grupo_id também só da lista. \"No itaú\", \"no nubank\", \"no pix do bradesco\" indicam meio_id. \"Da Fawkes\"/\"pra empresa\" indicam titular_id da empresa.\n"
			. "Se for dinheiro passando entre contas da própria pessoa (\"transferi 500 do itaú pro nubank\", \"passei 1 mil do inter pra carteira\", \"saquei 200 do itaú\" = do banco para o dinheiro), intencao=transferir, preencha transferencia e deixe lancamentos vazio. Pagar alguém ou pagar conta NÃO é transferência.\n"
			. "PAGAMENTO DIVIDIDO: se uma mesma compra foi paga de mais de um jeito (\"paguei 200 no pix e 170 no cartão\", \"metade no débito, metade no crédito\"), faça UM lançamento por forma de pagamento, com a mesma descricao, o valor de cada parte e a forma de cada parte. Se uma parte foi parcelada (\"170 no cartão em 2x\"), parcelas vale só para ela.\n"
			. "Se pedir só um resumo geral do mês, sem nada específico: intencao=resumo. Se cumprimentar ou perguntar o que você faz: intencao=ajuda.\n"
			. "CONSULTAR: qualquer pergunta sobre o dinheiro dela (\"quanto gastei com mercado?\", \"qual a fatura do nubank?\", \"quanto tenho no itaú?\", \"o que comprei ontem?\", \"dá pra gastar mais?\") ou sobre como usar o app: intencao=consultar, lancamentos vazio.\n"
			. "CORRIGIR: se quer mudar, apagar ou completar algo que JÁ foi lançado ou uma foto já lida (\"não, foi no inter\", \"era 4x\", \"muda a categoria\", \"o valor certo é 247,16\", \"apaga a última\", \"pode gravar\", \"faltou a parte do pix\"), ou se quer mexer em limite de orçamento ou anotar fatura de cartão paga (\"paguei a fatura do nubank\"): intencao=corrigir, lancamentos vazio.\n"
			. "A \"Conversa recente\", quando vier, serve SÓ para entender a mensagem de agora. Nunca lance de novo o que aparece nela. Gasto novo e completo na mensagem de agora continua sendo intencao=lancar.\n"
			. "Se faltar o valor, entendi=false e faça uma pergunta curta.\n"
			. "CONVERSA: se vier \"Conversa anterior\", a mensagem atual é a resposta a uma pergunta nossa: junte as duas (valor, data e lugar da conversa anterior continuam valendo se a resposta não mudar). Datas com ano de 2 dígitos (\"20/1/27\") são 20/01/2027.\n"
			. "APRENDER: se a pessoa explicar algo que vale para as próximas vezes (\"a Anthropic é assinatura paga no cartão 3226\", \"Bra Pam-10 é da Pamila\") ou começar com aprenda/lembre/anote/guarde, preencha aprendizados (quando, explicacao e os ids da lista; 0 no que ela não disse). Nunca invente regra. Se for só ensino, intencao=ensinar e lancamentos vazio.\n\n"
			. self::contexto( $carteira_id, $user_id );
		$partes = array( array( 'text' => $instr ) );
		if ( $audio ) {
			$partes[] = array( 'text' => 'A mensagem veio em áudio; transcreva em "transcricao" e interprete.' );
			$partes[] = array( 'inline_data' => array( 'mime_type' => preg_replace( '/;.*$/', '', (string) $audio['mime'] ), 'data' => base64_encode( $audio['bytes'] ) ) ); // phpcs:ignore
		} else {
			$partes[] = array( 'text' => 'Mensagem: ' . mb_substr( (string) $texto, 0, 1000 ) );
		}
		if ( '' !== (string) $antes ) {
			array_splice( $partes, 1, 0, array( array( 'text' => 'Conversa anterior (a mensagem abaixo responde a isto): ' . mb_substr( (string) $antes, 0, 1200 ) ) ) );
		}
		if ( '' !== (string) $historico ) {
			array_splice( $partes, 1, 0, array( array( 'text' => "Conversa recente (só contexto, já foi tratada):\n" . mb_substr( (string) $historico, -3000 ) ) ) );
		}
		$modelo = (string) Carteiraok_Util::config( $audio ? 'gemini_modelo_pdf' : 'gemini_modelo_leve' );
		$r      = Carteiraok_IA::gerar( $modelo, $partes, self::esquema(), $carteira_id, $user_id, $audio ? 'audio' : 'texto', 40 );
		if ( 'ok' !== $r['status'] ) {
			return new WP_Error( 'ia', $r['mensagem'] );
		}
		$d   = $r['dados'];
		$out = array(
			'entendi'     => ! empty( $d['entendi'] ),
			'intencao'    => in_array( $d['intencao'] ?? '', array( 'lancar', 'transferir', 'resumo', 'consultar', 'corrigir', 'ajuda', 'ensinar', 'outro' ), true ) ? $d['intencao'] : 'outro',
			'pergunta'    => mb_substr( sanitize_text_field( (string) ( $d['pergunta'] ?? '' ) ), 0, 300 ),
			'transcricao' => mb_substr( sanitize_text_field( (string) ( $d['transcricao'] ?? '' ) ), 0, 500 ),
			'lancamentos' => array(),
			'transferencia' => null,
			'aprendizados' => array(),
		);
		foreach ( array_slice( (array) ( $d['aprendizados'] ?? array() ), 0, 5 ) as $a ) {
			$q = mb_substr( sanitize_text_field( (string) ( $a['quando'] ?? '' ) ), 0, 60 );
			if ( '' !== $q ) {
				$out['aprendizados'][] = array(
					'quando'     => $q,
					'explicacao' => mb_substr( sanitize_text_field( (string) ( $a['explicacao'] ?? '' ) ), 0, 120 ),
					'grupo_id'   => (int) ( $a['grupo_id'] ?? 0 ),
					'meio_id'    => (int) ( $a['meio_id'] ?? 0 ),
					'titular_id' => (int) ( $a['titular_id'] ?? 0 ),
				);
			}
		}
		if ( 'transferir' === $out['intencao'] ) {
			$t    = (array) ( $d['transferencia'] ?? array() );
			$data = substr( (string) ( $t['data'] ?? '' ), 0, 10 );
			$dt   = DateTime::createFromFormat( '!Y-m-d', $data );
			$out['transferencia'] = array(
				'valor' => (int) round( abs( (float) ( $t['valor'] ?? 0 ) ) * 100 ),
				'de'    => (int) ( $t['de_meio_id'] ?? 0 ),
				'para'  => (int) ( $t['para_meio_id'] ?? 0 ),
				'data'  => $dt && $dt->format( 'Y-m-d' ) === $data ? $data : Carteiraok_Util::agora( 'Y-m-d' ),
			);
		}
		foreach ( (array) ( $d['lancamentos'] ?? array() ) as $l ) {
			$v = (int) round( abs( (float) ( $l['valor'] ?? 0 ) ) * 100 );
			if ( $v <= 0 ) {
				continue;
			}
			$data = substr( (string) ( $l['data'] ?? '' ), 0, 10 );
			$dt   = DateTime::createFromFormat( '!Y-m-d', $data );
			$out['lancamentos'][] = array(
				'tipo'         => in_array( $l['tipo'] ?? '', Carteiraok_Lancamentos::TIPOS, true ) ? $l['tipo'] : 'saida',
				'valor'        => $v,
				'descricao'    => mb_substr( sanitize_text_field( (string) ( $l['descricao'] ?? '' ) ), 0, 160 ),
				'data'         => $dt && $dt->format( 'Y-m-d' ) === $data ? $data : Carteiraok_Util::agora( 'Y-m-d' ),
				'grupo_id'     => (int) ( $l['grupo_id'] ?? 0 ),
				'titular_id'   => (int) ( $l['titular_id'] ?? 0 ),
				'meio_id'      => (int) ( $l['meio_id'] ?? 0 ),
				'parcelas'     => max( 1, min( 120, (int) ( $l['parcelas'] ?? 1 ) ) ),
				'forma'        => in_array( $l['forma'] ?? '', array( 'credito', 'debito', 'pix', 'boleto', 'dinheiro' ), true ) ? $l['forma'] : '',
				'reembolsavel' => ! empty( $l['reembolsavel'] ),
			);
		}
		// O que a pessoa já ensinou (nota, loja corrigida, histórico, tipo de lugar) vale mais que o palpite da IA.
		foreach ( $out['lancamentos'] as $n => $l ) {
			$g = Carteiraok_Categorias::sugerir( $carteira_id, $l['descricao'], $l['tipo'] );
			if ( $g ) {
				$out['lancamentos'][ $n ]['grupo_id'] = $g;
			}
			// Nota ensinada: também completa a conta/cartão e de quem é, quando a frase não disse.
			$nota = Carteiraok_Categorias::nota_para( $carteira_id, $l['descricao'], (string) $texto . ' ' . $out['transcricao'] );
			if ( $nota ) {
				if ( $nota->meio_id && ! $l['meio_id'] ) {
					$out['lancamentos'][ $n ]['meio_id'] = (int) $nota->meio_id;
				}
				if ( $nota->titular_id && ! $l['titular_id'] ) {
					$out['lancamentos'][ $n ]['titular_id'] = (int) $nota->titular_id;
				}
			}
		}
		return $out;
	}

	/**
	 * Grava o que foi interpretado. Sem titular, usa a pessoa que mandou. Devolve ids (todos, para desfazer) e texto do resumo.
	 */
	public static function gravar( $carteira_id, $user_id, array $lancamentos, $origem = 'whatsapp' ) {
		$ids    = array();
		$linhas = array();
		$prim   = array(); // índice do pedido → id do 1º lançamento gravado
		$eu     = self::titular_da_pessoa( $carteira_id, $user_id );
		foreach ( $lancamentos as $k => $l ) {
			$r = Carteiraok_Lancamentos::gravar( $carteira_id, array(
				'tipo'              => $l['tipo'],
				'data'              => $l['data'],
				'valor'             => $l['valor'],
				'valor_em_centavos' => true,
				'descricao'         => $l['descricao'],
				'grupo_id'          => $l['grupo_id'],
				'titular_id'        => $l['titular_id'] ? $l['titular_id'] : $eu,
				'meio_id'           => $l['meio_id'],
				'parcelas'          => $l['parcelas'],
				'reembolsavel'      => $l['reembolsavel'] || ( 'saida' === $l['tipo'] && Carteiraok_Carteira::reembolsa( $carteira_id, $l['titular_id'] ? $l['titular_id'] : $eu ) ),
				'origem'            => $origem,
			), $user_id );
			if ( is_wp_error( $r ) ) {
				continue;
			}
			$ids        = array_merge( $ids, $r );
			$prim[ $k ] = (int) $r[0];
			$linhas[]   = self::descrever( $carteira_id, $r[0], $l['parcelas'], $l['valor'] );
		}
		return array( 'ids' => $ids, 'texto' => implode( "\n", $linhas ), 'primeiros' => $prim );
	}

	/**
	 * Disse a forma ("no cartão", "no pix") mas não o banco/cartão: se só existe um que serve, é ele. Senão 0 (pergunta depois).
	 */
	public static function meio_pela_forma( $carteira_id, $forma ) {
		if ( '' === (string) $forma ) {
			return 0;
		}
		$quer   = 'credito' === $forma ? 'cartao' : ( 'dinheiro' === $forma ? 'dinheiro' : 'banco' );
		$achados = array();
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			if ( $m->tipo === $quer ) {
				$achados[] = (int) $m->id;
			}
		}
		return 1 === count( $achados ) ? $achados[0] : 0;
	}

	/** Meios que servem para a forma: cartões para crédito; contas e dinheiro para o resto. */
	public static function meios_da_forma( $carteira_id, $forma ) {
		return array_values( array_filter( Carteiraok_Carteira::meios( $carteira_id ), function ( $m ) use ( $forma ) {
			return ( 'credito' === $forma ) === ( 'cartao' === $m->tipo );
		} ) );
	}

	/**
	 * Põe o meio num lançamento já gravado (e nas outras parcelas da compra) e refaz o mês: no cartão, a fatura
	 * em que a compra cai; fora dele, o mês da data. Devolve o texto "R$ 170,00 · Latam · fatura de janeiro".
	 */
	public static function definir_meio( $carteira_id, $id, $meio_id ) {
		global $wpdb;
		$t    = Carteiraok_DB::tabela( 'lancamentos' );
		$meio_id = (int) Carteiraok_Carteira::da_carteira( 'meios', $meio_id, $carteira_id );
		$l    = Carteiraok_Lancamentos::um( $carteira_id, (int) $id );
		if ( ! $l || ! $meio_id ) {
			return new WP_Error( 'meio', 'Não achei esse lançamento ou esse cartão/conta.' );
		}
		$meio = null;
		foreach ( Carteiraok_Carteira::meios( $carteira_id, false ) as $m ) {
			if ( (int) $m->id === $meio_id ) {
				$meio = $m;
			}
		}
		$serie = $l->compra_id ? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE carteira_id = %d AND compra_id = %d", $carteira_id, $l->compra_id ) ) : array( $l ); // phpcs:ignore
		$cartao = 'cartao' === $meio->tipo && $meio->dia_fechamento;
		$base   = $cartao ? Carteiraok_Util::mes_fatura( $l->data, $meio->dia_fechamento, $meio->dia_vencimento ) : Carteiraok_Util::mes( $l->data );
		$p0     = max( 1, (int) $l->parcela );
		foreach ( $serie as $s ) {
			$wpdb->update( $t, array(
				'meio_id'       => $meio_id,
				'competencia'   => Carteiraok_Util::somar_meses( $base, max( 1, (int) $s->parcela ) - $p0 ),
				'atualizado_em' => Carteiraok_Util::agora(),
			), array( 'id' => (int) $s->id, 'carteira_id' => (int) $carteira_id ) );
		}
		$total = 0;
		foreach ( $serie as $s ) {
			$total += (int) $s->valor_centavos;
		}
		return self::descrever( $carteira_id, (int) $l->id, max( 1, count( $serie ) ), $l->compra_id ? $total : (int) $l->valor_centavos );
	}

	public static function titular_da_pessoa( $carteira_id, $user_id ) {
		$u     = get_userdata( $user_id );
		$lista = array_values( array_filter( Carteiraok_Carteira::titulares( $carteira_id ), function ( $t ) {
			return 'pessoa' === $t->tipo;
		} ) );
		if ( ! $u || ! $lista ) {
			return 0;
		}
		// 1º: a ligação gravada (Minha conta › "Nos lançamentos, você é", ou o convite).
		$ligado = (int) get_user_meta( $user_id, self::META_TITULAR, true );
		foreach ( $lista as $t ) {
			if ( (int) $t->id === $ligado ) {
				return $ligado;
			}
		}
		// 2º: nome igual ao da conta. 3º: só um com o mesmo primeiro nome ("Pamila" = "Pamila Alana ...").
		$primeiro = function ( $n ) {
			$p = preg_split( '/\s+/', trim( strtolower( remove_accents( (string) $n ) ) ) );
			return (string) $p[0];
		};
		$achados = array();
		foreach ( $lista as $t ) {
			if ( $t->nome === $u->display_name ) {
				return (int) $t->id;
			}
			if ( '' !== $primeiro( $u->display_name ) && $primeiro( $t->nome ) === $primeiro( $u->display_name ) ) {
				$achados[] = (int) $t->id;
			}
		}
		return 1 === count( $achados ) ? $achados[0] : 0;
	}

	const META_TITULAR = 'carteiraok_titular';

	/** Liga a pessoa (usuário) ao nome dela em "De quem é". 0 desfaz. */
	public static function ligar_titular( $carteira_id, $user_id, $titular_id ) {
		$titular_id = (int) Carteiraok_Carteira::da_carteira( 'titulares', (int) $titular_id, $carteira_id );
		if ( $titular_id ) {
			update_user_meta( $user_id, self::META_TITULAR, $titular_id );
		} else {
			delete_user_meta( $user_id, self::META_TITULAR );
		}
		return $titular_id;
	}

	/** "✅ Saída R$ 120,00 · Posto · Combustível · Itaú · fatura de janeiro · Roni" */
	private static function descrever( $carteira_id, $id, $parcelas, $total ) {
		global $wpdb;
		$l = $wpdb->get_row( $wpdb->prepare(
			'SELECT l.*, g.nome AS grupo, t.nome AS titular, t.tipo AS titular_tipo, m.apelido AS meio, m.tipo AS meio_tipo FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' l
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'titulares' ) . ' t ON t.id = l.titular_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'meios' ) . ' m ON m.id = l.meio_id
			 WHERE l.id = %d AND l.carteira_id = %d',
			$id,
			$carteira_id
		) );
		if ( ! $l ) {
			return '';
		}
		$rot  = array( 'saida' => 'Saída', 'entrada' => 'Entrada', 'investimento' => 'Investimento' );
		$val  = Carteiraok_Util::moeda( $total ) . ( $parcelas > 1 ? ' em ' . (int) $parcelas . 'x' : '' );
		$fatura = '';
		if ( 'cartao' === $l->meio_tipo && $l->competencia ) {
			$meses  = array( 1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro' );
			$fatura = ( $parcelas > 1 ? '1ª parcela na fatura de ' : 'fatura de ' ) . $meses[ (int) substr( $l->competencia, 5, 2 ) ];
		}
		// Pessoa: só o primeiro nome (empresa fica com o nome inteiro).
		$quem = $l->titular;
		if ( $quem && 'pessoa' === $l->titular_tipo ) {
			$quem = strtok( trim( $quem ), ' ' );
		}
		$info = array_filter( array( $l->descricao, $l->grupo ? $l->grupo : 'sem grupo', $l->meio, $fatura, $quem ) );
		return '✅ ' . $rot[ $l->tipo ] . ' ' . $val . ' · ' . implode( ' · ', $info );
	}

	/** Resumo do mês em texto (WhatsApp). */
	public static function resumo_texto( $carteira_id ) {
		$mes = Carteiraok_Util::agora( 'Y-m-01' );
		$r   = Carteiraok_Lancamentos::resumo_mes( $carteira_id, $mes );
		$t   = '📊 *' . ucfirst( date_i18n( 'F', strtotime( $mes ) ) ) . " até agora*\n";
		$t  .= 'Entrou: ' . Carteiraok_Util::moeda( $r['entrada'] ) . "\n";
		$t  .= 'Saiu: ' . Carteiraok_Util::moeda( $r['saida'] ) . ( $r['previsto_saida'] ? ' (' . Carteiraok_Util::moeda( $r['previsto_saida'] ) . ' ainda previstos)' : '' ) . "\n";
		$t  .= ( $r['sobra'] >= 0 ? 'Sobra: ' : 'Falta: ' ) . Carteiraok_Util::moeda( abs( $r['sobra'] ) ) . "\n";
		if ( $r['por_grupo'] ) {
			$t .= "\nMaiores gastos:\n";
			foreach ( array_slice( $r['por_grupo'], 0, 3, true ) as $g => $v ) {
				$t .= '• ' . $g . ': ' . Carteiraok_Util::moeda( $v ) . "\n";
			}
		}
		if ( $r['a_receber'] ) {
			$t .= "\nA receber de volta: ";
			$p  = array();
			foreach ( $r['a_receber'] as $n => $v ) {
				$p[] = $n . ' ' . Carteiraok_Util::moeda( $v );
			}
			$t .= implode( ', ', $p ) . "\n";
		}
		return $t . "\nVer tudo: " . Carteiraok_Painel::url();
	}
}
