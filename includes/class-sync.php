<?php
/**
 * Keeps Typesense in step with WordPress as content changes.
 *
 * Changed IDs are collected during the request and sent once at shutdown, after the
 * response has been flushed where possible. Failures go to a retry list that WP-Cron
 * works through every 15 minutes.
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Sync {

	const RETRY_OPTION = 'bccohp_search_retry';
	const CRON_HOOK    = 'bccohp_search_retry';

	/** @var array<int,bool> */
	private static $queue = array();

	/** @var bool */
	private static $paused = false;

	public static function init() {
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );
		add_action( 'add_attachment', array( __CLASS__, 'queue' ) );
		add_action( 'edit_attachment', array( __CLASS__, 'queue' ) );
		add_action( 'trashed_post', array( __CLASS__, 'queue' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'queue' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'queue' ) );
		add_action( 'set_object_terms', array( __CLASS__, 'on_set_terms' ), 10, 4 );
		add_action( 'edited_term', array( __CLASS__, 'on_term_changed' ), 10, 3 );
		add_action( 'pre_delete_term', array( __CLASS__, 'on_term_deleted' ), 10, 2 );
		add_action( 'acf/save_post', array( __CLASS__, 'queue' ), 20 );
		add_action( 'updated_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'on_meta' ), 10, 3 );
		// File replaced (Enable Media Replace, image editor, etc.): re-extract PDF text.
		add_filter( 'wp_update_attachment_metadata', array( __CLASS__, 'on_attachment_metadata' ), 10, 2 );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'process_retries' ) );
	}

	/** Pause live sync, e.g. during bulk imports. */
	public static function pause( $paused = true ) {
		self::$paused = (bool) $paused;
	}

	public static function on_save_post( $post_id, $post ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		self::queue( $post_id );
	}

	public static function on_set_terms( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( in_array( $taxonomy, array( BCCOHP_Search_Indexer::TAXONOMY, 'category' ), true ) ) {
			self::queue( $object_id );
		}
	}

	/** A renamed term changes every document that uses it. */
	public static function on_term_changed( $term_id, $tt_id, $taxonomy ) {
		if ( in_array( $taxonomy, array( BCCOHP_Search_Indexer::TAXONOMY, 'category' ), true ) ) {
			foreach ( (array) get_objects_in_term( (int) $term_id, $taxonomy ) as $object_id ) {
				self::queue( $object_id );
			}
		}
	}

	public static function on_term_deleted( $term_id, $taxonomy ) {
		self::on_term_changed( $term_id, 0, $taxonomy );
	}

	public static function on_meta( $meta_id, $object_id, $meta_key ) {
		$watched = array(
			BCCOHP_Search_Indexer::EXCLUDE_META,
			BCCOHP_Search_Indexer::PRIORITY_META,
			'_yoast_wpseo_meta-robots-noindex',
		);
		if ( in_array( $meta_key, $watched, true ) ) {
			self::queue( $object_id );
		}
	}

	public static function on_attachment_metadata( $data, $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( BCCOHP_Search_Indexer::is_pdf( $post ) ) {
			BCCOHP_Search_Indexer::clear_pdf_text( $attachment_id );
			self::queue( $attachment_id );
		}
		return $data;
	}

	/** Mark a post for syncing at the end of this request. */
	public static function queue( $post_id ) {
		$post_id = (int) $post_id;
		if ( self::$paused || $post_id <= 0 || ! bccohp_search_is_configured() ) {
			return;
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}
		$relevant = BCCOHP_Search_Indexer::is_pdf( $post ) || in_array( $post->post_type, BCCOHP_Search_Indexer::post_types(), true );
		if ( ! $relevant ) {
			return;
		}
		if ( empty( self::$queue ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), 100 );
		}
		self::$queue[ $post_id ] = true;
	}

	/** Send queued changes to Typesense. */
	public static function flush() {
		if ( empty( self::$queue ) ) {
			return;
		}
		$ids         = array_keys( self::$queue );
		self::$queue = array();

		// Don't make the editor wait for Typesense.
		if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) && ! wp_doing_ajax() && ! defined( 'REST_REQUEST' ) ) {
			fastcgi_finish_request();
		}

		$failed = BCCOHP_Search_Indexer::sync_ids( $ids );
		if ( $failed ) {
			self::add_retries( $failed );
		}
	}

	private static function add_retries( array $ids ) {
		$list = array_unique( array_merge( (array) get_option( self::RETRY_OPTION, array() ), array_map( 'intval', $ids ) ) );
		update_option( self::RETRY_OPTION, array_values( $list ), false );
	}

	public static function process_retries() {
		$ids = (array) get_option( self::RETRY_OPTION, array() );
		if ( ! $ids || ! bccohp_search_is_configured() ) {
			return;
		}
		$batch  = array_slice( $ids, 0, 100 );
		$rest   = array_slice( $ids, 100 );
		$failed = BCCOHP_Search_Indexer::sync_ids( $batch );
		update_option( self::RETRY_OPTION, array_values( array_unique( array_merge( $rest, $failed ) ) ), false );
	}

	public static function cron_schedules( $schedules ) {
		$schedules['bccohp_fifteen_minutes'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => 'Every 15 minutes',
		);
		return $schedules;
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'bccohp_fifteen_minutes', self::CRON_HOOK );
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}
}
