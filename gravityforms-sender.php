<?php
/**
 * Plugin Name:       Gravity Forms Sender Add-On
 * Plugin URI:        https://github.com/hughc/gravityforms-sender-net
 * Description:       Sends Gravity Forms submissions to a Sender (sender.net) group: API-token auth, one or more feeds per form, field mapping and a per-entry delivery audit.
 * Version:           1.0.0
 * Requires PHP:      7.4
 * Requires at least: 6.5
 * Author:            The Piano Tree
 * License:           GPL-3.0-or-later
 * Text Domain:       gravityforms-sender
 * Domain Path:       /languages
 * GitHub Plugin URI: https://github.com/hughc/gravityforms-sender-net
 * Primary Branch:    master
 *
 * @package GravityFormsSender
 */

defined( 'ABSPATH' ) || exit;

define( 'GFORMS_SENDER_VERSION', '1.0.0' );
define( 'GFORMS_SENDER_MIN_GF_VERSION', '2.9.4' );
define( 'GFORMS_SENDER_FILE', __FILE__ );
define( 'GFORMS_SENDER_PATH', plugin_dir_path( __FILE__ ) );
define( 'GFORMS_SENDER_URL', plugin_dir_url( __FILE__ ) );

/**
 * Register the add-on once Gravity Forms has loaded its add-on registry.
 */
class GFSender_Bootstrap {

	/**
	 * Load the add-on framework, then register the add-on with it.
	 *
	 * Runs on gform_loaded, before GFAddOn::init_addons() instantiates the registry.
	 */
	public static function load() {
		if ( ! method_exists( 'GFForms', 'include_addon_framework' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_dependency_notice' ) );

			return;
		}

		GFForms::include_addon_framework();
		GFForms::include_feed_addon_framework();

		if ( ! class_exists( 'GFFeedAddOn' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_dependency_notice' ) );

			return;
		}

		if ( ! version_compare( GFCommon::$version, GFORMS_SENDER_MIN_GF_VERSION, '>=' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'outdated_notice' ) );

			return;
		}

		require_once GFORMS_SENDER_PATH . 'includes/class-gfsender.php';

		// GF calls GFSender::get_instance() itself when it initialises the registry.
		GFAddOn::register( 'GFSender' );
	}

	/**
	 * Notice shown when Gravity Forms is not installed.
	 */
	public static function missing_dependency_notice() {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'Gravity Forms Sender Add-On requires Gravity Forms to be installed and active.', 'gravityforms-sender' )
		);
	}

	/**
	 * Notice shown when the installed Gravity Forms is older than the add-on needs.
	 */
	public static function outdated_notice() {
		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: required version, 2: installed version. */
					__( 'Gravity Forms Sender Add-On requires Gravity Forms %1$s or later; this site has %2$s.', 'gravityforms-sender' ),
					GFORMS_SENDER_MIN_GF_VERSION,
					GFCommon::$version
				)
			)
		);
	}
}

add_action( 'gform_loaded', array( 'GFSender_Bootstrap', 'load' ), 5 );

/**
 * Admin styling for the feed tools and status badges.
 */
add_action( 'admin_enqueue_scripts', 'gforms_sender_admin_css' );

/**
 * Enqueue the add-on's stylesheet on Gravity Forms screens.
 *
 * @param string $hook Current admin page hook.
 */
function gforms_sender_admin_css( $hook ) {
	unset( $hook );

	$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

	if ( ! in_array( $page, array( 'gf_settings', 'gf_edit_forms', 'gf_entries' ), true ) ) {
		return;
	}

	wp_enqueue_style(
		'gforms-sender-admin',
		GFORMS_SENDER_URL . 'assets/admin.css',
		array(),
		GFORMS_SENDER_VERSION
	);
}

register_activation_hook( __FILE__, 'gforms_sender_check_requirements' );

/**
 * Refuse to activate without Gravity Forms present.
 */
function gforms_sender_check_requirements() {
	if ( ! class_exists( 'GFFormsModel' ) ) {
		deactivate_plugins( plugin_basename( __FILE__ ) );
		wp_die(
			esc_html__( 'Gravity Forms Sender Add-On requires Gravity Forms to be installed and active.', 'gravityforms-sender' ),
			esc_html__( 'Missing dependency', 'gravityforms-sender' ),
			array( 'back_link' => true )
		);
	}

	// The catalogue cache belongs to whatever key was configured previously.
	GFSender_Api_Cleanup::clear();
}

/**
 * Small indirection so activation does not need the add-on class loaded.
 */
class GFSender_Api_Cleanup {
	/**
	 * Drop the cached group/field catalogues.
	 */
	public static function clear() {
		delete_transient( 'gfsender_groups' );
		delete_transient( 'gfsender_fields' );
	}
}
