<?php
/**
 * Plugin Name:       BCCOHP Site Search (Typesense)
 * Plugin URI:        https://github.com/Digital-Atlas/bccohp-search
 * Description:       Indexes Pages, News posts, Public Notifications and PDFs into a self-hosted Typesense server and provides the site search page. Replaces SearchWP and FacetWP.
 * Version:           1.2.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Leap Creative Group
 * Text Domain:       bccohp-search
 *
 * Configuration lives in wp-config.php:
 *
 *   define( 'BCCOHP_TS_HOST', 'localhost' );        // server-side host PHP uses for indexing
 *   define( 'BCCOHP_TS_PORT', 8108 );
 *   define( 'BCCOHP_TS_PROTOCOL', 'http' );
 *   define( 'BCCOHP_TS_ADMIN_KEY', 'change-me' );    // never sent to the browser
 *
 * Optional:
 *   define( 'BCCOHP_TS_PUBLIC_HOST', 'search.example.ca' ); // host the browser uses, if different
 *   define( 'BCCOHP_TS_PUBLIC_PORT', 443 );
 *   define( 'BCCOHP_TS_PUBLIC_PROTOCOL', 'https' );
 *   define( 'BCCOHP_TS_SEARCH_KEY', '...' );        // otherwise a search-only key is created automatically
 *   define( 'BCCOHP_TS_COLLECTION', 'bccohp_content' );
 *   define( 'BCCOHP_PDFTOTEXT', '/opt/homebrew/bin/pdftotext' );
 *   define( 'BCCOHP_GITHUB_TOKEN', 'github_pat_…' );  // updates from GitHub while the repo is private (see includes/updater.php)
 */

defined( 'ABSPATH' ) || exit;

define( 'BCCOHP_SEARCH_VERSION', '1.2.0' );
define( 'BCCOHP_SEARCH_FILE', __FILE__ );
define( 'BCCOHP_SEARCH_DIR', plugin_dir_path( __FILE__ ) );
define( 'BCCOHP_SEARCH_URL', plugin_dir_url( __FILE__ ) );

require_once BCCOHP_SEARCH_DIR . 'includes/class-client.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-indexer.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-pdf-text.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-sync.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-tuning.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-admin.php';
require_once BCCOHP_SEARCH_DIR . 'includes/class-frontend.php';
require_once BCCOHP_SEARCH_DIR . 'includes/updater.php';

/**
 * Read a configuration value from wp-config constants, with defaults.
 *
 * @param string $key host|port|protocol|admin_key|public_host|public_port|public_protocol|search_key|collection
 * @return mixed
 */
function bccohp_search_config( $key ) {
	$defaults = array(
		'host'            => 'localhost',
		'port'            => 8108,
		'protocol'        => 'http',
		'admin_key'       => '',
		'search_key'      => '',
		'collection'      => 'bccohp_content',
	);
	$const = 'BCCOHP_TS_' . strtoupper( $key );
	if ( defined( $const ) ) {
		return constant( $const );
	}
	if ( 'public_host' === $key ) {
		return bccohp_search_config( 'host' );
	}
	if ( 'public_port' === $key ) {
		return bccohp_search_config( 'port' );
	}
	if ( 'public_protocol' === $key ) {
		return bccohp_search_config( 'protocol' );
	}
	if ( 'search_key' === $key ) {
		return bccohp_search_stored_key();
	}
	return isset( $defaults[ $key ] ) ? $defaults[ $key ] : null;
}

/**
 * Identifies the Typesense server in use, so a browser key made for one server
 * (e.g. local Docker) is never sent to another (e.g. Typesense Cloud).
 */
function bccohp_search_server_id() {
	return md5( strtolower( bccohp_search_config( 'protocol' ) . '://' . bccohp_search_config( 'host' ) . ':' . bccohp_search_config( 'port' ) ) );
}

/** The stored search-only key for the current server, or ''. */
function bccohp_search_stored_key() {
	$stored = get_option( 'bccohp_search_key', array() );
	if ( is_array( $stored ) && isset( $stored['server'], $stored['value'] ) && bccohp_search_server_id() === $stored['server'] ) {
		return (string) $stored['value'];
	}
	return ''; // None yet, made for a different server, or the old single-string format.
}

/**
 * Live mode: the new search replaces site search for everyone (?s= searches go to the
 * search page, autocomplete on every search box). Off by default, so the plugin can run
 * next to SearchWP on a live site while staff test it. Switched on under Tools → Site Search,
 * or forced with define( 'BCCOHP_TS_LIVE', true ).
 */
function bccohp_search_is_live() {
	if ( defined( 'BCCOHP_TS_LIVE' ) ) {
		return (bool) BCCOHP_TS_LIVE;
	}
	return (bool) get_option( 'bccohp_search_live', false );
}

/** Who can try the new search while it's in preview. */
function bccohp_search_can_preview() {
	return is_user_logged_in() && current_user_can( apply_filters( 'bccohp_search_preview_capability', 'edit_posts' ) );
}

/** True when the new search should be shown to the current visitor. */
function bccohp_search_visible() {
	return bccohp_search_is_live() || bccohp_search_can_preview();
}

/** True when the admin key is configured, so indexing can run. */
function bccohp_search_is_configured() {
	return '' !== (string) bccohp_search_config( 'admin_key' );
}

/** Write to the PHP error log when WP_DEBUG_LOG is on. */
function bccohp_search_log( $message ) {
	if ( defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG ) {
		error_log( '[bccohp-search] ' . ( is_string( $message ) ? $message : wp_json_encode( $message ) ) ); // phpcs:ignore
	}
}

BCCOHP_Search_Sync::init();
BCCOHP_Search_PDF_Text::init();
BCCOHP_Search_Admin::init();
BCCOHP_Search_Frontend::init();

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once BCCOHP_SEARCH_DIR . 'includes/class-cli.php';
	WP_CLI::add_command( 'bccohp-search', 'BCCOHP_Search_CLI' );
}

register_activation_hook( __FILE__, array( 'BCCOHP_Search_Frontend', 'activate' ) );
register_activation_hook( __FILE__, array( 'BCCOHP_Search_Sync', 'schedule' ) );
register_deactivation_hook( __FILE__, array( 'BCCOHP_Search_Sync', 'unschedule' ) );
