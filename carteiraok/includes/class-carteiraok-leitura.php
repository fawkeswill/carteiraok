<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Leitura de fatura de cartão, nota fiscal, comprovante e extrato pela IA.
 *
 * Fluxo: arquivo enviado → IA devolve os itens (rascunho, guardado em documentos.resumo) → o cliente confere
 * e grava. O arquivo NUNCA é guardado: é lido direto do upload temporário do PHP, que o apaga sozinho.
 * Fica só a "impressão" (hash) para avisar quando o mesmo arquivo é enviado de novo.
 *
 * Cuidados com dinheiro:
 * - Parcela n/N de fatura que já existe como prevista (lançada no mês anterior) é CONFIRMADA, não duplicada.
 * - Pagamento de fatura e transferência entre contas próprias não são gasto (o gasto já está no cartão).
 */
class Carteiraok_Leitura {

	const MAX_BYTES = 15728640; // 15 MB
	const TIPOS_ARQ = array(
		'application/pdf' => 'pdf',
		'image/jpeg'      => 'jpg',
		'image/png'       => 'png',
		'image/webp'      => 'webp',
		'image/heic'      => 'heic',
	);

	/** Tipos de item que não viram lançamento por padrão. */
	const IGNORAR = array( 'pagamento_fatura', 'transferencia' );

	public static function esquema() {
		return array(
			'type'       => 'OBJECT',
			'properties' => array(
				'tipo_documento' => array( 'type' => 'STRING', 'enum' => array( 'fatura_cartao', 'nota_fiscal', 'comprovante', 'extrato_bancario', 'outro' ) ),
				'emissor'        => array( 'type' => 'STRING', 'description' => 'Banco, loja ou empresa que emitiu o documento.' ),
				'final_cartao'   => array( 'type' => 'STRING', 'description' => 'Só os 4 últimos dígitos do cartão ou da conta, se aparecerem.' ),
				'vencimento'     => array( 'type' => 'STRING', 'description' => 'Fatura: data de vencimento AAAA-MM-DD.' ),
				'total'          => array( 'type' => 'NUMBER', 'description' => 'Fatura: total a pagar. Nota/comprovante: valor pago.' ),
				'aviso'          => array( 'type' => 'STRING', 'description' => 'Problema na leitura (página ilegível, documento cortado), ou vazio.' ),
				'itens'          => array(
					'type'  => 'ARRAY',
					'items' => array(
						'type'       => 'OBJECT',
						'properties' => array(
							'data'      => array( 'type' => 'STRING', 'description' => 'AAAA-MM-DD da compra ou movimento.' ),
							'descricao' => array( 'type' => 'STRING', 'description' => 'Estabelecimento ou descrição curta, sem o texto da parcela.' ),
							'valor'     => array( 'type' => 'NUMBER', 'description' => 'Valor positivo em reais (da parcela, se parcelado).' ),
							'tipo'      => array( 'type' => 'STRING', 'enum' => array( 'saida', 'entrada', 'pagamento_fatura', 'transferencia', 'estorno', 'encargo' ) ),
							'parcela'   => array( 'type' => 'INTEGER', 'description' => 'Número desta parcela (ex.: 3 em "03/10"), ou 0.' ),
							'parcelas'  => array( 'type' => 'INTEGER', 'description' => 'Total de parcelas (ex.: 10 em "03/10"), ou 0.' ),
							'grupo_id'  => array( 'type' => 'INTEGER', 'description' => 'id do grupo da lista que melhor descreve o gasto, ou 0.' ),
							'cartao'    => array( 'type' => 'STRING', 'description' => 'Fatura com mais de um cartão: 4 últimos dígitos do cartão em cuja parte da fatura este item aparece; senão vazio.' ),
							'portador'  => array( 'type' => 'STRING', 'description' => 'Fatura com mais de um cartão: só o PRIMEIRO nome impresso na parte deste cartão; senão vazio.' ),
							'sentido'   => array( 'type' => 'STRING', 'enum' => array( 'saiu', 'entrou' ), 'description' => 'Extrato, só em transferencia: saiu = débito desta conta; entrou = crédito nesta conta.' ),
							'outra_conta' => array( 'type' => 'STRING', 'description' => 'Extrato, só em transferencia: banco/conta do outro lado como está escrito (ex.: "Nubank", "Inter 1234"); vazio se não aparece.' ),
							'secao'     => array( 'type' => 'STRING', 'enum' => array( 'lancamentos', 'parcelados', 'proximas_faturas' ), 'description' => 'Fatura: seção onde a linha aparece. proximas_faturas = lista de parcelas que vencem nas PRÓXIMAS faturas; parcelados = seção à parte de compras parceladas desta fatura; lancamentos = o resto.' ),
							'pagamento' => array( 'type' => 'STRING', 'enum' => array( 'nao_informado', 'credito', 'debito', 'pix', 'boleto', 'dinheiro', 'outro' ), 'description' => 'Comprovante/nota/print de compra: como esta parte foi paga (cartão de crédito, débito, Pix, boleto, dinheiro); nao_informado em fatura, extrato ou se não aparecer.' ),
						),
						'required'   => array( 'data', 'descricao', 'valor', 'tipo' ),
					),
				),
			),
			'required'   => array( 'tipo_documento', 'itens' ),
		);
	}

	/** Lista "id: Grupo > Subgrupo" para a IA escolher. */
	private static function lista_grupos( $carteira_id ) {
		$linhas = array();
		foreach ( array( 'saida' => 'SAÍDAS', 'entrada' => 'ENTRADAS' ) as $tipo => $rot ) {
			$linhas[] = $rot . ':';
			foreach ( Carteiraok_Carteira::grupos( $carteira_id, $tipo ) as $g ) {
				if ( ! $g->filhos ) {
					$linhas[] = $g->id . ': ' . $g->nome;
				}
				foreach ( $g->filhos as $f ) {
					$linhas[] = $f->id . ': ' . $g->nome . ' > ' . $f->nome;
				}
			}
		}
		return implode( "\n", $linhas );
	}

	private static function instrucao( $carteira_id, $texto_cliente ) {
		$hoje = Carteiraok_Util::agora( 'Y-m-d' );
		return "Você lê documentos financeiros brasileiros para um app de controle financeiro. Hoje é {$hoje}.\n"
			. "Identifique o tipo do documento e extraia os lançamentos.\n\n"
			. "Regras:\n"
			. "- FATURA DE CARTÃO: um item por linha de compra, com a data da compra. Parcelado (\"PARC 03/10\", \"3/10\", \"03 DE 10\"): valor da PARCELA, parcela=3, parcelas=10, e tire o texto da parcela da descrição. "
			. "\"Pagamento efetuado\"/\"pagamento recebido\" = pagamento_fatura. Estorno/crédito/devolução = estorno. Juros, multa, IOF, anuidade, encargos = encargo. Se a fatura tiver vários cartões (titular e adicionais), é UMA fatura só: traga os itens de todos e use em final_cartao o final do cartão principal (o primeiro que aparece, do titular) e, em cada item, cartao (final do cartão daquela parte) e portador (só o primeiro nome impresso naquela parte). Não traga o resumo nem o \"total da fatura anterior\". "
			. "total = \"total desta fatura\" (o valor a pagar desta fatura, não o mínimo nem o total financiado). "
			. "Traga TODAS as linhas de compra como aparecem, mesmo quando a mesma compra se repete em outra seção (o app confere os repetidos com o cliente), e diga a seção em secao: lista de parcelas das próximas faturas (\"compras parceladas - próximas faturas\", \"lançamentos futuros\") = proximas_faturas; seção à parte de compras parceladas desta fatura = parcelados; o resto = lancamentos. Não traga as linhas de subtotal (\"próxima fatura\", \"demais faturas\", \"total para próximas faturas\").\n"
			. "- NOTA FISCAL OU CUPOM: UM item só com o total pago e o nome do estabelecimento (não liste produto a produto).\n"
			. "- COMPROVANTE (Pix, boleto, transferência, recibo, print de compra em loja/app): um item. Recebido = entrada; pago = saida.\n"
			. "- COMPRA PARCELADA NO CARTÃO DE CRÉDITO em comprovante, nota ou print de compra (\"5x R$ 35,96\", \"5x de 35,96 sem juros\", \"em 5 vezes\"): UM item com o valor da PARCELA (35,96), parcela=1, parcelas=5; total = valor total da compra (179,80); final_cartao = 4 últimos dígitos do cartão, se aparecerem. À vista, débito, Pix ou boleto: parcela=0, parcelas=0.\n"
			. "- PAGAMENTO DIVIDIDO em comprovante, nota ou print (ex.: R$ 200,00 no Pix + R$ 170,00 no cartão): UM item por forma de pagamento, mesma descrição e data, cada um com o seu valor e pagamento (pix, credito, debito, boleto, dinheiro); no item do cartão, cartao = 4 últimos dígitos dele e, se parcelado, parcela=1 e parcelas=N com o valor da parcela; total = total da compra. Pagamento de uma forma só: um item, com pagamento preenchido.\n"
			. "- EXTRATO BANCÁRIO: um item por movimento. Crédito = entrada; débito = saida. Pagamento de fatura de cartão = pagamento_fatura. Transferência entre contas do mesmo titular ou aplicação/resgate = transferencia (diga em sentido se saiu ou entrou nesta conta e, em outra_conta, o banco/conta do outro lado como aparece). Ignore linhas de saldo.\n"
			. "- Datas sem ano: use o ano coerente com o vencimento ou com o período do documento.\n"
			. "- Valores sempre positivos, em reais, com centavos.\n"
			. "- final_cartao: só os 4 últimos dígitos. Nunca copie o número completo do cartão, CPF ou dados de acesso.\n"
			. "- grupo_id: escolha da lista abaixo o grupo mais provável para cada item (0 se não souber). Ex.: posto = Combustível; mercado = Supermercado; farmácia = Farmácia; padaria = Padaria.\n\n"
			. "Grupos do cliente:\n" . self::lista_grupos( $carteira_id )
			. ( '' !== trim( (string) $texto_cliente ) ? "\n\nObservação do cliente sobre este envio: " . mb_substr( trim( (string) $texto_cliente ), 0, 500 ) : '' );
	}

	/**
	 * Lê um arquivo enviado e guarda o rascunho. Devolve id do documento ou WP_Error.
	 * $arquivo: entrada de $_FILES (tmp_name, name, size, error).
	 */
	public static function ler_upload( $carteira_id, $user_id, array $arquivo, $observacao = '', $canal = 'painel' ) {
		$bin = self::receber_upload( $arquivo );
		return is_wp_error( $bin ) ? $bin : self::ler_conteudo( $carteira_id, $user_id, $bin, $observacao, $canal );
	}

	/** Conteúdo do arquivo enviado pelo formulário, ou WP_Error. O arquivo não é guardado. */
	public static function receber_upload( array $arquivo ) {
		if ( ! empty( $arquivo['error'] ) || empty( $arquivo['tmp_name'] ) || ! is_uploaded_file( $arquivo['tmp_name'] ) ) {
			return new WP_Error( 'upload', 'O arquivo não chegou. Tente de novo.' );
		}
		if ( (int) $arquivo['size'] > self::MAX_BYTES ) {
			return new WP_Error( 'tamanho', 'O arquivo passa de 15 MB. Mande só as páginas com os lançamentos.' );
		}
		return self::arrumar( (string) file_get_contents( $arquivo['tmp_name'] ) ); // phpcs:ignore
	}

	/**
	 * Arquivo com lixo antes do PDF (ex.: fatura do Inter baixada com 456 KB de zeros no começo):
	 * o Firefox abre, os outros leitores mostram em branco. Corta tudo antes de "%PDF-" quando o que vem
	 * antes é só zero/espaço, ou é curto (até 1 KB, o que a norma do PDF tolera). Outros arquivos voltam iguais.
	 */
	public static function arrumar( $bin ) {
		$bin = (string) $bin;
		if ( '' === $bin || 0 === strpos( $bin, '%PDF' ) || '' !== self::mime( $bin ) ) {
			return $bin;
		}
		$pos = strpos( substr( $bin, 0, 4 * MB_IN_BYTES ), '%PDF-' );
		if ( false === $pos ) {
			return $bin;
		}
		$antes = substr( $bin, 0, $pos );
		if ( $pos <= 1024 || '' === trim( $antes, "\0 \t\r\n" ) ) {
			return substr( $bin, $pos );
		}
		return $bin;
	}

	/** Leitura completa, esperando a IA (WhatsApp e testes). Devolve id do documento ou WP_Error. */
	public static function ler_conteudo( $carteira_id, $user_id, $bin, $observacao = '', $canal = 'painel' ) {
		$bin = self::arrumar( $bin );
		$id = self::preparar( $carteira_id, $user_id, $bin, $canal );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		$doc = self::documento( $carteira_id, $id );
		if ( $doc && 'lido' === $doc->status ) {
			return $id;
		}
		$r = self::processar( $carteira_id, $user_id, $id, $bin, $observacao );
		return is_wp_error( $r ) ? $r : $id;
	}

	/**
	 * Confere o arquivo e cria o registro "lendo" (sem gastar IA). Devolve o id do documento ou WP_Error.
	 * Mesmo arquivo já lido e esperando conferência devolve o id antigo, sem ler de novo.
	 */
	public static function preparar( $carteira_id, $user_id, $bin, $canal = 'painel' ) {
		global $wpdb;
		if ( '' === (string) $bin ) {
			return new WP_Error( 'vazio', 'O arquivo está vazio.' );
		}
		$mime = self::mime( $bin );
		if ( ! isset( self::TIPOS_ARQ[ $mime ] ) ) {
			return new WP_Error( 'tipo', 'Mande um PDF ou uma foto (JPG ou PNG).' );
		}
		if ( 'application/pdf' === $mime && self::pdf_com_senha( $bin ) ) {
			return new WP_Error( 'senha', 'Este PDF tem senha (muitos bancos protegem a fatura com parte do CPF). Abra no celular e use "Imprimir → Salvar como PDF", ou mande um print das páginas.' );
		}
		$hash   = hash( 'sha256', $bin );
		$tabela = Carteiraok_DB::tabela( 'documentos' );
		$antes  = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, criado_em FROM {$tabela} WHERE carteira_id = %d AND hash = %s ORDER BY id DESC LIMIT 1", $carteira_id, $hash ) ); // phpcs:ignore
		if ( $antes && 'gravado' === $antes->status ) {
			return new WP_Error( 'repetido', 'Este mesmo arquivo já foi lido e lançado antes.' );
		}
		if ( $antes && 'lido' === $antes->status ) {
			return (int) $antes->id; // já lido e esperando conferência: não gasta IA de novo
		}
		if ( $antes && 'lendo' === $antes->status && strtotime( $antes->criado_em ) > strtotime( Carteiraok_Util::agora() ) - 3 * MINUTE_IN_SECONDS ) {
			return (int) $antes->id; // mandou duas vezes seguidas: espera a primeira leitura
		}
		$wpdb->insert( $tabela, array(
			'carteira_id' => (int) $carteira_id,
			'enviado_por' => (int) $user_id,
			'canal'       => $canal,
			'mime'        => $mime,
			'hash'        => $hash,
			'status'      => 'lendo',
			'criado_em'   => Carteiraok_Util::agora(),
		) );
		return (int) $wpdb->insert_id;
	}

	/** Chama a IA e guarda o rascunho ("lido") ou o motivo do erro ("erro"). Pode levar até ~2 min. */
	public static function processar( $carteira_id, $user_id, $doc_id, $bin, $observacao = '' ) {
		global $wpdb;
		$tabela = Carteiraok_DB::tabela( 'documentos' );
		$falha  = function ( $msg ) use ( $wpdb, $tabela, $doc_id ) {
			$wpdb->update( $tabela, array( 'status' => 'erro', 'resumo' => wp_json_encode( array( 'erro' => $msg ) ) ), array( 'id' => (int) $doc_id ) );
			return new WP_Error( 'ia', $msg );
		};
		$partes = array(
			array( 'text' => self::instrucao( $carteira_id, $observacao ) ),
			array( 'inline_data' => array( 'mime_type' => self::mime( $bin ), 'data' => base64_encode( $bin ) ) ), // phpcs:ignore
		);
		// Fatura longa (150 linhas) leva ~85 s; a hospedagem deixa o processo de fundo viver ~120 s.
		$r = Carteiraok_IA::gerar( (string) Carteiraok_Util::config( 'gemini_modelo_pdf' ), $partes, self::esquema(), $carteira_id, $user_id, 'leitura', 110 );
		unset( $bin, $partes );
		if ( 'ok' !== $r['status'] ) {
			return $falha( $r['mensagem'] );
		}
		$dados = self::limpar( $r['dados'] );
		// O que o cliente escreveu junto ("cartão 0909", "no nubank") vale mais do que o papel.
		$dados['meio_cliente'] = self::meio_do_texto( $carteira_id, $observacao );
		if ( ! $dados['itens'] ) {
			return $falha( 'Não encontrei lançamentos neste arquivo.' . ( $dados['aviso'] ? ' (' . $dados['aviso'] . ')' : '' ) );
		}
		$wpdb->update( $tabela, array(
			'tipo'   => $dados['tipo_documento'],
			'status' => 'lido',
			'resumo' => wp_json_encode( $dados ),
		), array( 'id' => (int) $doc_id ) );
		Carteiraok_Log::info( 'Leitura ' . (int) $doc_id . ' (' . $dados['tipo_documento'] . ', ' . count( $dados['itens'] ) . ' itens) na carteira ' . (int) $carteira_id . '.' );
		return true;
	}

	/** Tipo real do arquivo pelos primeiros bytes (não confia no nome nem no que o navegador diz). */
	public static function mime( $bin ) {
		$ini = substr( (string) $bin, 0, 16 );
		if ( 0 === strpos( $ini, '%PDF' ) ) {
			return 'application/pdf';
		}
		if ( 0 === strpos( $ini, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( 0 === strpos( $ini, "\x89PNG" ) ) {
			return 'image/png';
		}
		if ( 0 === strpos( $ini, 'RIFF' ) && 'WEBP' === substr( $ini, 8, 4 ) ) {
			return 'image/webp';
		}
		if ( 'ftyp' === substr( $ini, 4, 4 ) && preg_match( '/heic|heix|mif1/', substr( $ini, 8, 8 ) ) ) {
			return 'image/heic';
		}
		return '';
	}

	private static function pdf_com_senha( $bin ) {
		return (bool) preg_match( '#/Encrypt\s#', (string) $bin );
	}

	/** Normaliza a resposta da IA: valores em centavos, datas válidas, final com 4 dígitos. */
	public static function limpar( array $d ) {
		$tipos = array( 'fatura_cartao', 'nota_fiscal', 'comprovante', 'extrato_bancario', 'outro' );
		$out   = array(
			'tipo_documento' => in_array( $d['tipo_documento'] ?? '', $tipos, true ) ? $d['tipo_documento'] : 'outro',
			'emissor'        => mb_substr( sanitize_text_field( (string) ( $d['emissor'] ?? '' ) ), 0, 60 ),
			'final_cartao'   => Carteiraok_Util::final4( $d['final_cartao'] ?? '' ),
			'vencimento'     => self::data( $d['vencimento'] ?? '' ),
			'total'          => isset( $d['total'] ) ? (int) round( abs( (float) $d['total'] ) * 100 ) : 0,
			'aviso'          => mb_substr( sanitize_text_field( (string) ( $d['aviso'] ?? '' ) ), 0, 200 ),
			'itens'          => array(),
		);
		$tipos_item = array( 'saida', 'entrada', 'pagamento_fatura', 'transferencia', 'estorno', 'encargo' );
		foreach ( (array) ( $d['itens'] ?? array() ) as $i ) {
			$valor = (int) round( abs( (float) ( $i['valor'] ?? 0 ) ) * 100 );
			if ( $valor <= 0 ) {
				continue;
			}
			$parcelas = max( 0, min( 120, (int) ( $i['parcelas'] ?? 0 ) ) );
			$parcela  = max( 0, min( $parcelas, (int) ( $i['parcela'] ?? 0 ) ) );
			if ( $parcelas < 2 || $parcela < 1 ) {
				$parcelas = 0;
				$parcela  = 0;
			}
			$out['itens'][] = array(
				'data'      => self::data( $i['data'] ?? '' ) ?: ( $out['vencimento'] ?: Carteiraok_Util::agora( 'Y-m-d' ) ),
				'descricao' => mb_substr( sanitize_text_field( (string) ( $i['descricao'] ?? '' ) ), 0, 160 ),
				'valor'     => $valor,
				'tipo'      => in_array( $i['tipo'] ?? '', $tipos_item, true ) ? $i['tipo'] : 'saida',
				'parcela'   => $parcela,
				'parcelas'  => $parcelas,
				'grupo_id'  => max( 0, (int) ( $i['grupo_id'] ?? 0 ) ),
				'cartao'    => Carteiraok_Util::final4( $i['cartao'] ?? '' ),
				'portador'  => mb_substr( (string) strtok( sanitize_text_field( (string) ( $i['portador'] ?? '' ) ) . ' ', ' ' ), 0, 30 ),
				'secao'     => in_array( $i['secao'] ?? '', array( 'parcelados', 'proximas_faturas' ), true ) ? $i['secao'] : 'lancamentos',
				'pagamento' => in_array( $i['pagamento'] ?? '', array( 'credito', 'debito', 'pix', 'boleto', 'dinheiro', 'outro' ), true ) ? $i['pagamento'] : '',
				'sentido'   => in_array( $i['sentido'] ?? '', array( 'saiu', 'entrou' ), true ) ? $i['sentido'] : '',
				'outra_conta' => mb_substr( sanitize_text_field( (string) ( $i['outra_conta'] ?? '' ) ), 0, 60 ),
			);
		}
		return $out;
	}

	private static function data( $v ) {
		$v  = substr( trim( (string) $v ), 0, 10 );
		$dt = DateTime::createFromFormat( '!Y-m-d', $v );
		return $dt && $dt->format( 'Y-m-d' ) === $v ? $v : '';
	}

	/* ---------------- Rascunho para conferência ---------------- */

	public static function documento( $carteira_id, $id ) {
		global $wpdb;
		$d = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'documentos' ) . ' WHERE id = %d AND carteira_id = %d', $id, $carteira_id ) );
		if ( $d ) {
			$d->dados = json_decode( (string) $d->resumo, true );
		}
		return $d;
	}

	public static function pendentes( $carteira_id ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT id, tipo, status, criado_em, resumo FROM ' . Carteiraok_DB::tabela( 'documentos' ) . " WHERE carteira_id = %d AND status IN ('lido','lendo') ORDER BY id DESC LIMIT 10", $carteira_id ) );
	}

	/** Cartão ou banco que combina com o documento (pelo final e pelo emissor). */
	public static function meio_sugerido( $carteira_id, array $dados ) {
		if ( ! empty( $dados['meio_cliente'] ) && Carteiraok_Carteira::da_carteira( 'meios', (int) $dados['meio_cliente'], $carteira_id ) ) {
			return (int) $dados['meio_cliente'];
		}
		$tipo_meio = 'fatura_cartao' === $dados['tipo_documento'] ? 'cartao' : ( 'extrato_bancario' === $dados['tipo_documento'] ? 'banco' : '' );
		$melhor    = 0;
		$pontos    = 0;
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			$p = 0;
			if ( $dados['final_cartao'] && $m->final4 === $dados['final_cartao'] ) {
				$p += 10;
			}
			if ( $tipo_meio && $m->tipo === $tipo_meio ) {
				$p += 2;
			}
			if ( $dados['emissor'] && $m->apelido && false !== stripos( self::norm( $dados['emissor'] ), self::norm( strtok( $m->apelido, ' ' ) ) ) ) {
				$p += 3;
			}
			if ( $p > $pontos ) {
				$pontos = $p;
				$melhor = (int) $m->id;
			}
		}
		return $pontos >= 3 ? $melhor : 0;
	}

	/**
	 * Conta ou cartão citado no texto do cliente: final de 4 dígitos, apelido ou banco.
	 * Só aceita quando um único meio combina (dois possíveis = não adivinha).
	 */
	public static function meio_do_texto( $carteira_id, $texto ) {
		$txt = ' ' . self::norm( $texto ) . ' ';
		if ( '  ' === $txt ) {
			return 0;
		}
		$meios = Carteiraok_Carteira::meios( $carteira_id );
		// Do mais seguro ao mais solto: final do cartão, apelido inteiro, primeira palavra do apelido ou banco.
		foreach ( array( 'final', 'apelido', 'banco' ) as $passo ) {
			$achou = array();
			foreach ( $meios as $m ) {
				$ap = self::norm( $m->apelido );
				if ( 'final' === $passo ) {
					$nomes = array( (string) $m->final4 );
				} elseif ( 'apelido' === $passo ) {
					$nomes = false !== strpos( $ap, ' ' ) ? array( $ap ) : array();
				} else {
					$nomes = array( strtok( $ap, ' ' ), $m->instituicao && 'outro' !== $m->instituicao ? $m->instituicao : '' );
				}
				foreach ( array_filter( $nomes ) as $n ) {
					if ( strlen( $n ) >= 3 && false !== strpos( $txt, ' ' . $n . ' ' ) ) {
						$achou[ (int) $m->id ] = true;
						break;
					}
				}
			}
			if ( $achou ) {
				return 1 === count( $achou ) ? (int) key( $achou ) : 0;
			}
		}
		return 0;
	}

	private static function norm( $t ) {
		$t = remove_accents( mb_strtolower( (string) $t ) );
		return trim( preg_replace( '/[^a-z0-9 ]+/', ' ', $t ) );
	}

	/** Chave de "aprendizado": as duas primeiras palavras da descrição, sem números. */
	private static function chave_desc( $desc ) {
		$p = array_values( array_filter( explode( ' ', preg_replace( '/\d+/', ' ', self::norm( $desc ) ) ), function ( $x ) {
			return strlen( $x ) > 1;
		} ) );
		return implode( ' ', array_slice( $p, 0, 2 ) );
	}

	/**
	 * O que o cliente já escolheu antes para descrições parecidas: chave => [grupo_id, titular_id].
	 * É o "aprende com você" sem gastar IA.
	 */
	public static function memoria( $carteira_id ) {
		global $wpdb;
		$linhas = $wpdb->get_results( $wpdb->prepare(
			'SELECT descricao, grupo_id, titular_id FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . " WHERE carteira_id = %d AND descricao <> '' AND grupo_id IS NOT NULL ORDER BY id DESC LIMIT 1500",
			$carteira_id
		) );
		$m = array();
		foreach ( $linhas as $l ) {
			$k = self::chave_desc( $l->descricao );
			if ( '' !== $k && ! isset( $m[ $k ] ) ) {
				$m[ $k ] = array( (int) $l->grupo_id, (int) $l->titular_id );
			}
		}
		// Loja corrigida pela pessoa (Cadastros › Lugares e categorias, ou ao mudar a categoria) vale mais que o histórico.
		foreach ( Carteiraok_Categorias::correcoes( $carteira_id ) as $k => $g ) {
			$m[ $k ] = array( $g, isset( $m[ $k ] ) ? $m[ $k ][1] : 0 );
		}
		return $m;
	}

	/**
	 * Monta as linhas para a tela de conferência: sugestões de grupo/titular, competência e se já existe.
	 * $meio_id e $competencia podem vir da tela (o cliente trocou o cartão).
	 */
	/**
	 * $ajuste: meses a somar na fatura das compras no cartão de comprovante/nota (o cliente avisou que a fatura
	 * fechou diferente); null = o guardado no rascunho. $meios_item: n => meio_id escolhido na tela (pagamento dividido).
	 */
	public static function linhas_conferencia( $carteira_id, $doc, $meio_id = null, $competencia = null, $ajuste = null, array $meios_item = array() ) {
		$dados   = $doc->dados;
		$meio_id = null !== $meio_id ? (int) $meio_id : self::meio_sugerido( $carteira_id, $dados );
		$meio    = $meio_id ? self::meio( $carteira_id, $meio_id ) : null;
		$fatura  = 'fatura_cartao' === $dados['tipo_documento'];
		$ajuste  = max( -3, min( 3, null !== $ajuste ? (int) $ajuste : (int) ( $dados['ajuste'] ?? 0 ) ) );
		$dividido = self::dividido( $dados );
		if ( ! $meios_item && ! empty( $dados['meios_item'] ) ) {
			$meios_item = (array) $dados['meios_item']; // escolhido pelo WhatsApp para cada parte do pagamento
		}
		$todos   = array();
		foreach ( Carteiraok_Carteira::meios( $carteira_id ) as $m ) {
			$todos[ (int) $m->id ] = $m;
		}
		if ( ! $competencia && 'fatura_cartao' === $dados['tipo_documento'] && $dados['vencimento'] ) {
			$competencia = Carteiraok_Util::mes( $dados['vencimento'] );
		}
		$grupos_validos = array();
		foreach ( Carteiraok_Carteira::grupos( $carteira_id ) as $g ) {
			$grupos_validos[ $g->id ] = true;
			foreach ( $g->filhos as $f ) {
				$grupos_validos[ $f->id ] = true;
			}
		}
		$mem    = self::memoria( $carteira_id );
		$cartoes = self::cartoes_da_fatura( $carteira_id, $dados );
		$reemb   = array(); // pessoas marcadas "recebo de volta"
		foreach ( Carteiraok_Carteira::titulares( $carteira_id ) as $t ) {
			if ( $t->reembolsa ) {
				$reemb[ (int) $t->id ] = true;
			}
		}
		$linhas = array();
		foreach ( $dados['itens'] as $n => $i ) {
			$k       = self::chave_desc( $i['descricao'] );
			$lugar   = in_array( $i['tipo'] ?? '', array( 'saida', 'encargo' ), true ) && ! isset( $mem[ $k ] ) ? Carteiraok_Categorias::por_lugar( $carteira_id, $i['descricao'] ) : 0;
			$grupo   = isset( $mem[ $k ] ) ? $mem[ $k ][0] : ( $lugar && isset( $grupos_validos[ $lugar ] ) ? $lugar : ( isset( $grupos_validos[ $i['grupo_id'] ] ) ? $i['grupo_id'] : 0 ) );
			$cartao  = (string) ( $i['cartao'] ?? '' );
			$titular = isset( $mem[ $k ] ) && $mem[ $k ][1] ? $mem[ $k ][1] : ( $meio && $meio->titular_id ? (int) $meio->titular_id : 0 );
			// Fatura com cartão adicional: o dono do cartão daquela parte vale mais que a memória.
			if ( count( $cartoes ) > 1 && '' !== $cartao && ! empty( $cartoes[ $cartao ]['titular_id'] ) ) {
				$titular = $cartoes[ $cartao ]['titular_id'];
			}
			// Pagamento dividido (Pix + cartão): cada parte tem o seu meio. Senão, o meio do documento vale para tudo.
			$mi = $meio_id;
			if ( isset( $meios_item[ $n ] ) ) {
				$mi = isset( $todos[ (int) $meios_item[ $n ] ] ) ? (int) $meios_item[ $n ] : 0;
			} elseif ( $dividido ) {
				$mi = self::meio_da_parte( $i, $todos, $meio );
			}
			$m_item = $mi && isset( $todos[ $mi ] ) ? $todos[ $mi ] : ( $mi === $meio_id ? $meio : null );
			if ( $competencia ) {
				$comp = $competencia;
			} elseif ( $m_item && 'cartao' === $m_item->tipo && $m_item->dia_fechamento ) {
				$comp = Carteiraok_Util::mes_fatura( $i['data'], $m_item->dia_fechamento, $m_item->dia_vencimento );
				if ( ! $fatura && $ajuste ) {
					$comp = Carteiraok_Util::somar_meses( $comp, $ajuste );
				}
			} else {
				$comp = Carteiraok_Util::mes( $i['data'] );
			}
			$existe  = self::ja_existe( $carteira_id, $i, $mi, $comp );
			$linhas[ $n ] = $i + array(
				'grupo_sugerido'   => $grupo,
				'titular_sugerido' => $titular,
				'reembolsa'        => 'saida' === $i['tipo'] && isset( $reemb[ (int) $titular ] ),
				'competencia'      => $comp,
				'meio_item'        => (int) $mi,
				'no_cartao'        => $m_item && 'cartao' === $m_item->tipo,
				'existe'           => $existe,
				'aprendido'        => isset( $mem[ $k ] ),
				'marcar'           => ! $existe['id'] && ! in_array( $i['tipo'], self::IGNORAR, true ),
				'suspeito'         => '',
			);
		}
		$linhas = self::marcar_repetidos( $linhas, (int) ( $dados['total'] ?? 0 ) );
		foreach ( $linhas as $n => $l ) {
			// Vem marcado para gravar: o que é novo, ou a parcela prevista que só será confirmada; nunca o suspeito de repetido.
			$linhas[ $n ]['incluir'] = '' === $l['suspeito'] && ( $l['marcar'] || ( $l['existe']['id'] && $l['existe']['previsto'] ) );
		}
		$conf = array( 'meio_id' => $meio_id, 'competencia' => $competencia, 'linhas' => $linhas, 'cartoes' => $cartoes, 'ajuste' => $ajuste, 'dividido' => $dividido );
		return $conf + array( 'somas' => self::somas( $conf['linhas'], $dados ) );
	}

	/** Quanto o item pesa no total da fatura: gasto e juros somam, estorno e crédito descontam, pagamento e transferência ficam fora. */
	public static function sinal( $tipo ) {
		if ( in_array( $tipo, self::IGNORAR, true ) ) {
			return 0;
		}
		return in_array( $tipo, array( 'estorno', 'entrada' ), true ) ? -1 : 1;
	}

	/**
	 * Faturas que repetem lançamentos (a seção de parcelados lista de novo as compras, ou traz as parcelas da próxima
	 * fatura): o item continua na tela, mas vem desmarcado com o motivo. Três casos:
	 * 1) linha da lista "próximas faturas"; 2) mesma data, descrição, valor e parcela de outro item;
	 * 3) mesma compra (data, descrição, total de parcelas) com a parcela seguinte à de outro item (é a da próxima fatura).
	 * Se, com os casos 2 e 3 de volta, a soma bate exatamente com o total do PDF, eram compras de verdade: ficam marcadas.
	 */
	public static function marcar_repetidos( array $linhas, $total ) {
		$chave = function ( $l ) {
			return $l['data'] . '|' . self::chave_desc( $l['descricao'] );
		};
		foreach ( $linhas as $n => $l ) {
			if ( 'proximas_faturas' === ( $l['secao'] ?? '' ) ) {
				$linhas[ $n ]['suspeito'] = 'está na lista das próximas faturas: não é cobrança desta';
			}
		}
		$vistos = array();
		foreach ( $linhas as $n => $l ) {
			if ( '' !== $l['suspeito'] || ! self::sinal( $l['tipo'] ) ) {
				continue;
			}
			$k = $chave( $l ) . '|' . $l['valor'] . '|' . $l['parcela'] . '/' . $l['parcelas'] . '|' . $l['tipo'];
			if ( isset( $vistos[ $k ] ) ) {
				$linhas[ $n ]['suspeito'] = 'parcelados' === ( $l['secao'] ?? '' )
					? 'parece repetido da seção de parcelados (mesma data, descrição e valor)'
					: 'parece repetido: mesma data, descrição e valor de outro item';
				$linhas[ $n ]['repetido_de'] = $vistos[ $k ];
			} else {
				$vistos[ $k ] = $n;
			}
		}
		$parcelas = array();
		foreach ( $linhas as $n => $l ) {
			if ( '' === $l['suspeito'] && $l['parcelas'] ) {
				$parcelas[ $chave( $l ) . '|' . $l['parcelas'] . '|' . $l['parcela'] ] = $n;
			}
		}
		foreach ( $linhas as $n => $l ) {
			if ( '' !== $l['suspeito'] || ! $l['parcelas'] || $l['parcela'] < 2 ) {
				continue;
			}
			$k = $chave( $l ) . '|' . $l['parcelas'] . '|' . ( $l['parcela'] - 1 );
			if ( isset( $parcelas[ $k ] ) && '' === $linhas[ $parcelas[ $k ] ]['suspeito'] ) {
				$linhas[ $n ]['suspeito']    = 'parece a parcela da próxima fatura (seção de parcelados): a ' . ( $l['parcela'] - 1 ) . '/' . $l['parcelas'] . ' desta compra já está na lista';
				$linhas[ $n ]['repetido_de'] = $parcelas[ $k ];
			}
		}
		// Conferência com o total: se tirar os suspeitos estraga a conta e deixá-los acerta em cheio, eram de verdade.
		if ( $total > 0 ) {
			$sem = 0;
			$com = 0;
			foreach ( $linhas as $l ) {
				$v = self::sinal( $l['tipo'] ) * $l['valor'];
				if ( '' === $l['suspeito'] ) {
					$sem += $v;
					$com += $v;
				} elseif ( isset( $l['repetido_de'] ) ) {
					$com += $v;
				}
			}
			if ( $com !== $sem && abs( $com - $total ) <= 1 && abs( $sem - $total ) > 1 ) {
				foreach ( $linhas as $n => $l ) {
					if ( isset( $l['repetido_de'] ) ) {
						$linhas[ $n ]['suspeito'] = '';
						unset( $linhas[ $n ]['repetido_de'] );
					}
				}
			}
		}
		return $linhas;
	}

	/**
	 * Quantas vezes o valor do item entra no total do documento. Na fatura, cada linha já é o que cai nela (1).
	 * No comprovante/nota de compra parcelada (1/5 de 35,96), o total impresso é a compra inteira: a parcela
	 * desta vez e as que faltam (5 × 35,96 = 179,80), que são gravadas juntas como previstas.
	 */
	public static function multiplo( array $l, array $dados ) {
		if ( 'fatura_cartao' === ( $dados['tipo_documento'] ?? '' ) || empty( $l['parcelas'] ) ) {
			return 1;
		}
		return max( 1, (int) $l['parcelas'] - max( 1, (int) $l['parcela'] ) + 1 );
	}

	/**
	 * Conferência com o PDF: total do documento × soma do que vai ser gravado (marcados) e do que já estava lançado.
	 * Só faz sentido em fatura, nota e comprovante (o extrato não tem um "total" que feche).
	 */
	public static function somas( array $linhas, array $dados ) {
		$marcados = 0;
		$ja       = 0;
		$fora     = 0;
		$qtd_fora = 0;
		$tol      = 1;
		foreach ( $linhas as $l ) {
			$mult = self::multiplo( $l, $dados );
			$v    = self::sinal( $l['tipo'] ) * $l['valor'] * $mult;
			$tol  = max( $tol, $mult ); // 100,00 em 3x = 33,33 × 3: até 1 centavo por parcela
			if ( $l['incluir'] ) {
				$marcados += $v;
			} elseif ( $l['existe']['id'] && '' === $l['suspeito'] ) {
				$ja += $v; // já lançado antes: faz parte da fatura, só não é gravado de novo
			} elseif ( '' !== $l['suspeito'] ) {
				$fora += $v;
				$qtd_fora++;
			}
		}
		$total   = (int) ( $dados['total'] ?? 0 );
		$tipo    = (string) ( $dados['tipo_documento'] ?? '' );
		$confere = $total > 0 && 'extrato_bancario' !== $tipo;
		$rotulos = array( 'fatura_cartao' => 'Total da fatura', 'nota_fiscal' => 'Total da nota', 'comprovante' => 'Total do comprovante' );
		return array(
			'confere'   => $confere,
			'rotulo'    => $rotulos[ $tipo ] ?? 'Total do documento',
			'tolerancia' => $tol,
			'total'     => $total,
			'marcados'  => $marcados,
			'ja'        => $ja,
			'diferenca' => $confere ? $total - $marcados - $ja : 0,
			'bateu'     => $confere && abs( $total - $marcados - $ja ) <= $tol,
			'repetidos' => $qtd_fora,
			'fora'      => $fora,
		);
	}

	/**
	 * Cartões que aparecem nos itens (titular e adicionais): final => [ 'portador', 'titular_id' ].
	 * O dono vem do cartão cadastrado com esse final; se não houver, do nome impresso igual ao de um "de quem é".
	 */
	public static function cartoes_da_fatura( $carteira_id, array $dados ) {
		$out = array();
		foreach ( (array) ( $dados['itens'] ?? array() ) as $i ) {
			$f = (string) ( $i['cartao'] ?? '' );
			if ( '' !== $f && ! isset( $out[ $f ] ) ) {
				$out[ $f ] = array( 'portador' => (string) ( $i['portador'] ?? '' ), 'titular_id' => 0 );
			}
		}
		if ( ! $out ) {
			return $out;
		}
		foreach ( Carteiraok_Carteira::meios( $carteira_id, false ) as $m ) {
			if ( isset( $out[ $m->final4 ] ) && $m->titular_id && ! $out[ $m->final4 ]['titular_id'] ) {
				$out[ $m->final4 ]['titular_id'] = (int) $m->titular_id;
			}
		}
		$titulares = Carteiraok_Carteira::titulares( $carteira_id );
		foreach ( $out as $f => $c ) {
			if ( $c['titular_id'] || '' === $c['portador'] ) {
				continue;
			}
			$p = self::norm( $c['portador'] );
			foreach ( $titulares as $t ) {
				if ( 'pessoa' === $t->tipo && self::norm( strtok( $t->nome, ' ' ) ) === $p ) {
					$out[ $f ]['titular_id'] = (int) $t->id;
					break;
				}
			}
		}
		return $out;
	}

	private static function meio( $carteira_id, $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Carteiraok_DB::tabela( 'meios' ) . ' WHERE id = %d AND carteira_id = %d', $id, $carteira_id ) );
	}

	/**
	 * Já existe lançamento igual? Para parcela: mesma parcela n/N no mesmo meio e mês, valor com até 2 centavos
	 * de diferença (é a parcela prevista quando a compra foi lançada antes). Sem parcela: mesmo meio, mês, data e valor.
	 * Devolve [ 'id' => int|0, 'previsto' => bool ].
	 */
	public static function ja_existe( $carteira_id, array $i, $meio_id, $competencia ) {
		global $wpdb;
		if ( 'estorno' === ( $i['tipo'] ?? '' ) ) {
			$i['valor'] = -abs( (int) $i['valor'] ); // gravado como gasto negativo
		}
		$t = Carteiraok_DB::tabela( 'lancamentos' );
		if ( ! $competencia ) {
			return array( 'id' => 0, 'previsto' => false );
		}
		if ( $i['parcelas'] ) {
			$l = $wpdb->get_row( $wpdb->prepare(
				"SELECT id, status FROM {$t} WHERE carteira_id = %d AND competencia = %s AND parcela = %d AND parcelas = %d AND ABS(valor_centavos - %d) <= 2" . ( $meio_id ? ' AND meio_id = %d' : ' AND %d = 0' ) . ' LIMIT 1', // phpcs:ignore
				$carteira_id, $competencia, $i['parcela'], $i['parcelas'], $i['valor'], (int) $meio_id
			) );
		} else {
			$l = $wpdb->get_row( $wpdb->prepare(
				"SELECT id, status FROM {$t} WHERE carteira_id = %d AND competencia = %s AND data = %s AND valor_centavos = %d" . ( $meio_id ? ' AND meio_id = %d' : ' AND %d = 0' ) . ' LIMIT 1', // phpcs:ignore
				$carteira_id, $competencia, $i['data'], $i['valor'], (int) $meio_id
			) );
		}
		return array( 'id' => $l ? (int) $l->id : 0, 'previsto' => $l && 'previsto' === $l->status );
	}

	/**
	 * Grava o que o cliente marcou na conferência.
	 * $linhas: [ n => [ incluir, descricao, valor, grupo_id, titular_id, reembolsavel, futuras ] ] vindas do formulário.
	 * futuras: numa parcela (8/10), cria também as próximas (9/10, 10/10) como previstas nos meses seguintes.
	 * Devolve [ 'novos' => int, 'confirmados' => int ] ou WP_Error.
	 */
	/** Comprovante com mais de uma forma de pagamento (ex.: parte no Pix, parte no cartão)? */
	public static function dividido( array $dados ) {
		if ( in_array( $dados['tipo_documento'] ?? '', array( 'fatura_cartao', 'extrato_bancario' ), true ) ) {
			return false;
		}
		$formas = array();
		foreach ( (array) ( $dados['itens'] ?? array() ) as $i ) {
			if ( '' !== (string) ( $i['pagamento'] ?? '' ) ) {
				$formas[ $i['pagamento'] ] = true;
			}
		}
		return count( $formas ) > 1;
	}

	/**
	 * Meio de uma parte do pagamento dividido: cartão pelo final impresso (ou o do documento, se for cartão);
	 * Pix/débito/boleto na conta, quando só há uma conta cadastrada; dinheiro no "dinheiro". Sem certeza: 0 (pergunta).
	 */
	private static function meio_da_parte( array $i, array $todos, $meio_doc ) {
		$final = (string) ( $i['cartao'] ?? '' );
		if ( 'credito' === ( $i['pagamento'] ?? '' ) ) {
			foreach ( $todos as $m ) {
				if ( 'cartao' === $m->tipo && '' !== $final && $m->final4 === $final ) {
					return (int) $m->id;
				}
			}
			return $meio_doc && 'cartao' === $meio_doc->tipo ? (int) $meio_doc->id : 0;
		}
		$quer   = 'dinheiro' === ( $i['pagamento'] ?? '' ) ? 'dinheiro' : 'banco';
		$achados = array_values( array_filter( $todos, function ( $m ) use ( $quer ) {
			return $m->tipo === $quer;
		} ) );
		if ( $meio_doc && $meio_doc->tipo === $quer ) {
			return (int) $meio_doc->id;
		}
		return 1 === count( $achados ) ? (int) $achados[0]->id : 0;
	}

	/** Guarda no rascunho o meio escolhido para uma parte do pagamento dividido. */
	public static function escolher_meio_parte( $carteira_id, $doc_id, $n, $meio_id ) {
		global $wpdb;
		$doc = self::documento( $carteira_id, $doc_id );
		if ( ! $doc || 'lido' !== $doc->status || ! is_array( $doc->dados ) || ! isset( $doc->dados['itens'][ $n ] ) ) {
			return new WP_Error( 'doc', 'Este envio não está mais esperando conferência.' );
		}
		$meio_id = (int) Carteiraok_Carteira::da_carteira( 'meios', $meio_id, $carteira_id );
		if ( ! $meio_id ) {
			return new WP_Error( 'meio', 'Não achei esse cartão ou conta.' );
		}
		$d                         = $doc->dados;
		$d['meios_item']           = (array) ( $d['meios_item'] ?? array() );
		$d['meios_item'][ (int) $n ] = $meio_id;
		$wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array( 'resumo' => wp_json_encode( $d ) ), array( 'id' => (int) $doc_id, 'carteira_id' => (int) $carteira_id ) );
		return true;
	}

	/** Guarda no rascunho o ajuste de mês da fatura (-3 a +3). Devolve o novo ajuste. */
	public static function ajustar( $carteira_id, $doc_id, $delta ) {
		global $wpdb;
		$doc = self::documento( $carteira_id, $doc_id );
		if ( ! $doc || 'lido' !== $doc->status || ! is_array( $doc->dados ) ) {
			return new WP_Error( 'doc', 'Este envio não está mais esperando conferência.' );
		}
		$d           = $doc->dados;
		$d['ajuste'] = max( -3, min( 3, (int) ( $d['ajuste'] ?? 0 ) + (int) $delta ) );
		$wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array( 'resumo' => wp_json_encode( $d ) ), array( 'id' => (int) $doc_id, 'carteira_id' => (int) $carteira_id ) );
		return $d['ajuste'];
	}

	/** Lançamentos no cartão desses ids e das séries de parcelas deles. */
	private static function alvos_cartao( $carteira_id, array $ids ) {
		global $wpdb;
		$t   = Carteiraok_DB::tabela( 'lancamentos' );
		$m   = Carteiraok_DB::tabela( 'meios' );
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids ) {
			return array();
		}
		$lista = implode( ',', $ids );
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT l.id FROM {$t} l JOIN {$m} m ON m.id = l.meio_id AND m.tipo = 'cartao' WHERE l.carteira_id = %d AND ( l.id IN ({$lista}) OR l.compra_id IN ( SELECT * FROM ( SELECT compra_id FROM {$t} WHERE carteira_id = %d AND id IN ({$lista}) AND compra_id IS NOT NULL ) x ) )", $carteira_id, $carteira_id ) ) ); // phpcs:ignore
	}

	/** Primeira e última fatura (AAAA-MM-01) das compras no cartão desses ids; null se nenhuma é no cartão. */
	public static function faixa_cartao( $carteira_id, array $ids ) {
		global $wpdb;
		$alvos = self::alvos_cartao( $carteira_id, $ids );
		if ( ! $alvos ) {
			return null;
		}
		$r = $wpdb->get_row( 'SELECT MIN(competencia) a, MAX(competencia) b FROM ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' WHERE id IN (' . implode( ',', $alvos ) . ')' ); // phpcs:ignore
		return array( substr( $r->a, 0, 7 ) . '-01', substr( $r->b, 0, 7 ) . '-01' );
	}

	/** Muda de fatura (n meses, -3 a +3) as compras no cartão desses ids, com todas as parcelas. Devolve a nova faixa. */
	public static function mover_compras( $carteira_id, array $ids, $n ) {
		global $wpdb;
		$n = (int) $n;
		if ( ! $n || abs( $n ) > 3 ) {
			return new WP_Error( 'mover', 'Nada para mudar de fatura.' );
		}
		$alvos = self::alvos_cartao( $carteira_id, $ids );
		if ( ! $alvos ) {
			return new WP_Error( 'mover', 'Só dá para mudar de fatura compra feita no cartão de crédito.' );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Carteiraok_DB::tabela( 'lancamentos' ) . ' SET competencia = DATE_ADD( competencia, INTERVAL %d MONTH ), atualizado_em = %s WHERE carteira_id = %d AND id IN (' . implode( ',', $alvos ) . ')', $n, Carteiraok_Util::agora(), $carteira_id ) ); // phpcs:ignore
		return self::faixa_cartao( $carteira_id, $alvos );
	}

	public static function gravar( $carteira_id, $user_id, $doc_id, $meio_id, $competencia, array $linhas, $ajuste = null ) {
		global $wpdb;
		$doc = self::documento( $carteira_id, $doc_id );
		if ( ! $doc || 'lido' !== $doc->status || ! is_array( $doc->dados ) ) {
			return new WP_Error( 'doc', 'Este envio não está mais esperando conferência.' );
		}
		$meio_id     = $meio_id ? Carteiraok_Carteira::da_carteira( 'meios', $meio_id, $carteira_id ) : null;
		$competencia = $competencia && preg_match( '/^\d{4}-\d{2}$/', $competencia ) ? $competencia . '-01' : null;
		$meios_item  = array();
		foreach ( $linhas as $n => $f ) {
			if ( isset( $f['meio_id'] ) ) {
				$meios_item[ $n ] = (int) $f['meio_id'];
			}
		}
		$conf        = self::linhas_conferencia( $carteira_id, $doc, (int) $meio_id, $competencia, $ajuste, $meios_item );
		$origem      = 'fatura_cartao' === $doc->dados['tipo_documento'] ? 'fatura' : ( 'extrato_bancario' === $doc->dados['tipo_documento'] ? 'extrato' : ( 'whatsapp' === $doc->canal ? 'whatsapp' : 'manual' ) );
		$novos       = 0;
		$confirmados = 0;
		$ids_novos   = array();
		foreach ( $conf['linhas'] as $n => $base ) {
			$f = $linhas[ $n ] ?? array();
			if ( empty( $f['incluir'] ) ) {
				continue;
			}
			$grupo   = $f['grupo_id'] ?? $base['grupo_sugerido'];
			$titular = $f['titular_id'] ?? $base['titular_sugerido'];
			if ( ! $titular && ! isset( $f['titular_id'] ) ) {
				$titular = Carteiraok_Rapido::titular_da_pessoa( $carteira_id, $user_id ); // sem pista: é de quem mandou
			}
			$valor   = isset( $f['valor'] ) && '' !== $f['valor'] ? abs( Carteiraok_Util::para_centavos( $f['valor'] ) ) : $base['valor'];
			$desc    = isset( $f['descricao'] ) ? $f['descricao'] : $base['descricao'];
			if ( $base['existe']['id'] ) {
				// Já lançado (parcela prevista ou o mesmo gasto): confirma e atualiza a classificação, sem duplicar.
				$wpdb->update( Carteiraok_DB::tabela( 'lancamentos' ), array(
					'status'        => 'confirmado',
					'grupo_id'      => Carteiraok_Carteira::da_carteira( 'grupos', $grupo, $carteira_id ),
					'titular_id'    => Carteiraok_Carteira::da_carteira( 'titulares', $titular, $carteira_id ),
					'documento_id'  => (int) $doc_id,
					'atualizado_em' => Carteiraok_Util::agora(),
				), array( 'id' => $base['existe']['id'], 'carteira_id' => (int) $carteira_id ) );
				$confirmados++;
				continue;
			}
			$tipo = 'entrada' === $base['tipo'] ? 'entrada' : 'saida';
			$r    = Carteiraok_Lancamentos::gravar( $carteira_id, array(
				'tipo'              => $tipo,
				'data'              => $base['data'],
				'competencia'       => $base['competencia'],
				'valor'             => $valor,
				'valor_em_centavos' => true,
				'descricao'         => $desc,
				'grupo_id'          => $grupo,
				'titular_id'        => $titular,
				'meio_id'           => $base['meio_item'] ? $base['meio_item'] : null,
				'parcelas'          => $base['parcelas'] ? $base['parcelas'] : 1,
				'parcela_inicial'   => $base['parcela'] ? $base['parcela'] : 1,
				'valor_eh_parcela'  => true,
				'so_esta'           => $base['parcelas'] && empty( $f['futuras'] ),
				'negativo'          => 'estorno' === $base['tipo'],
				'reembolsavel'      => ! empty( $f['reembolsavel'] ),
				'origem'            => $origem,
				'documento_id'      => (int) $doc_id,
			), $user_id );
			if ( ! is_wp_error( $r ) ) {
				$novos++;
				$ids_novos[] = (int) ( is_array( $r ) ? reset( $r ) : $r );
			}
		}
		// Extrato: transferência entre contas suas vira transferência (só mexe nos saldos), sem repetir a que o
		// extrato da outra conta já trouxe. Sem saber o lado ou a outra conta, fica de fora como antes.
		$transferidas = 0;
		$meio_doc     = $meio_id ? self::meio( $carteira_id, $meio_id ) : null;
		if ( 'extrato_bancario' === $doc->dados['tipo_documento'] && $meio_doc && 'cartao' !== $meio_doc->tipo ) {
			$transferidas = self::gravar_transferencias( $carteira_id, $user_id, $meio_doc, (array) $doc->dados['itens'] );
		}
		// O rascunho com a lista de compras não precisa ficar guardado: sobra só um resumo.
		$wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array(
			'status' => 'gravado',
			'resumo' => wp_json_encode( array(
				'tipo_documento' => $doc->dados['tipo_documento'],
				'emissor'        => $doc->dados['emissor'],
				'itens'          => count( $doc->dados['itens'] ),
				'novos'          => $novos,
				'confirmados'    => $confirmados,
				'transferencias' => $transferidas,
			) ),
		), array( 'id' => (int) $doc_id, 'carteira_id' => (int) $carteira_id ) );
		return array( 'novos' => $novos, 'confirmados' => $confirmados, 'transferencias' => $transferidas, 'ids' => array_filter( $ids_novos ) );
	}

	/** Linhas de transferência do extrato da conta $meio → registros de transferência. Devolve quantas gravou. */
	public static function gravar_transferencias( $carteira_id, $user_id, $meio, array $itens ) {
		$n = 0;
		foreach ( $itens as $i ) {
			if ( 'transferencia' !== ( $i['tipo'] ?? '' ) || empty( $i['sentido'] ) ) {
				continue;
			}
			$outra = Carteiraok_Transferencias::conta_pelo_texto( $carteira_id, trim( ( $i['outra_conta'] ?? '' ) . ' ' . ( $i['descricao'] ?? '' ) ), (int) $meio->id );
			if ( ! $outra ) {
				continue; // aplicação, resgate ou conta que não está cadastrada: não dá para saber o outro lado
			}
			$de   = 'saiu' === $i['sentido'] ? (int) $meio->id : (int) $outra->id;
			$para = 'saiu' === $i['sentido'] ? (int) $outra->id : (int) $meio->id;
			if ( Carteiraok_Transferencias::ja_existe( $carteira_id, $de, $para, (int) $i['valor'], $i['data'] ) ) {
				continue;
			}
			$r = Carteiraok_Transferencias::transferir( $carteira_id, $de, $para, (int) $i['valor'], $i['data'], $user_id, 'extrato', $i['descricao'] ?? '' );
			if ( ! is_wp_error( $r ) ) {
				$n++;
			}
		}
		return $n;
	}

	public static function descartar( $carteira_id, $doc_id ) {
		global $wpdb;
		return (bool) $wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array( 'status' => 'descartado', 'resumo' => null ), array( 'id' => (int) $doc_id, 'carteira_id' => (int) $carteira_id, 'status' => 'lido' ) );
	}
}
