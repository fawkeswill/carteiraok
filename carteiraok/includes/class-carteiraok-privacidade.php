<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * LGPD: baixar os dados (planilha que abre no Excel) e excluir a conta.
 *
 * - Dono que exclui a conta apaga a carteira inteira (lançamentos, cadastros, leituras, uso da IA) e as contas
 *   de quem participa dela. Quem só participa sai da carteira; os lançamentos ficam com o dono.
 * - Toda tabela nova com dado do cliente precisa entrar em TABELAS.
 */
class Carteiraok_Privacidade {

	const TABELAS = array( 'orcamentos', 'categorias_lugar', 'posicoes', 'pendencias', 'conectores', 'transferencias', 'pagamentos', 'lancamentos', 'recorrentes', 'documentos', 'ia_uso', 'meios', 'titulares', 'grupos', 'membros' );

	public static function iniciar() {
		add_action( 'admin_post_carteiraok_baixar', array( __CLASS__, 'baixar' ) );
	}

	public static function url_baixar() {
		return wp_nonce_url( admin_url( 'admin-post.php?action=carteiraok_baixar' ), 'carteiraok_baixar' );
	}

	/** Planilha CSV (separador ;, vírgula decimal, com BOM para o Excel reconhecer acentos). */
	public static function baixar() {
		if ( ! is_user_logged_in() || ! current_user_can( 'carteiraok_acessar' ) ) {
			wp_die( 'Entre na sua conta primeiro.' );
		}
		check_admin_referer( 'carteiraok_baixar' );
		$cid = Carteiraok_Carteira::da_pessoa( get_current_user_id() );
		if ( ! $cid ) {
			wp_die( 'Conta sem carteira.' );
		}
		global $wpdb;
		$t     = function ( $n ) {
			return Carteiraok_DB::tabela( $n );
		};
		$rows  = $wpdb->get_results( $wpdb->prepare(
			'SELECT l.*, g.nome AS grupo, gp.nome AS grupo_pai, ti.nome AS titular, m.apelido AS meio, m.final4
			 FROM ' . $t( 'lancamentos' ) . ' l
			 LEFT JOIN ' . $t( 'grupos' ) . ' g ON g.id = l.grupo_id
			 LEFT JOIN ' . $t( 'grupos' ) . ' gp ON gp.id = g.pai_id
			 LEFT JOIN ' . $t( 'titulares' ) . ' ti ON ti.id = l.titular_id
			 LEFT JOIN ' . $t( 'meios' ) . ' m ON m.id = l.meio_id
			 WHERE l.carteira_id = %d ORDER BY l.competencia, l.data, l.id',
			$cid
		) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="carteiraok-' . Carteiraok_Util::agora( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore
		$cel = function ( $v ) {
			$v = (string) $v;
			return preg_match( '/^[=+\-@]/', $v ) ? "'" . $v : $v; // evita fórmula maliciosa ao abrir no Excel
		};
		fputcsv( $out, array( 'Data', 'Mês (competência)', 'Tipo', 'Valor', 'Descrição', 'Grupo', 'Subgrupo', 'De quem', 'Pago com', 'Parcela', 'Situação', 'Origem', 'A receber de volta' ), ';' );
		foreach ( $rows as $r ) {
			fputcsv( $out, array(
				gmdate( 'd/m/Y', strtotime( $r->data ) ),
				gmdate( 'm/Y', strtotime( $r->competencia ) ),
				$r->tipo,
				number_format( $r->valor_centavos / 100, 2, ',', '' ),
				$cel( $r->descricao ),
				$cel( $r->grupo_pai ? $r->grupo_pai : $r->grupo ),
				$cel( $r->grupo_pai ? $r->grupo : '' ),
				$cel( $r->titular ),
				$cel( $r->meio . ( $r->final4 ? ' •' . $r->final4 : '' ) ),
				$r->parcelas ? $r->parcela . '/' . $r->parcelas : '',
				$r->status,
				$r->origem,
				$r->reembolsavel ? 'sim' : '',
			), ';' );
		}
		fclose( $out ); // phpcs:ignore
		Carteiraok_Log::info( 'Carteira ' . $cid . ': dados baixados pelo usuário ' . get_current_user_id() . '.' );
		exit;
	}

	/** Exclui a conta de quem pediu. Devolve true ou WP_Error. */
	public static function excluir_conta( $user_id ) {
		global $wpdb;
		$u = get_userdata( $user_id );
		if ( ! $u || $u->has_cap( 'edit_posts' ) ) {
			return new WP_Error( 'admin', 'Conta de administrador não é excluída por aqui.' );
		}
		$cid  = Carteiraok_Carteira::da_pessoa( $user_id );
		$dono = $cid ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT dono_id FROM ' . Carteiraok_DB::tabela( 'carteiras' ) . ' WHERE id = %d', $cid ) ) : 0;
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$apagar_usuarios = array( (int) $user_id );

		if ( $cid && $dono === (int) $user_id ) {
			foreach ( Carteiraok_Carteira::membros( $cid ) as $m ) {
				$apagar_usuarios[] = (int) $m->user_id;
			}
			foreach ( self::TABELAS as $t ) {
				$wpdb->delete( Carteiraok_DB::tabela( $t ), array( 'carteira_id' => $cid ) );
			}
			$wpdb->delete( Carteiraok_DB::tabela( 'carteiras' ), array( 'id' => $cid ) );
			Carteiraok_Logos::apagar_da_carteira( $cid );
			delete_transient( 'carteiraok_link_' . $cid );
			delete_option( 'carteiraok_convite_de_' . $cid );
			delete_option( 'carteiraok_lugares_' . $cid );
			delete_option( Carteiraok_Captura::OPC_CARTOES . $cid );
			Carteiraok_Log::info( 'Carteira ' . $cid . ' excluída pelo dono (LGPD).' );
		} elseif ( $cid ) {
			$wpdb->delete( Carteiraok_DB::tabela( 'membros' ), array( 'carteira_id' => $cid, 'user_id' => (int) $user_id ) );
			foreach ( array( 'posicoes', 'pendencias', 'conectores' ) as $t ) {
				$wpdb->delete( Carteiraok_DB::tabela( $t ), array( 'carteira_id' => $cid, 'user_id' => (int) $user_id ) );
			}
			$wpdb->update( Carteiraok_DB::tabela( 'lancamentos' ), array( 'lancado_por' => null ), array( 'carteira_id' => $cid, 'lancado_por' => (int) $user_id ) );
			$wpdb->update( Carteiraok_DB::tabela( 'pagamentos' ), array( 'lancado_por' => null ), array( 'carteira_id' => $cid, 'lancado_por' => (int) $user_id ) );
			$wpdb->update( Carteiraok_DB::tabela( 'transferencias' ), array( 'lancado_por' => null ), array( 'carteira_id' => $cid, 'lancado_por' => (int) $user_id ) );
			$wpdb->update( Carteiraok_DB::tabela( 'ia_uso' ), array( 'user_id' => 0 ), array( 'carteira_id' => $cid, 'user_id' => (int) $user_id ) );
			$wpdb->update( Carteiraok_DB::tabela( 'documentos' ), array( 'enviado_por' => null ), array( 'carteira_id' => $cid, 'enviado_por' => (int) $user_id ) );
			Carteiraok_Log::info( 'Usuário ' . (int) $user_id . ' saiu da carteira ' . $cid . ' e excluiu a conta (LGPD).' );
		}
		foreach ( array_unique( $apagar_usuarios ) as $id ) {
			Carteiraok_Assistente::esquecer( $id );
			$x = get_userdata( $id );
			if ( $x && ! $x->has_cap( 'edit_posts' ) ) {
				$email = $x->user_email;
				wp_delete_user( $id );
				wp_mail( $email, 'Sua conta no Carteiraok foi excluída', "Olá.\n\nSua conta no Carteiraok foi excluída, junto com os dados ligados a ela, como pedido.\n\nSe não foi você, responda este e-mail." );
			}
		}
		return true;
	}
}
