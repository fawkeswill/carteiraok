<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ajuda e primeiro acesso (0.58.0).
 * - guia(): janela em passos na primeira entrada (quem se cadastrou a partir de NOVOS, dono ou convidado) e sempre com ?guia=1;
 * - passos(): "Primeiros passos" que se marcam sozinhos, pelo que já existe na carteira;
 * - aba(): como usar cada tela, perguntas frequentes, palavras difíceis e falar com o robô.
 * Tela ou comando novo no plugin: atualizar TELAS / as perguntas aqui.
 */
class Carteiraok_Ajuda {

	const META_GUIA   = 'carteiraok_guia';   // dia em que o guia apareceu
	const META_PASSOS = 'carteiraok_passos'; // 'off' = esconder o cartão do Mês
	const NOVOS       = '2026-12-22';        // cadastros a partir deste dia veem o guia sozinho

	private static function url( $aba, $ancora = '' ) {
		return Carteiraok_Painel::url( array( 'aba' => $aba ) ) . $ancora;
	}

	/** Conversa com o robô já com uma mensagem escrita (a pessoa é quem envia). */
	public static function whatsapp( $texto = 'ajuda' ) {
		return 'https://wa.me/' . Carteiraok_Util::apenas_digitos( Carteiraok_Util::config( 'whatsapp_numero' ) ) . '?text=' . rawurlencode( $texto );
	}

	private static function novo( $uid ) {
		$u = get_userdata( $uid );
		return $u && substr( (string) $u->user_registered, 0, 10 ) >= self::NOVOS;
	}

	/* ---------------- Primeiros passos ---------------- */

	/** Lista de [ feito, título, explicação, endereço, botão ]. */
	public static function passos( $cid, $uid ) {
		global $wpdb;
		$tem = function ( $tabela, $onde = '' ) use ( $wpdb, $cid ) {
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Carteiraok_DB::tabela( $tabela ) . ' WHERE carteira_id = %d' . $onde . ' LIMIT 1', $cid ) ); // phpcs:ignore -- $onde é fixo no código
		};
		$falou = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM ' . Carteiraok_DB::tabela( 'membros' ) . ' WHERE carteira_id = %d AND user_id = %d AND wa_ultima IS NOT NULL', $cid, $uid ) );
		return array(
			array( $tem( 'meios', ' AND ativo = 1' ), 'Cadastre seu banco e seus cartões', 'No cartão, informe o dia em que a fatura fecha e o dia em que vence: é assim que cada compra cai na fatura certa.', self::url( 'cadastros' ), 'Cadastrar' ),
			array( $tem( 'lancamentos', " AND origem <> 'fixa'" ), 'Faça o primeiro lançamento', 'Digite um gasto de hoje, ou mande a foto ou o PDF da última fatura e deixe a IA ler.', self::url( 'lancar' ), 'Lançar' ),
			array( $falou, 'Fale com o robô no WhatsApp', 'Mande "almoço 45 no pix" ou um áudio, do número que você cadastrou. Ele lança na hora.', self::whatsapp( 'ajuda' ), 'Abrir o WhatsApp' ),
			array( $tem( 'recorrentes', ' AND ativo = 1' ), 'Cadastre o que se repete', 'Aluguel, luz, escola, salário. Aparecem sozinhos todo mês e o robô avisa antes de vencer.', self::url( 'fixas' ), 'Cadastrar fixas' ),
			array( $tem( 'orcamentos' ), 'Defina um limite de gasto', 'Comece por uma categoria só, como Alimentação. Você recebe um aviso ao chegar a 80% e a 100%.', self::url( 'orcamento' ), 'Criar limite' ),
		);
	}

	private static function lista_passos( array $ps ) {
		$h = '<ol class="cok-pp">';
		foreach ( $ps as $p ) {
			$h .= '<li class="' . ( $p[0] ? 'cok-pp-ok' : '' ) . '"><span class="cok-pp-bola" aria-hidden="true">' . ( $p[0] ? '✓' : '' ) . '</span><div><strong>' . esc_html( $p[1] ) . '</strong>'
				. ( $p[0] ? '<small>Feito</small>' : '<small>' . esc_html( $p[2] ) . '</small><a class="cok-mini" href="' . esc_url( $p[3] ) . '"' . ( 0 === strpos( $p[3], 'https://wa.me/' ) ? ' target="_blank" rel="noopener"' : '' ) . '>' . esc_html( $p[4] ) . '</a>' ) . '</div></li>';
		}
		return $h . '</ol>';
	}

	private static function feitos( array $ps ) {
		return count( array_filter( array_column( $ps, 0 ) ) );
	}

	/** Cartão no alto do Mês, para quem é novo e ainda não terminou. $form = começo do formulário "esconder". */
	public static function cartao_mes( $cid, $uid, $form ) {
		if ( ! self::novo( $uid ) || 'off' === get_user_meta( $uid, self::META_PASSOS, true ) ) {
			return '';
		}
		$ps = self::passos( $cid, $uid );
		$n  = self::feitos( $ps );
		if ( $n >= count( $ps ) ) {
			return '';
		}
		return '<details class="cok-det cok-pp-cartao"' . ( $n < 2 ? ' open' : '' ) . '><summary>Primeiros passos <small>' . (int) $n . ' de ' . count( $ps ) . '</small></summary>' . self::lista_passos( $ps )
			. $form . '<button class="cok-mini">Esconder</button></form></details>';
	}

	/* ---------------- Guia do primeiro acesso ---------------- */

	/** Janela do guia, se for a hora. $forcar = pedido em "Ver o guia". */
	public static function guia( $uid, $forcar = false ) {
		if ( ! $forcar && ( ! self::novo( $uid ) || get_user_meta( $uid, self::META_GUIA, true ) ) ) {
			return '';
		}
		update_user_meta( $uid, self::META_GUIA, Carteiraok_Util::agora( 'Y-m-d' ) );
		$u     = get_userdata( $uid );
		$telas = array(
			array( '👋', 'Bem-vindo' . ( $u ? ', ' . strtok( $u->display_name, ' ' ) : '' ) . '!', 'O Carteira OK mostra quanto entrou, quanto saiu e quanto sobrou, sem misturar o seu bolso com a empresa. Em um minuto você vê como funciona.' ),
			array( '🏦', '1. Cadastre bancos e cartões', 'Só o apelido e, se quiser, os 4 últimos números. No cartão, diga o dia que fecha e o dia que vence. Nunca pedimos a senha do banco.' ),
			array( '💬', '2. Lance pelo WhatsApp', 'Escreva "posto 120 no itaú", mande um áudio, a foto da nota ou o PDF da fatura. O robô lança e você confere.' ),
			array( '📅', '3. Veja o mês', 'Na tela Mês estão as contas a confirmar e o que sobrou. Arraste uma conta para o lado para marcar como paga.' ),
			array( '🎯', '4. Dê um limite aos gastos', 'Em Orçamento você escolhe quanto quer gastar por categoria e recebe aviso antes de passar. Dúvida? O menu Ajuda explica cada tela.' ),
		);
		$h = '<dialog class="cok-folha-lanc cok-guia" aria-label="Guia do primeiro acesso">';
		foreach ( $telas as $i => $t ) {
			$h .= '<section data-guia="' . (int) $i . '"' . ( $i ? ' hidden' : '' ) . '><span class="cok-guia-ic" aria-hidden="true">' . $t[0] . '</span><h2>' . esc_html( $t[1] ) . '</h2><p>' . esc_html( $t[2] ) . '</p></section>';
		}
		$h .= '<p class="cok-guia-pontos" aria-hidden="true">' . str_repeat( '<i></i>', count( $telas ) ) . '</p>';
		$h .= '<div class="cok-guia-botoes"><button type="button" class="cok-botao cok-claro" data-guia-pular>Pular</button><button type="button" class="cok-botao" data-guia-segue>Continuar</button>'
			. '<a class="cok-botao" data-guia-fim hidden href="' . esc_url( self::url( 'cadastros' ) ) . '">Cadastrar meu banco</a></div>';
		return $h . '</dialog>';
	}

	/* ---------------- Aba Ajuda ---------------- */

	const TELAS = array(
		'mes'       => array( 'Mês', array( 'Mostra quanto sobrou, quanto entrou e quanto saiu no mês. Use as setas para mudar de mês.', '"Contas a confirmar" são as previstas que ainda não foram pagas. Toque ou arraste para o lado para marcar como paga, editar ou apagar.', 'O olho no alto esconde os valores, para abrir perto de outras pessoas.' ) ),
		'lancar'    => array( 'Lançar', array( 'Digite o valor e escolha o tipo: saída, entrada, investimento ou empréstimo.', 'Compra parcelada: informe o total e o número de parcelas. Cada uma cai na sua fatura.', 'Para não digitar, envie a foto ou o PDF da fatura, nota ou extrato. A IA lê e você confere antes de gravar.', '"Vou receber de volta" marca o que você pagou pela empresa ou por outra pessoa.' ) ),
		'cartoes'   => array( 'Cartões', array( 'O total de cada fatura e o que já está comprometido nos próximos meses.', 'Toque em uma fatura para ver as compras. "Paguei" tira o valor do saldo do banco.' ) ),
		'orcamento' => array( 'Orçamento', array( 'Escolha quanto quer gastar por mês em cada categoria. O limite vale todo mês, até você mudar.', 'Verde: tranquilo. Amarelo: passou de 80%. Vermelho: chegou ao limite.', 'Você recebe um aviso ao chegar a 80% e a 100%. Dá para desligar na própria tela.' ) ),
		'fixas'     => array( 'Fixas', array( 'Aluguel, luz, salário e tudo que se repete. Aparecem nos próximos meses como previstas.', '"Eu confirmo" espera você marcar como paga. "Entra sozinho" serve para débito automático.' ) ),
		'ano'       => array( 'Ano', array( 'Uma grade com os grupos nas linhas e os meses nas colunas. Toque em um grupo para abrir os subgrupos e em um valor para ver os lançamentos.' ) ),
		'destino'   => array( 'Para onde vai', array( 'Quanto foi para cada tipo de gasto, em um mês ou em vários, com a média por mês.' ) ),
		'historico' => array( 'Histórico', array( 'Tudo que entrou no sistema, do mais novo para o mais antigo: quem lançou, quando e por onde.', 'Mandou a fatura errada? Aqui dá para apagar tudo dela de uma vez ou trocar o cartão de todos os itens.' ) ),
		'cadastros' => array( 'Cadastros', array( 'Bancos, cartões, pessoas, empresas e os grupos de gasto. Dá para criar, mudar o nome e esconder.', 'Informe o saldo inicial do banco para o saldo aparecer certo.' ) ),
		'pessoas'   => array( 'Pessoas', array( 'Convide outra pessoa para lançar na mesma carteira. O link vale 7 dias e uma vez só. Ela vê tudo que está na carteira.' ) ),
		'conta'     => array( 'Minha conta', array( 'Seus dados, senha, compras por aproximação do iPhone, horário dos avisos, assistentes de IA e baixar ou excluir tudo.' ) ),
	);

	public static function aba( $cid, $uid ) {
		$ps = self::passos( $cid, $uid );
		$li = function ( array $itens ) {
			return '<ul class="cok-aj-lista"><li>' . implode( '</li><li>', array_map( 'esc_html', $itens ) ) . '</li></ul>';
		};
		$h  = '<div class="cok-forms-linha"><a class="cok-botao" href="' . esc_url( Carteiraok_Painel::url( array( 'aba' => 'mes', 'guia' => 1 ) ) ) . '">Ver o guia rápido</a> <a class="cok-botao cok-claro" target="_blank" rel="noopener" href="' . esc_url( self::whatsapp() ) . '">Abrir o robô no WhatsApp</a></div>';
		$h .= '<h3>Primeiros passos <small>' . self::feitos( $ps ) . ' de ' . count( $ps ) . '</small></h3><div class="cok-caixa">' . self::lista_passos( $ps ) . '</div>';

		$h .= '<h3>Como usar cada tela</h3>';
		foreach ( self::TELAS as $k => $t ) {
			$h .= '<details class="cok-det"><summary>' . esc_html( $t[0] ) . '</summary>' . $li( $t[1] ) . '<p><a href="' . esc_url( self::url( $k ) ) . '">Abrir ' . esc_html( $t[0] ) . ' ›</a></p></details>';
		}

		$h .= '<h3>O que mandar para o robô</h3><p class="cok-nota">Use o WhatsApp do número que está em Minha conta. É por ele que o robô sabe que é você.</p><div class="cok-caixa"><dl class="cok-aj-frases">';
		foreach ( array(
			'posto 120 no itaú'                => 'Lança um gasto. Pode ser áudio.',
			'geladeira 3600 em 10x no nubank'  => 'Lança uma compra parcelada.',
			'recebi 5 mil da Roda'             => 'Lança uma entrada.',
			'paguei a luz 180'                 => 'Marca a conta prevista como paga.',
			'transferi 500 do itaú pro nubank' => 'Muda o saldo das duas contas, sem contar como gasto.',
			'quanto gastei com mercado?'       => 'Responde com os seus números. Pergunte de categoria, fatura, saldo, dia ou loja.',
			'não, foi no Inter'                => 'Corrige o que você acabou de lançar. Vale também "era em 4x", "muda a categoria" e "apaga a última".',
			'3x'                               => 'Parcela a última compra que veio do celular.',
			'orçamento'                        => 'Mostra quanto ainda pode gastar em cada categoria.',
			'resumo'                           => 'Mostra como está o mês.',
			'bom dia'                          => 'Mostra o que vence hoje e nos próximos dias.',
		) as $f => $o ) {
			$h .= '<dt>“' . esc_html( $f ) . '”</dt><dd>' . esc_html( $o ) . '</dd>';
		}
		$h .= '</dl><p class="cok-nota">Também aceita foto ou PDF de fatura, nota, comprovante e extrato.</p></div>';

		$h .= '<h3>Perguntas frequentes</h3>';
		foreach ( array(
			'O Carteira OK mexe no meu banco?' => 'Não. Ele não se conecta ao banco, não pede a senha e não movimenta dinheiro. Só anota o que você manda.',
			'Por que uma compra no cartão não apareceu neste mês?' => 'No cartão, a compra conta no mês em que a fatura vence. Se ela foi feita depois do fechamento, está no mês seguinte.',
			'Lancei errado. Como corrijo?' => 'Diga ao robô, por exemplo "não, foi no Inter" ou "apaga a última". Ou, no Mês ou no Histórico, toque no lançamento e escolha Editar ou Apagar.',
			'Mandei a fatura e já tinha lançado as compras. Vai duplicar?' => 'O sistema compara valor e data e junta com o que já existe. Antes de gravar, você vê a lista e pode mudar.',
			'A compra por aproximação do iPhone não aparece.' => 'Abra Minha conta › Celular e veja "Últimos avisos". Se o aviso chegou sem o valor, refaça o campo "texto" do atalho como está no passo a passo.',
			'O Apple Pay não mostrou as parcelas.' => 'O iPhone não informa o número de parcelas. Responda "3x" ao robô ou use Editar › Parcelar esta compra.',
			'Quem vê os meus lançamentos?' => 'Você e a pessoa que você convidou. Um assistente de IA só vê se você ligar, e só o que você marcar em Minha conta › Assistentes de IA.',
			'Posso levar meus dados embora?' => 'Sim. Em Minha conta › Baixar ou excluir você baixa a planilha ou apaga a conta.',
		) as $p => $r ) {
			$h .= '<details class="cok-det"><summary>' . esc_html( $p ) . '</summary><p>' . esc_html( $r ) . '</p></details>';
		}

		$h .= '<h3>Palavras que aparecem no sistema</h3><div class="cok-caixa"><dl class="cok-aj-frases">';
		foreach ( array(
			'Previsto'          => 'Ainda não aconteceu: conta a pagar, parcela futura ou dinheiro a receber.',
			'Confirmado'        => 'Já foi pago ou recebido.',
			'Fechamento'        => 'Dia em que a fatura do cartão fecha. Compra depois dele vai para a próxima.',
			'Grupo e subgrupo'  => 'O tipo de gasto. Exemplo: Alimentação é o grupo, Supermercado é o subgrupo.',
			'De quem é'         => 'A pessoa ou empresa dona do gasto. É o que separa o bolso do negócio.',
			'Comprometido'      => 'O que já está nas próximas faturas por causa de parcelas.',
			'Estorno'           => 'Dinheiro de uma compra que voltou para o cartão.',
		) as $p => $r ) {
			$h .= '<dt>' . esc_html( $p ) . '</dt><dd>' . esc_html( $r ) . '</dd>';
		}
		return $h . '</dl></div>';
	}
}
