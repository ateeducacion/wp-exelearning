<?php
/**
 * Main plugin class.
 *
 * This class is responsible for loading and initializing all plugin components.
 *
 * @package Exelearning
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Class ExeLearning.
 *
 * Loads and initializes all components of the plugin.
 */
class ExeLearning {

	/**
	 * Plugin version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * Instantiated plugin components, keyed by short name.
	 *
	 * Grouped into a single registry instead of one property per component so
	 * the class stays under the field-count limit and new components don't
	 * require a new property each.
	 *
	 * @var array<string, object>
	 */
	private $components = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->version = EXELEARNING_VERSION;
		$this->init_components();
		$this->setup_hooks();
		$this->load_i18n();
	}

	/**
	 * Initializes all plugin components.
	 */
	private function init_components() {
		$this->components = array(
			'mime_types'         => new ExeLearning_Mime_Types(),
			'shortcodes'         => new ExeLearning_Shortcodes(),
			'media_library'      => new ExeLearning_Media_Library(),
			'i18n'               => new ExeLearning_I18n(),
			'admin_settings'     => new ExeLearning_Admin_Settings(),
			'elp_upload_handler' => new ExeLearning_Elp_Upload_Handler(),
			'elp_upload_block'   => new ExeLearning_Elp_Upload_Block(),
			'editor'             => new ExeLearning_Editor(),
			'export_bootstrap'   => new ExeLearning_Export_Bootstrap(),
			'rest_api'           => new ExeLearning_REST_API(),
			'site_health'        => new ExeLearning_Site_Health(),
		);

		if ( is_admin() ) {
			$this->components['admin_styles'] = new ExeLearning_Admin_Styles();
		}
	}

	/**
	 * Sets up plugin hooks.
	 */
	private function setup_hooks() {
		// Early so migrated options are in place before settings registration
		// (priority 10) and any admin page render reads them.
		add_action( 'admin_init', array( 'ExeLearning_Upgrader', 'maybe_upgrade' ), 5 );
		add_action( 'init', array( $this->components['shortcodes'], 'register_shortcodes' ) );
		$this->components['mime_types']->register_mime_types();
		$this->components['elp_upload_handler']->register();
		add_filter( 'site_status_tests', array( $this->components['site_health'], 'add_test' ) );
	}

	/**
	 * Loads plugin translations.
	 *
	 * Registered on `init` (not `plugins_loaded`) because WordPress 6.7+ warns
	 * via `_doing_it_wrong()` when a text domain is loaded before `init`.
	 */
	private function load_i18n() {
		add_action( 'init', array( $this->components['i18n'], 'load_textdomain' ) );
	}
}
