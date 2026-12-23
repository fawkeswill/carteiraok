<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Captura do celular: o aviso de compra/Pix vira um lançamento CONFIRMADO (0.52.0), com ajustes pelo WhatsApp.
 *
 * Rota: POST /wp-json/carteiraok/v1/captura, corpo JSON { chave, texto, app_origem?, data_hora? }.
 * No iPhone quem chama é o app Atalhos: automação "Transação" (pagamento pela Carteira/Apple Pay) ou "Mensagem"
 * (SMS do banco). No Android, MacroDroid/Tasker com o texto da notificação.
 *
 * Cada pessoa tem a sua chave (Minha conta). Guardamos só o hash dela (meta do usuário), nunca a chave.
 * O texto do aviso não é guardado: só o lançamento que sai dele.
 *
 * Passos: regras (valor, final do cartão) → IA leve (descrição, grupo, tipo; a mesma das frases do WhatsApp)
 * → anti-duplicidade (mesmo tipo e valor, ±1 dia, mesmo meio ou sem meio) → grava previsto, origem "captura"
 * → avisa no WhatsApp com Confirmar / Não é meu (só dentro da janela grátis de 24 h).
 * A fatura que chegar depois reconhece o previsto (mesma data, valor, cartão e mês) e confirma, sem repetir.
 */
class Carteiraok_Captura {

	const ROTA      = 'captura';
	const META      = 'carteiraok_captura_chave';
	const META_DATA = 'carteiraok_captura_desde';
	const POR_DIA   = 100;
	const OPC_CARTOES = 'carteiraok_cartoes_iphone_'; // + carteira: nome do cartão na Carteira do iPhone => cartão cadastrado // avisos por pessoa por dia (proteção contra automação em laço)

	public static function iniciar() {
		add_action( 'rest_api_init', array( __CLASS__, 'rotas' ) );
	}

	public static function ligada() {
		return (bool) Carteiraok_Util::config( 'captura_ligada' );
	}

	public static function url() {
		return rest_url( 'carteiraok/v1/' . self::ROTA );
	}

	/* ---------------- Chave de cada pessoa ---------------- */

	private static function hash( $chave ) {
		return hash_hmac( 'sha256', (string) $chave, wp_salt( 'auth' ) );
	}

	/** Cria (ou troca) a chave da pessoa. Devolve a chave em texto: é a única vez que ela aparece. */
	public static function nova_chave( $user_id ) {
		$chave = 'cok_' . wp_generate_password( 36, false, false );
		update_user_meta( $user_id, self::META, self::hash( $chave ) );
		update_user_meta( $user_id, self::META_DATA, Carteiraok_Util::agora() );
		return $chave;
	}

	public static function desligar( $user_id ) {
		delete_user_meta( $user_id, self::META );
		delete_user_meta( $user_id, self::META_DATA );
	}

	/** Desde quando a pessoa tem chave ('' = não tem). */
	public static function desde( $user_id ) {
		return get_user_meta( $user_id, self::META, true ) ? (string) get_user_meta( $user_id, self::META_DATA, true ) : '';
	}

	/** Dono da chave: [ user_id, carteira_id ] ou null. */
	public static function dono( $chave ) {
		$chave = trim( (string) $chave );
		if ( ! preg_match( '/^cok_[A-Za-z0-9]{36}$/', $chave ) ) {
			return null;
		}
		$us = get_users( array( 'meta_key' => self::META, 'meta_value' => self::hash( $chave ), 'number' => 1, 'fields' => 'ID' ) ); // phpcs:ignore
		if ( ! $us ) {
			return null;
		}
		$uid = (int) $us[0];
		$cid = Carteiraok_Carteira::da_pessoa( $uid );
		return $cid ? array( $uid, $cid ) : null;
	}

	/* ---------------- Rota ---------------- */

	public static function rotas() {
		register_rest_route( 'carteiraok/v1', '/' . self::ROTA, array(
			'methods'             => 'POST',
			'permission_callback' => '__return_true', // a chave é conferida dentro
			'callback'            => array( __CLASS__, 'rota' ),
		) );
	}

	private static function resposta( $situacao, $mensagem, $cod = 200, $extra = array() ) {
		return new WP_REST_Response( array( 'ok' => $cod < 300, 'situacao' => $situacao, 'mensagem' => $mensagem ) + $extra, $cod );
	}

	public static function rota( WP_REST_Request $req ) {
		nocache_headers();
		$p     = $req->get_json_params();
		$p     = is_array( $p ) ? $p : $req->get_params();
		$chave = (string) ( $p['chave'] ?? $req->get_header( 'x_carteiraok_chave' ) );
		if ( ! self::ligada() ) {
			return self::resposta( 'desligada', 'A captura do celular está desligada no Carteiraok.', 403 );
		}
		$dono = self::dono( $chave );
		if ( ! $dono ) {
			return self::resposta( 'chave', 'Chave inválida. Crie uma nova em Minha conta, no Carteiraok.', 401 );
		}
		list( $uid, $cid ) = $dono;
		$texto = trim( wp_strip_all_tags( (string) ( $p['texto'] ?? '' ) ) );
		if ( mb_strlen( $texto ) < 4 ) {
			return self::resposta( 'vazio', 'Não chegou o texto do aviso.', 400 );
		}
		$conta = 'carteiraok_captura_n_' . $uid . '_' . Carteiraok_Util::agora( 'Ymd' );
		$n     = (int) get_transient( $conta );
		if ( $n >= self::POR_DIA ) {
			return self::resposta( 'limite', 'Limite de avisos de hoje atingido.', 429 );
		}
		set_transient( $conta, $n + 1, DAY_IN_SECONDS );
		$r = self::processar( $cid, $uid, $texto, (string) ( $p['app_origem'] ?? '' ), (string) ( $p['data_hora'] ?? '' ), (string) ( $p['cartao'] ?? '' ) );
		self::anotar_tentativa( $uid, $r, $texto );
		return self::resposta( $r['situacao'], $r['mensagem'], 200, isset( $r['id'] ) ? array( 'id' => $r['id'] ) : array() );
	}

	/* ---------------- Últimas tentativas (para a pessoa ver em Minha conta) ---------------- */

	/**
	 * Guarda as 10 últimas tentativas por 3 dias: hora, resultado e o "formato" do texto, com letras trocadas por "a"
	 * e números por "9" ("Compra R$ 99,99 Aaaaaa"). Mostra se as variáveis do Atalhos chegaram sem guardar o aviso.
	 */
	private static function anotar_tentativa( $uid, $r, $texto ) {
		$lista   = get_transient( 'carteiraok_captura_diag_' . $uid );
		$lista   = is_array( $lista ) ? $lista : array();
		// Palavras do modelo ficam como estão ("Valor", "Comerciante", "Cartão" escritas = variável que não entrou).
		$partes  = preg_split( '/(\b(?:Compra|Valor|Comerciante|Cart[aã]o|final|Amount|Merchant|Card)\b)/iu', mb_substr( $texto, 0, 120 ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$formato = '';
		foreach ( $partes as $i => $pt ) {
			$formato .= $i % 2 ? $pt : preg_replace( array( '/\p{Lu}/u', '/\p{Ll}/u', '/\d/' ), array( 'A', 'a', '9' ), $pt );
		}
		array_unshift( $lista, array(
			'hora'     => Carteiraok_Util::agora(),
			'situacao' => (string) $r['situacao'],
			'mensagem' => mb_substr( (string) $r['mensagem'], 0, 200 ),
			'formato'  => $formato,
		) );
		set_transient( 'carteiraok_captura_diag_' . $uid, array_slice( $lista, 0, 10 ), 3 * DAY_IN_SECONDS );
	}

	public static function tentativas( $uid ) {
		$lista = get_transient( 'carteiraok_captura_diag_' . $uid );
		return is_array( $lista ) ? $lista : array();
	}

	/* ---------------- Entender o aviso ---------------- */

	/** Data do aviso: AAAA-MM-DD (aceita ISO, "dd/mm/aaaa hh:mm" ou vazio = hoje). */
	public static function data( $data_hora ) {
		$s = trim( (string) $data_hora );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $s, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			if ( preg_match( '/[T ]\d{2}:\d{2}.*(Z|[+\-]\d{2}:?\d{2})$/', $s ) ) {
				$ts = strtotime( $s ); // com fuso: converte para o horário da Bahia
				if ( $ts ) {
					return wp_date( 'Y-m-d', $ts, Carteiraok_Util::fuso() );
				}
			}
			return $m[1] . '-' . $m[2] . '-' . $m[3];
		}
		if ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{4})/', $s, $m ) && checkdate( (int) $m[2], (int) $m[1], (int) $m[3] ) ) {
			return sprintf( '%04d-%02d-%02d', $m[3], $m[2], $m[1] );
		}
		return Carteiraok_Util::agora( 'Y-m-d' );
	}

	/**
	 * Regras que valem para qualquer banco: valor ("R$ 1.234,56", "BRL 45,90", "45.90"), final do cartão
	 * ("final 1234", "•1234", "**** 1234") e parcelas ("em 3x"). Devolve [ valor (centavos), final4, parcelas ].
	 */
	public static function regras( $texto ) {
		$t     = (string) $texto;
		$valor = 0;
		if ( preg_match( '/(?:R\$|BRL)\s*(\d+[.,]\d{1,2}(?!\d)|\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?|\d+)/iu', $t, $m ) ) {
			$valor = abs( Carteiraok_Util::para_centavos( $m[1] ) ); // 45,90 · 45.90 (iPhone em inglês) · 1.234,56
		}
		if ( ! $valor && preg_match( '/(?<![\d.,])(\d{1,3}(?:\.\d{3})*,\d{2})(?![\d,])/u', $t, $m ) ) {
			$valor = abs( Carteiraok_Util::para_centavos( $m[1] ) ); // "Compra 45,90 em ..." (sem o R$)
		}
		$final = '';
		if ( preg_match( '/(?:final|termina(?:do)?\s+em|cart[aã]o(?:\s+\w+){0,3}?)\s*[:\-]?\s*(?:[•*x.]+\s*)?(\d{4})\b/iu', $t, $m )
			|| preg_match( '/(?:[•*]{1,4}|x{4})\s*(\d{4})\b/iu', $t, $m ) ) {
			$final = $m[1];
		}
		$parcelas = 1;
		if ( preg_match( '/\b(?:em\s+)?(\d{1,2})\s*x\b/iu', $t, $m ) && (int) $m[1] > 1 ) {
			$parcelas = min( 120, (int) $m[1] );
		}
		return array( $valor, $final, $parcelas );
	}

	/** Cartão cadastrado com esse final (só se for um). */
	private static function meio_pelo_final( $cid, $final ) {
		if ( '' === (string) $final ) {
			return 0;
		}
		$achados = array();
		foreach ( Carteiraok_Carteira::meios( $cid ) as $m ) {
			if ( (string) $m->final4 === (string) $final ) {
				$achados[] = (int) $m->id;
			}
		}
		return 1 === count( $achados ) ? $achados[0] : 0;
	}

	/* ---------------- Nome do cartão na Carteira do iPhone ---------------- */

	private static function chave_cartao( $nome ) {
		// Sem espaços: "NubankMastercard Gold" e "Nubank Mastercard Gold" são o mesmo cartão.
		return preg_replace( '/[^a-z0-9]+/', '', strtolower( remove_accents( (string) $nome ) ) );
	}

	/** Nomes vistos: [ chave => [ nome, meio, visto ] ]. */
	public static function cartoes_iphone( $cid ) {
		$l = get_option( self::OPC_CARTOES . (int) $cid, array() );
		return is_array( $l ) ? $l : array();
	}

	/**
	 * Cartão ligado ao nome para essa pessoa: `por[uid]` (cada celular pode ter o seu, como dois "Itaú
	 * Personnalité MC Black", um de cada) > `meio` (o mesmo para todos). 0 = não ligado.
	 */
	public static function meio_do_nome( array $item, $uid ) {
		if ( $uid && ! empty( $item['por'][ (int) $uid ] ) ) {
			return (int) $item['por'][ (int) $uid ];
		}
		return (int) ( $item['meio'] ?? 0 );
	}

	/** Cartão ligado a esse nome (anota o nome se é novo). 0 = ainda não ligado. */
	public static function cartao_do_iphone( $cid, $nome, $uid = 0 ) {
		$nome  = mb_substr( sanitize_text_field( $nome ), 0, 60 );
		$chave = self::chave_cartao( $nome );
		if ( '' === $chave || preg_match( '/R\$|\d+[.,]\d{2}\b/u', $nome ) ) {
			return 0; // vazio, ou veio o valor (a variável inteira "Entrada do Atalho" em vez de "Cartão")
		}
		$lista = self::cartoes_iphone( $cid );
		$meio  = isset( $lista[ $chave ] ) ? self::meio_do_nome( $lista[ $chave ], $uid ) : 0;
		if ( $meio && ! Carteiraok_Carteira::da_carteira( 'meios', $meio, $cid ) ) {
			$meio = 0; // cartão apagado
		}
		if ( ! isset( $lista[ $chave ] ) && count( $lista ) >= 40 ) {
			return 0;
		}
		$lista[ $chave ] = array_merge( $lista[ $chave ] ?? array( 'meio' => 0 ), array( 'nome' => $nome, 'visto' => Carteiraok_Util::agora() ) );
		update_option( self::OPC_CARTOES . (int) $cid, $lista, false );
		return $meio ? $meio : self::cartao_pelo_banco( $cid, $nome );
	}

	/** Inclui à mão um nome de cartão do iPhone (ou muda o cartão dele, se já existe). */
	public static function incluir_cartao_iphone( $cid, $nome, $meio_id ) {
		$nome  = mb_substr( sanitize_text_field( $nome ), 0, 60 );
		$chave = self::chave_cartao( $nome );
		$lista = self::cartoes_iphone( $cid );
		if ( '' === $chave || ( ! isset( $lista[ $chave ] ) && count( $lista ) >= 40 ) ) {
			return false;
		}
		if ( ! isset( $lista[ $chave ] ) ) {
			$lista[ $chave ] = array( 'nome' => $nome, 'meio' => 0, 'visto' => '' );
			update_option( self::OPC_CARTOES . (int) $cid, $lista, false );
		}
		return self::ligar_cartao_iphone( $cid, $chave, $meio_id );
	}

	public static function tirar_cartao_iphone( $cid, $chave ) {
		$lista = self::cartoes_iphone( $cid );
		unset( $lista[ $chave ] );
		update_option( self::OPC_CARTOES . (int) $cid, $lista, false );
	}

	/**
	 * Liga (ou desliga, meio 0) um nome do iPhone a um cartão da carteira. Também põe o cartão nas compras do
	 * celular ainda sem cartão que vieram com esse nome (guardado em `carteiraok_cap_nome_<id>` por 30 dias).
	 */
	public static function ligar_cartao_iphone( $cid, $chave, $meio_id, $uid = 0 ) {
		$lista = self::cartoes_iphone( $cid );
		if ( ! isset( $lista[ $chave ] ) ) {
			return false;
		}
		$meio_id = (int) Carteiraok_Carteira::da_carteira( 'meios', (int) $meio_id, $cid );
		if ( $uid ) {
			// Só no celular dessa pessoa.
			$lista[ $chave ]['por']          = (array) ( $lista[ $chave ]['por'] ?? array() );
			$lista[ $chave ]['por'][ $uid ] = $meio_id;
		} else {
			$lista[ $chave ]['meio'] = $meio_id;
			unset( $lista[ $chave ]['por'] );
		}
		update_option( self::OPC_CARTOES . (int) $cid, $lista, false );
		if ( $meio_id ) {
			global $wpdb;
			$t   = Carteiraok_DB::tabela( 'lancamentos' );
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE carteira_id = %d AND origem = 'captura' AND meio_id IS NULL AND ( parcela IS NULL OR parcela <= 1 ) AND criado_em >= %s AND ( %d = 0 OR lancado_por = %d )", $cid, gmdate( 'Y-m-d', strtotime( '-30 days' ) ), (int) $uid, (int) $uid ) ); // phpcs:ignore
			foreach ( $ids as $id ) {
				if ( get_transient( 'carteiraok_cap_nome_' . (int) $id ) === $chave ) {
					Carteiraok_Rapido::definir_meio( $cid, (int) $id, $meio_id );
					delete_transient( 'carteiraok_cap_nome_' . (int) $id );
				}
			}
		}
		return true;
	}

	/**
	 * Cartão pelo nome do banco no aviso ("... Cartão: Nubank"): só quando a carteira tem um único cartão daquele
	 * banco. Senão 0 (fica sem cartão, para escolher no painel). $titular_id fica para quando houver mais pistas.
	 */
	public static function cartao_pelo_banco( $cid, $texto, $titular_id = 0 ) {
		$cartoes = array_values( array_filter( Carteiraok_Carteira::meios( $cid ), function ( $m ) {
			return 'cartao' === $m->tipo;
		} ) );
		// O nome do cartão vem no fim do texto (depois do valor e da loja): procura do fim para o começo,
		// para "Compra R$ 30 Inter Shopping Bradesco" achar o Bradesco, não o Inter.
		$palavras = preg_split( '/[^a-z0-9]+/', strtolower( remove_accents( (string) $texto ) ), -1, PREG_SPLIT_NO_EMPTY );
		$banco    = '';
		for ( $i = count( $palavras ) - 1; $i >= 0 && '' === $banco; $i-- ) {
			$b = Carteiraok_Logos::pelo_apelido( $palavras[ $i ] . ( isset( $palavras[ $i + 1 ] ) ? ' ' . $palavras[ $i + 1 ] : '' ) );
			if ( '' === $b ) {
				$b = Carteiraok_Logos::pelo_apelido( $palavras[ $i ] );
			}
			$banco = $b;
		}
		if ( '' === $banco ) {
			return 0;
		}
		$do_banco = array_values( array_filter( $cartoes, function ( $m ) use ( $banco ) {
			return Carteiraok_Logos::banco( $m ) === $banco;
		} ) );
		// Os dois celulares têm todos os cartões do casal na Carteira: não dá para supor que quem pagou usou
		// um cartão dele. Só escolhe quando o banco tem um único cartão na carteira.
		return 1 === count( $do_banco ) ? (int) $do_banco[0]->id : 0;
	}

	/**
	 * Já existe um lançamento da mesma compra? Mesmo tipo, mesmo valor (ou a 1ª parcela dele), data a até 1 dia,
	 * e mesmo meio (ou um dos dois sem meio). Devolve o id ou 0.
	 */
	public static function ja_existe( $cid, $tipo, $valor, $data, $meio_id, $parcelas = 1 ) {
		global $wpdb;
		$t   = Carteiraok_DB::tabela( 'lancamentos' );
		$de  = gmdate( 'Y-m-d', strtotime( $data . ' 12:00:00 -1 day' ) );
		$ate = gmdate( 'Y-m-d', strtotime( $data . ' 12:00:00 +1 day' ) );
		$par = $parcelas > 1 ? intdiv( (int) $valor, (int) $parcelas ) : (int) $valor;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$t} WHERE carteira_id = %d AND tipo = %s AND data BETWEEN %s AND %s
			   AND ( valor_centavos = %d OR ( parcela = 1 AND ABS( valor_centavos - %d ) <= 2 ) )
			   AND ( meio_id IS NULL OR %d = 0 OR meio_id = %d )
			   AND NOT ( origem = 'captura' AND criado_em < %s )
			 ORDER BY ABS( DATEDIFF( data, %s ) ), id LIMIT 1",
			$cid, $tipo, $de, $ate, (int) $valor, $par, (int) $meio_id, (int) $meio_id,
			// Outra compra do celular só é a mesma se chegou há até 10 min (Apple Pay + SMS do mesmo pagamento);
			// dois cafés de R$ 5 no mesmo cartão em horas diferentes são duas compras.
			wp_date( 'Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS, Carteiraok_Util::fuso() ),
			$data
		) );
	}

	/**
	 * Transforma o aviso em lançamento previsto. Devolve [ situacao, mensagem, id? ].
	 * situacao: gravado | ja_existia | repetido | ignorado | erro.
	 */
	public static function processar( $cid, $uid, $texto, $app = '', $data_hora = '', $cartao_iphone = '' ) {
		$texto = mb_substr( $texto, 0, 800 );
		$data  = self::data( $data_hora );
		$app   = mb_substr( sanitize_text_field( $app ), 0, 40 );

		// O mesmo aviso duas vezes (automação disparou de novo): ignora por 30 minutos.
		$rep = 'carteiraok_captura_' . md5( $cid . '|' . $texto . '|' . $data );
		if ( get_transient( $rep ) ) {
			return array( 'situacao' => 'repetido', 'mensagem' => 'Este aviso já tinha chegado.' );
		}
		set_transient( $rep, 1, 30 * MINUTE_IN_SECONDS );

		list( $valor_r, $final, $parc_r ) = self::regras( $texto );
		$meio_r = self::meio_pelo_final( $cid, $final );
		if ( ! $meio_r && '' !== trim( $cartao_iphone ) ) {
			// Campo "cartao" do Atalhos (variável Cartão): o nome na Carteira do iPhone, ligado uma vez em Minha conta.
			$meio_r = self::cartao_do_iphone( $cid, $cartao_iphone, $uid );
		}

		$frase = 'Aviso do banco' . ( $app ? ' (' . $app . ')' : '' ) . ' recebido no celular em ' . $data . ': "' . $texto . '". '
			. 'É uma compra, pagamento, Pix enviado ou dinheiro recebido que JÁ aconteceu: lance com essa data. '
			. 'A descrição é o nome do estabelecimento ou da pessoa, curto e com iniciais maiúsculas (sem "compra aprovada"). '
			. 'Pix ou transferência recebida = entrada. Se for propaganda, limite, fatura fechada, código de segurança ou outro aviso que não é dinheiro saindo ou entrando, entendi=false.';
		$ia = Carteiraok_Rapido::interpretar( $cid, $uid, $frase );
		$l  = null;
		if ( ! is_wp_error( $ia ) ) {
			// Texto do modelo do Atalhos ("Compra R$ ..." da automação Transação) com valor: é compra com certeza,
			// mesmo quando o iPhone não manda a loja (caso real da Pamila, 19/12: "Compra R$R$ 3,02").
			// O campo "cartao" só vem da automação Transação (pagamento por aproximação): também é compra com certeza.
			$modelo = $valor_r && ( preg_match( '/^\s*Compra\b/iu', $texto ) || '' !== self::chave_cartao( $cartao_iphone ) );
			if ( ( ! $ia['entendi'] || 'lancar' !== $ia['intencao'] || ! $ia['lancamentos'] ) && $modelo ) {
				$l = null; // cai nas regras, logo abaixo
			} elseif ( ! $ia['entendi'] || 'lancar' !== $ia['intencao'] || ! $ia['lancamentos'] ) {
				// A IA leu e disse que não é dinheiro mexendo (propaganda de limite, código, fatura fechada): ignora,
				// mesmo com "R$" no texto. As regras sozinhas só valem quando a IA não respondeu.
				return array( 'situacao' => 'ignorado', 'mensagem' => 'Não é uma compra nem um Pix: nada foi lançado.' );
			} else {
				$l = $ia['lancamentos'][0];
			}
		}
		if ( ! $l ) {
			if ( ! $valor_r ) {
				return array( 'situacao' => 'erro', 'mensagem' => 'Não consegui entender o valor deste aviso.' );
			}
			// Sem IA (fora do ar ou limite do dia): fica só o que as regras acharam.
			$l = array( 'tipo' => 'saida', 'valor' => $valor_r, 'descricao' => self::loja( $texto ), 'grupo_id' => Carteiraok_Categorias::sugerir( $cid, self::loja( $texto ) ), 'titular_id' => 0, 'meio_id' => 0, 'parcelas' => $parc_r, 'forma' => '', 'reembolsavel' => false );
		}
		// As regras valem mais que a IA no que elas sabem ler com certeza.
		if ( $valor_r ) {
			$l['valor'] = $valor_r;
		}
		$eu = Carteiraok_Rapido::titular_da_pessoa( $cid, $uid );
		if ( $meio_r ) {
			$l['meio_id'] = $meio_r;
		} elseif ( ! $l['meio_id'] ) {
			$l['meio_id'] = Carteiraok_Rapido::meio_pela_forma( $cid, $l['forma'] ?? '' );
		}
		if ( ! $meio_r && 'saida' === $l['tipo'] ) {
			// Apple Pay não manda o final, só o nome do cartão na Carteira ("Nubank"): acha pelo banco quando
			// só existe um cartão dele. Ganha da IA.
			$pelo_banco = self::cartao_pelo_banco( $cid, $texto, $l['titular_id'] ? (int) $l['titular_id'] : $eu );
			if ( $pelo_banco ) {
				$l['meio_id'] = $pelo_banco;
			}
		}
		if ( $parc_r > 1 ) {
			$l['parcelas'] = $parc_r;
		}
		if ( '' === trim( (string) $l['descricao'] ) ) {
			$l['descricao'] = self::loja( $texto );
		}

		$existe = self::ja_existe( $cid, $l['tipo'], $l['valor'], $data, $l['meio_id'], $l['parcelas'] );
		if ( $existe ) {
			return array( 'situacao' => 'ja_existia', 'mensagem' => 'Já estava lançado: ' . self::descrever( $cid, $existe ), 'id' => $existe );
		}

		$titular = $l['titular_id'] ? $l['titular_id'] : $eu;
		$ids     = Carteiraok_Lancamentos::gravar( $cid, array(
			'tipo'              => $l['tipo'],
			'data'              => $data,
			'valor'             => $l['valor'],
			'valor_em_centavos' => true,
			'descricao'         => $l['descricao'],
			'grupo_id'          => $l['grupo_id'],
			'titular_id'        => $titular,
			'meio_id'           => $l['meio_id'],
			'parcelas'          => $l['parcelas'],
			'reembolsavel'      => ! empty( $l['reembolsavel'] ) || ( 'saida' === $l['tipo'] && Carteiraok_Carteira::reembolsa( $cid, $titular ) ),
			'origem'            => 'captura',
			'status'            => 'confirmado', // 0.52.0: entra direto; a mensagem do WhatsApp deixa ajustar (a fatura reconhece pelo valor e data)
		), $uid );
		if ( is_wp_error( $ids ) ) {
			return array( 'situacao' => 'erro', 'mensagem' => $ids->get_error_message() );
		}
		$id    = (int) $ids[0];
		if ( '' !== self::chave_cartao( $cartao_iphone ) ) {
			// Guarda o nome do cartão desta compra: se ficou sem cartão, ou a pessoa trocar pelo WhatsApp, o sistema aprende.
			set_transient( 'carteiraok_cap_nome_' . $id, self::chave_cartao( $cartao_iphone ), 30 * DAY_IN_SECONDS );
		}
		$texto = self::descrever( $cid, $id, $l['parcelas'], $l['valor'] );
		self::avisar_whatsapp( $cid, $uid, $id, $texto );
		return array( 'situacao' => 'gravado', 'mensagem' => 'Lançado: ' . $texto, 'id' => $id );
	}

	/** Nome da loja pelas regras: o que vem depois de " em " / " no " / "Estabelecimento:" (sem a IA). */
	private static function loja( $texto ) {
		// Modelo do Atalhos: "Compra R$ 45,90 Posto Shell Itaú Visa" → o que vem depois do valor.
		if ( preg_match( '/^\s*(?:Compra\s*)?(?:(?:R\$|BRL)\s*)+[\d.,]+\s*(.*)$/isu', $texto, $m ) || preg_match( '/^\s*Compra\s*[\d.,]+\s*(.*)$/isu', $texto, $m ) ) {
			$resto = trim( preg_replace( '/\s*final\s*\d{4}\s*$/iu', '', $m[1] ) );
			return '' !== $resto ? mb_substr( $resto, 0, 60 ) : 'Compra pelo celular';
		}
		if ( preg_match( '/(?:estabelecimento|local|loja)\s*:\s*([^\n,;]{2,40})/iu', $texto, $m )
			|| preg_match( '/\b(?:em|no|na|para)\s+([A-Z0-9][^\n,;]{1,39}?)(?:\s+(?:no|com|cart[aã]o|final|em\s+\d|dia)\b|[,;.\n]|$)/u', $texto, $m ) ) {
			return mb_substr( trim( $m[1] ), 0, 60 );
		}
		return 'Compra pelo celular';
	}

	/** "Saída R$ 45,90 · Posto Shell · Combustível · Itaú •4443 · fatura de janeiro" */
	public static function descrever( $cid, $id, $parcelas = 0, $total = 0 ) {
		global $wpdb;
		$l = $wpdb->get_row( $wpdb->prepare(
			'SELECT l.*, g.nome AS grupo, m.apelido AS meio, m.tipo AS meio_tipo, m.final4 FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' l
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . Carteiraok_DB::tabela( 'meios' ) . ' m ON m.id = l.meio_id
			 WHERE l.id = %d AND l.carteira_id = %d',
			$id,
			$cid
		) );
		if ( ! $l ) {
			return '';
		}
		$parcelas = $parcelas ? (int) $parcelas : max( 1, (int) $l->parcelas );
		$total    = $total ? (int) $total : (int) $l->valor_centavos;
		$rot      = array( 'saida' => 'Saída', 'entrada' => 'Entrada', 'investimento' => 'Investimento' );
		$meses    = array( 1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro' );
		$fatura   = 'cartao' === $l->meio_tipo && $l->competencia ? 'fatura de ' . $meses[ (int) substr( $l->competencia, 5, 2 ) ] : '';
		$info     = array_filter( array(
			$l->descricao,
			$l->grupo ? $l->grupo : 'sem grupo',
			$l->meio ? $l->meio . ( $l->final4 ? ' •' . $l->final4 : '' ) : 'sem cartão/conta',
			$fatura,
		) );
		return ( $rot[ $l->tipo ] ?? 'Saída' ) . ' ' . Carteiraok_Util::moeda( $total ) . ( $parcelas > 1 ? ' em ' . $parcelas . 'x' : '' ) . ' · ' . implode( ' · ', $info );
	}

	/** Manda Confirmar / Não é meu, só se a pessoa falou com o robô nas últimas 23 h (mensagem grátis). */
	private static function avisar_whatsapp( $cid, $uid, $id, $texto ) {
		if ( ! Carteiraok_WhatsApp::ligado() ) {
			return;
		}
		foreach ( Carteiraok_Carteira::membros( $cid ) as $m ) {
			if ( (int) $m->user_id !== (int) $uid || ! $m->whatsapp || ! $m->wa_ultima ) {
				continue;
			}
			if ( strtotime( Carteiraok_Util::agora() ) - strtotime( $m->wa_ultima ) > 23 * HOUR_IN_SECONDS ) {
				return; // fora da janela: fica previsto no painel e a fatura confirma depois
			}
			$editar = Carteiraok_Painel::url( array( 'aba' => 'editar', 'id' => (int) $id ) );
			$botoes = Carteiraok_WhatsApp::botoes_fatura( $cid, array( (int) $id ) );
			if ( $botoes ) {
				$botoes[ 'capmais:' . (int) $id ] = 'Mais opções';
			} else {
				$botoes = array(
					'capg:' . (int) $id    => 'Mudar categoria',
					'capcart:' . (int) $id => 'Trocar cartão',
					'capmais:' . (int) $id => 'Mais opções',
				);
			}
			$r = Carteiraok_WhatsApp::enviar_botoes( Carteiraok_WhatsApp::destino( $m ), "📲 *Lancei pelo celular:*\n" . $texto . "\n\nEstá certo? Se foi parcelado, responda 3x (ou 2x, 4x…). Para outros ajustes, use os botões ou edite: " . $editar, $botoes );
			if ( is_wp_error( $r ) ) {
				Carteiraok_Log::erro( 'Captura: WhatsApp não enviado ao usuário ' . (int) $uid . ': ' . $r->get_error_message() );
			}
			return;
		}
	}

	/** Cartões para a lista "Trocar cartão": os de quem comprou primeiro, até 10. [ meio_id => [título, descrição] ] */
	public static function opcoes_cartao( $cid, $uid, $atual ) {
		$eu      = Carteiraok_Rapido::titular_da_pessoa( $cid, $uid );
		$cartoes = array_filter( Carteiraok_Carteira::meios( $cid ), function ( $m ) use ( $atual ) {
			return 'cartao' === $m->tipo && (int) $m->id !== (int) $atual;
		} );
		usort( $cartoes, function ( $a, $b ) use ( $eu ) {
			return ( (int) $b->titular_id === $eu ) <=> ( (int) $a->titular_id === $eu );
		} );
		$op = array();
		foreach ( array_slice( $cartoes, 0, 10 ) as $m ) {
			$op[ (int) $m->id ] = array( $m->apelido . ( $m->final4 ? ' •' . $m->final4 : '' ), (int) $m->titular_id === $eu ? 'seu' : '' );
		}
		return $op;
	}

	/**
	 * Troca o cartão de uma compra do celular (botão do WhatsApp) e aprende: se a compra veio com o nome do
	 * cartão do iPhone, esse nome passa a ser esse cartão NO CELULAR DE QUEM COMPROU (o outro não muda).
	 */
	public static function trocar_cartao( $cid, $uid, $id, $meio_id ) {
		$r = Carteiraok_Rapido::definir_meio( $cid, (int) $id, (int) $meio_id );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$l = Carteiraok_Lancamentos::um( $cid, (int) $id );
		if ( $l && 'previsto' === $l->status && 'captura' === $l->origem ) {
			Carteiraok_Lancamentos::confirmar( $cid, (int) $id ); // escolher o cartão já confirma a compra
		}
		$chave = get_transient( 'carteiraok_cap_nome_' . (int) $id );
		if ( $chave && $l && 'captura' === $l->origem ) {
			$dono = (int) $l->lancado_por ? (int) $l->lancado_por : (int) $uid;
			if ( self::ligar_cartao_iphone( $cid, $chave, (int) $meio_id, $dono ) ) {
				$lista = self::cartoes_iphone( $cid );
				$r    .= "\n\n📌 Aprendi: no seu celular, \"" . ( $lista[ $chave ]['nome'] ?? '' ) . '" é este cartão.';
			}
		}
		return $r;
	}

	/**
	 * Categorias para a lista "Mudar categoria" (≤10): as mais usadas nos últimos 120 dias no mesmo tipo,
	 * depois as outras. [ grupo_id => [título, descrição] ]
	 */
	public static function opcoes_grupo( $cid, $tipo, $atual ) {
		global $wpdb;
		$t     = Carteiraok_DB::tabela( 'lancamentos' );
		$usos  = $wpdb->get_col( $wpdb->prepare( "SELECT grupo_id FROM {$t} WHERE carteira_id = %d AND tipo = %s AND grupo_id IS NOT NULL AND data >= %s GROUP BY grupo_id ORDER BY COUNT(*) DESC LIMIT 30", $cid, $tipo, gmdate( 'Y-m-d', strtotime( '-120 days' ) ) ) ); // phpcs:ignore
		$todos = array();
		foreach ( Carteiraok_Carteira::grupos( $cid, $tipo ) as $pai ) {
			$todos[ (int) $pai->id ] = array( $pai->nome, '' );
			foreach ( (array) ( $pai->filhos ?? array() ) as $f ) {
				$todos[ (int) $f->id ] = array( $f->nome, $pai->nome );
			}
		}
		$ordem = array_unique( array_merge( array_map( 'intval', $usos ), array_keys( $todos ) ) );
		$op    = array();
		foreach ( $ordem as $g ) {
			if ( isset( $todos[ $g ] ) && $g !== (int) $atual ) {
				$op[ $g ] = $todos[ $g ];
			}
			if ( count( $op ) >= 10 ) {
				break;
			}
		}
		return $op;
	}

	/** Muda a categoria da compra (todas as parcelas) e aprende a loja. */
	public static function mudar_grupo( $cid, $id, $grupo_id ) {
		global $wpdb;
		$l = Carteiraok_Lancamentos::um( $cid, (int) $id );
		$g = (int) Carteiraok_Carteira::da_carteira( 'grupos', (int) $grupo_id, $cid );
		if ( ! $l || ! $g ) {
			return new WP_Error( 'grupo', 'Não achei esse lançamento ou essa categoria.' );
		}
		$t = Carteiraok_DB::tabela( 'lancamentos' );
		if ( $l->compra_id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET grupo_id = %d, atualizado_em = %s WHERE carteira_id = %d AND compra_id = %d", $g, Carteiraok_Util::agora(), $cid, (int) $l->compra_id ) ); // phpcs:ignore
		} else {
			$wpdb->update( $t, array( 'grupo_id' => $g, 'atualizado_em' => Carteiraok_Util::agora() ), array( 'id' => (int) $l->id, 'carteira_id' => (int) $cid ) );
		}
		$guardou = Carteiraok_Categorias::aprender( $cid, $l->descricao, $g );
		return '✅ ' . self::descrever( $cid, (int) $id ) . ( $guardou ? "\n\n📌 Da próxima vez em " . $l->descricao . ' eu já coloco nessa categoria.' : '' );
	}

	/**
	 * Parcela uma compra gravada à vista (0.53.0). O Apple Pay não manda as parcelas: elas são escolhidas na
	 * maquininha, depois de aproximar. Troca o lançamento por N parcelas (no cartão, uma por fatura, a partir da
	 * mesma fatura), mantendo data, descrição, grupo, de quem é, cartão, origem, quem lançou e a hora do registro.
	 * Devolve [ ids, texto ] ou WP_Error.
	 */
	public static function parcelar( $cid, $id, $n ) {
		global $wpdb;
		$n = (int) $n;
		$l = Carteiraok_Lancamentos::um( $cid, (int) $id );
		if ( ! $l ) {
			return new WP_Error( 'parcelar', 'Esse lançamento não existe mais.' );
		}
		if ( $n < 2 || $n > 24 ) {
			return new WP_Error( 'parcelar', 'Escolha de 2 a 24 parcelas.' );
		}
		if ( $l->compra_id ) {
			return new WP_Error( 'parcelar', 'Essa compra já está em ' . (int) $l->parcelas . 'x. Para mudar o número de parcelas, use Editar no painel: ' . Carteiraok_Painel::url( array( 'aba' => 'editar', 'id' => (int) $l->id ) ) );
		}
		if ( 'saida' !== $l->tipo || (int) $l->valor_centavos <= 0 || $l->emprestimo_id || $l->recorrente_id ) {
			return new WP_Error( 'parcelar', 'Só dá para parcelar uma compra (saída) comum.' );
		}
		$meio   = $l->meio_id ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE id = %d AND carteira_id = %d', (int) $l->meio_id, (int) $cid ) ) : null;
		$cartao = $meio && 'cartao' === $meio->tipo && $meio->dia_fechamento && $meio->dia_vencimento;
		$t      = Carteiraok_DB::tabela( 'lancamentos' );

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->delete( $t, array( 'id' => (int) $l->id, 'carteira_id' => (int) $cid ) );
		$ids = Carteiraok_Lancamentos::gravar( $cid, array(
			'tipo'              => 'saida',
			'data'              => $l->data,
			'valor'             => (int) $l->valor_centavos,
			'valor_em_centavos' => true,
			'descricao'         => $l->descricao,
			'grupo_id'          => $l->grupo_id,
			'titular_id'        => $l->titular_id,
			'meio_id'           => $l->meio_id,
			'parcelas'          => $n,
			'reembolsavel'      => (int) $l->reembolsavel,
			'origem'            => $l->origem,
			'status'            => $l->status,
			// No cartão a 1ª parcela fica na fatura em que a compra estava (a pessoa pode ter mudado de fatura).
			'competencia'       => $cartao ? substr( (string) $l->competencia, 0, 7 ) : '',
			'documento_id'      => $l->documento_id,
		), (int) $l->lancado_por );
		if ( is_wp_error( $ids ) || ! $ids ) {
			$wpdb->query( 'ROLLBACK' );
			return is_wp_error( $ids ) ? $ids : new WP_Error( 'parcelar', 'Não foi possível parcelar agora.' );
		}
		// A 1ª parcela continua com a hora em que a compra foi registrada (o Histórico ordena por ela).
		$wpdb->update( $t, array( 'criado_em' => $l->criado_em ), array( 'id' => (int) $ids[0], 'carteira_id' => (int) $cid ) );
		$wpdb->query( 'COMMIT' );

		$nome = get_transient( 'carteiraok_cap_nome_' . (int) $l->id );
		if ( $nome ) {
			set_transient( 'carteiraok_cap_nome_' . (int) $ids[0], $nome, 30 * DAY_IN_SECONDS );
			delete_transient( 'carteiraok_cap_nome_' . (int) $l->id );
		}
		$ultima = Carteiraok_Lancamentos::um( $cid, (int) end( $ids ) );
		$meses  = array( 1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro' );
		$parc   = Carteiraok_Lancamentos::um( $cid, (int) ( $ids[1] ?? $ids[0] ) );
		$txt    = '✅ Parcelado: ' . self::descrever( $cid, (int) $ids[0], $n, (int) $l->valor_centavos )
			. "
" . $n . ' parcelas de ' . Carteiraok_Util::moeda( (int) $parc->valor_centavos )
			. ( $cartao && $ultima ? ', até a fatura de ' . $meses[ (int) substr( $ultima->competencia, 5, 2 ) ] : '' ) . '.';
		return array( $ids, $txt );
	}

	/** Última compra do celular dessa pessoa, nas últimas 24 h, ainda à vista (para a resposta "3x" no WhatsApp). */
	public static function ultima_a_vista( $cid, $uid ) {
		global $wpdb;
		$t = Carteiraok_DB::tabela( 'lancamentos' );
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM {$t} WHERE carteira_id = %d AND lancado_por = %d AND origem = 'captura' AND tipo = 'saida' AND compra_id IS NULL AND valor_centavos > 0 AND criado_em >= %s ORDER BY criado_em DESC, id DESC LIMIT 1",
			(int) $cid,
			(int) $uid,
			wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS, Carteiraok_Util::fuso() )
		) );
	}

	/** Botões do WhatsApp. Devolve o texto da resposta. */
	public static function botao( $cid, $acao, $id ) {
		$l = Carteiraok_Lancamentos::um( $cid, (int) $id );
		if ( ! $l ) {
			return 'Esse lançamento não existe mais. Veja no painel: ' . Carteiraok_Painel::url();
		}
		if ( 'capno' === $acao ) {
			Carteiraok_Lancamentos::apagar( $cid, (int) $id, true );
			return '🗑️ Apagado: ' . $l->descricao . ' (' . Carteiraok_Util::moeda( abs( (int) $l->valor_centavos ) ) . ').';
		}
		if ( 'previsto' === $l->status ) {
			Carteiraok_Lancamentos::confirmar( $cid, (int) $id );
		}
		return '✅ Confirmado: ' . self::descrever( $cid, (int) $id ) . "\n\nSe o grupo ou o cartão ficou errado, corrija em " . Carteiraok_Painel::url() . '.';
	}
}
