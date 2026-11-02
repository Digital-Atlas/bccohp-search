<?php
/**
 * WP-CLI commands.
 *
 *   wp bccohp-search status
 *   wp bccohp-search rebuild [--batch=<n>]
 *   wp bccohp-search sync <id>...
 *   wp bccohp-search show <id>
 *   wp bccohp-search new-search-key
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_CLI {

	/**
	 * Show connection, index and key status.
	 */
	public function status() {
		foreach ( BCCOHP_Search_Admin::status_rows() as $label => $value ) {
			WP_CLI::log( str_pad( $label . ':', 22 ) . wp_strip_all_tags( $value ) );
		}
	}

	/**
	 * Rebuild the whole index into a new collection, then switch the site to it.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<n>]
	 * : Documents per batch. Default 50.
	 */
	public function rebuild( $args, $assoc ) {
		$size  = max( 1, (int) ( $assoc['batch'] ?? 50 ) );
		BCCOHP_Search_PDF_Text::allow_slow( true ); // WP-CLI has no time limit, so read PDFs inline.
		$state = BCCOHP_Search_Indexer::rebuild_start();
		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}
		$total    = count( $state['ids'] );
		$progress = \WP_CLI\Utils\make_progress_bar( 'Indexing into ' . $state['collection'], $total );
		for ( $offset = 0; $offset < $total; $offset += $size ) {
			$state = BCCOHP_Search_Indexer::rebuild_batch( $offset, $size );
			if ( is_wp_error( $state ) ) {
				WP_CLI::error( $state->get_error_message() );
			}
			$progress->tick( min( $size, $total - $offset ) );
		}
		$progress->finish();
		$state = BCCOHP_Search_Indexer::rebuild_finish();
		if ( is_wp_error( $state ) ) {
			WP_CLI::error( $state->get_error_message() );
		}
		foreach ( $state['failed'] as $f ) {
			WP_CLI::warning( 'Post ' . $f['id'] . ': ' . $f['error'] );
		}
		WP_CLI::success( sprintf( '%d documents indexed, %d skipped, %d failed. Search now uses %s.', $state['imported'], $state['skipped'], count( $state['failed'] ), $state['collection'] ) );
	}

	/**
	 * Re-sync specific posts (upserts or deletes as appropriate).
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Post or attachment IDs.
	 */
	public function sync( $args ) {
		$failed = BCCOHP_Search_Indexer::sync_ids( array_map( 'intval', $args ) );
		if ( $failed ) {
			WP_CLI::error( 'Failed: ' . implode( ', ', $failed ) );
		}
		WP_CLI::success( 'Synced ' . count( $args ) . ' item(s).' );
	}

	/**
	 * Print the document that would be indexed for a post, for checking the mapping.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Post or attachment ID.
	 */
	public function show( $args ) {
		$id = (int) $args[0];
		WP_CLI::log( 'Indexable: ' . ( BCCOHP_Search_Indexer::is_indexable( $id ) ? 'yes' : 'no' ) );
		$doc = BCCOHP_Search_Indexer::document( $id );
		if ( $doc && isset( $doc['content'] ) && strlen( $doc['content'] ) > 400 ) {
			$doc['content'] = substr( $doc['content'], 0, 400 ) . '… (' . strlen( $doc['content'] ) . ' chars)';
		}
		WP_CLI::log( wp_json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Create a new search-only key for the browser and store it.
	 *
	 * @subcommand new-search-key
	 */
	public function new_search_key() {
		$key = BCCOHP_Search_Indexer::ensure_search_key( true );
		if ( is_wp_error( $key ) ) {
			WP_CLI::error( $key->get_error_message() );
		}
		WP_CLI::success( 'New search-only key stored.' );
	}
}
