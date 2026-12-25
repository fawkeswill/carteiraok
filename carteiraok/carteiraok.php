<?php
/**
 * Plugin Name:       Carteiraok – finanças do dono de pequeno negócio (por Visão e Comando)
 * Plugin URI:        https://carteiraok.com.br
 * Description:       Controle financeiro pessoal e da empresa, sem misturar: mande nota, fatura ou extrato pelo WhatsApp e a IA lança tudo. Visão do mês e do ano.
 * Version:     0.59.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Visão e Comando
 * License:           GPLv2 or later
 * Text Domain:       carteiraok
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CARTEIRAOK_VERSION', '0.59.0' );
define( 'CARTEIRAOK_DB_VERSION', '19' );
define( 'CARTEIRAOK_FILE', __FILE__ );
define( 'CARTEIRAOK_DIR', plugin_dir_path( __FILE__ ) );
define( 'CARTEIRAOK_URL', plugin_dir_url( __FILE__ ) );

require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-util.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-db.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-log.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-carteira.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-logos.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-lancamentos.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-transferencias.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-historico.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-ia.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-leitura.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-rapido.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-whatsapp.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-captura.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-oauth.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-mcp.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-localizacao.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-pendencias.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-orcamento.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-categorias.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-robo.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-assistente.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-avisos.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-privacidade.php';
require_once CARTEIRAOK_DIR . 'includes/class-carteiraok-manutencao.php';
require_once CARTEIRAOK_DIR . 'admin/class-carteiraok-admin.php';
require_once CARTEIRAOK_DIR . 'public/class-carteiraok-conta.php';
require_once CARTEIRAOK_DIR . 'public/class-carteiraok-painel.php';
require_once CARTEIRAOK_DIR . 'public/class-carteiraok-ajuda.php';
require_once CARTEIRAOK_DIR . 'public/class-carteiraok-tela.php';

register_activation_hook( __FILE__, array( 'Carteiraok_DB', 'ativar' ) );

add_action( 'plugins_loaded', function () {
	Carteiraok_DB::verificar_atualizacao();
	Carteiraok_Conta::iniciar();
	Carteiraok_Painel::iniciar();
	Carteiraok_Tela::iniciar();
	Carteiraok_Admin::iniciar();
	Carteiraok_WhatsApp::iniciar();
	Carteiraok_Captura::iniciar();
	Carteiraok_OAuth::iniciar();
	Carteiraok_MCP::iniciar();
	Carteiraok_Localizacao::iniciar();
	Carteiraok_Pendencias::iniciar();
	Carteiraok_Orcamento::iniciar();
	Carteiraok_Avisos::iniciar();
	Carteiraok_Privacidade::iniciar();
	Carteiraok_Manutencao::iniciar();
} );
