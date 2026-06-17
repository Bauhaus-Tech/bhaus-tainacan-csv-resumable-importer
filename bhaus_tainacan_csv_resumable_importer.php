<?php
/**
 * Plugin Name:       Bhaus Tainacan CSV Resumable Importer
 * Plugin URI:        https://bauhaustech.com.br/
 * Description:       Adiciona ao Tainacan um importador CSV que processa os anexos (special_attachments) um por iteração do processo em segundo plano, em vez de todos de uma vez. Evita estourar o max_execution_time do PHP em itens com muitos anexos e a consequente reinicialização/duplicação da importação. Não modifica o núcleo do Tainacan.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Requires PHP:      7.4
 * Author:            Bauhaus Tech
 * Author URI:        https://bauhaustech.com.br/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       bhaus-tainacan-csv-resumable-importer
 * Requires Plugins:  tainacan
 *
 * @package Bhaus\Tainacan
 */

namespace Bhaus\Tainacan;

defined( 'ABSPATH' ) || exit;

const SLUG = 'bhaus_csv_resumable';

/**
 * Lazy autoload da subclasse.
 *
 * A subclasse estende \Tainacan\Importer\CSV, que só existe quando o Tainacan
 * está carregado. Carregamos o arquivo apenas quando a classe é realmente
 * referenciada (no momento do registro/instanciação do importador), garantindo
 * que a classe-pai já esteja disponível via autoloader do Tainacan.
 */
spl_autoload_register(
	function ( $class ) {
		if ( __NAMESPACE__ . '\\CSV_Resumable' === $class ) {
			require_once __DIR__ . '/includes/class-bhaus-csv-resumable.php';
		}
	}
);

/**
 * Registra o importador no Tainacan.
 *
 * O class_name precisa começar com barra invertida porque o Importer_Handler
 * casa o objeto com a definição via '\\' . get_class($object).
 */
add_action(
	'tainacan-register-importers',
	function () {
		if ( ! class_exists( '\Tainacan\Importer_Handler' ) ) {
			return;
		}
		\Tainacan\Importer_Handler::get_instance()->register_importer(
			array(
				'name'              => __( 'CSV (anexos resumíveis)', 'bhaus-tainacan-csv-resumable-importer' ),
				'description'       => __( 'Importa itens de um CSV processando os anexos um a um, sem estourar o tempo de execução em itens com muitos arquivos.', 'bhaus-tainacan-csv-resumable-importer' ),
				'slug'              => SLUG,
				'class_name'        => '\\' . __NAMESPACE__ . '\\CSV_Resumable',
				'manual_collection' => true,
				'manual_mapping'    => true,
			)
		);
	}
);

/**
 * Aviso no admin caso o Tainacan não esteja ativo.
 */
add_action(
	'admin_notices',
	function () {
		if ( class_exists( '\Tainacan\Importer\CSV' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Bhaus Tainacan CSV Resumable Importer requer o plugin Tainacan ativo.', 'bhaus-tainacan-csv-resumable-importer' )
		);
	}
);
