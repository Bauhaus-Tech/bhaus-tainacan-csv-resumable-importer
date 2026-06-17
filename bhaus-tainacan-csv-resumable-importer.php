<?php
/**
 * Plugin Name:       Bhaus Tainacan CSV Resumable Importer
 * Plugin URI:        https://bauhaustech.com/
 * Description:       Adds a Tainacan CSV importer that processes attachments (special_attachments) one per background iteration instead of all at once. Prevents PHP max_execution_time fatals on items with many attachments and the resulting import restart/duplication. Does not modify Tainacan core. Independent add-on, not affiliated with the Tainacan project.
 * Version:           1.0.0
 * Requires at least: 5.9
 * Tested up to:      6.9
 * Requires PHP:      7.4
 * Author:            Bauhaus Tech
 * Author URI:        https://bauhaustech.com/
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       bhaus-tainacan-csv-resumable-importer
 * Domain Path:       /languages
 * Requires Plugins:  tainacan
 *
 * @package Bhaus\Tainacan
 */

namespace Bhaus\Tainacan;

defined( 'ABSPATH' ) || exit;

const SLUG = 'bhaus_csv_resumable';

/**
 * Lazy autoload of the subclass.
 *
 * The subclass extends \Tainacan\Importer\CSV, which only exists once Tainacan
 * is loaded. We load the file only when the class is actually referenced (at
 * importer registration/instantiation time), ensuring the parent class is
 * already available through Tainacan's autoloader.
 */
spl_autoload_register(
	function ( $class ) {
		if ( __NAMESPACE__ . '\\CSV_Resumable' === $class ) {
			require_once __DIR__ . '/includes/class-bhaus-csv-resumable.php';
		}
	}
);

/**
 * Registers the importer in Tainacan.
 *
 * The class_name must start with a backslash because Importer_Handler matches
 * the object against the definition via '\\' . get_class($object).
 */
add_action(
	'tainacan-register-importers',
	function () {
		if ( ! class_exists( '\Tainacan\Importer_Handler' ) ) {
			return;
		}
		\Tainacan\Importer_Handler::get_instance()->register_importer(
			array(
				'name'              => __( 'CSV (resumable attachments)', 'bhaus-tainacan-csv-resumable-importer' ),
				'description'       => __( 'Imports items from a CSV file, processing attachments one at a time so items with many files do not exceed the execution time limit.', 'bhaus-tainacan-csv-resumable-importer' ),
				'slug'              => SLUG,
				'class_name'        => '\\' . __NAMESPACE__ . '\\CSV_Resumable',
				'manual_collection' => true,
				'manual_mapping'    => true,
			)
		);
	}
);

/**
 * Admin notice shown when Tainacan is not active.
 */
add_action(
	'admin_notices',
	function () {
		if ( class_exists( '\Tainacan\Importer\CSV' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			sprintf(
				/* translators: %s: this plugin's display name. */
				esc_html__( '“%s” requires the Tainacan plugin to be active.', 'bhaus-tainacan-csv-resumable-importer' ),
				'Bhaus Tainacan CSV Resumable Importer'
			)
		);
	}
);
