<?php
/**
 * PDF text extraction without a server process.
 *
 * Order: cached text → text SearchWP already extracted → pdftotext (if the host has it and allows exec)
 * → bundled smalot/pdfparser (plain PHP). Reading a PDF can take a few seconds, so during normal
 * requests (uploads, edits, admin rebuild batches) extraction is deferred to a background WP-Cron
 * event; the PDF is indexed by title meanwhile and re-synced once its text is ready.
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_PDF_Text {

	const CRON_HOOK = 'bccohp_search_extract_pdf';

	/** @var bool Allow slow extraction in this request (cron, WP-CLI). */
	private static $allow_slow = false;

	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_deferred' ) );
	}

	public static function allow_slow( $allow = true ) {
		self::$allow_slow = (bool) $allow;
	}

	/** True when the bundled parser can run on this server. */
	public static function parser_available() {
		return function_exists( 'mb_convert_encoding' ) && function_exists( 'gzuncompress' ) && function_exists( 'iconv' )
			&& is_readable( BCCOHP_SEARCH_DIR . 'vendor/pdfparser/src/Smalot/PdfParser/Parser.php' );
	}

	/** Largest PDF the bundled parser will try (bytes). Bigger files are indexed by title/caption only. */
	public static function max_bytes() {
		return (int) apply_filters( 'bccohp_search_pdf_max_bytes', 20 * MB_IN_BYTES );
	}

	private static function autoload() {
		static $registered = false;
		if ( $registered ) {
			return;
		}
		$registered = true;
		$base       = BCCOHP_SEARCH_DIR . 'vendor/pdfparser/src/';
		spl_autoload_register(
			function ( $class ) use ( $base ) {
				if ( 0 !== strpos( $class, 'Smalot\\PdfParser\\' ) ) {
					return;
				}
				$file = $base . str_replace( '\\', '/', $class ) . '.php';
				if ( is_readable( $file ) ) {
					require_once $file;
				}
			}
		);
	}

	/**
	 * Extract with the bundled parser. Returns '' on any failure (encrypted, damaged, too large, scanned).
	 */
	public static function extract_with_parser( $file ) {
		if ( ! self::parser_available() || ! $file || ! is_readable( $file ) ) {
			return '';
		}
		$size = (int) @filesize( $file ); // phpcs:ignore
		if ( $size <= 0 || $size > self::max_bytes() ) {
			return '';
		}
		self::autoload();
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		@set_time_limit( 120 ); // phpcs:ignore
		try {
			$config = new \Smalot\PdfParser\Config();
			$config->setRetainImageContent( false );
			$config->setIgnoreEncryption( true );
			$config->setDecodeMemoryLimit( 64 * MB_IN_BYTES );
			$parser = new \Smalot\PdfParser\Parser( array(), $config );
			$text   = $parser->parseFile( $file )->getText();
			return is_string( $text ) ? $text : '';
		} catch ( \Throwable $e ) {
			bccohp_search_log( 'PDF parse failed for ' . basename( $file ) . ': ' . $e->getMessage() );
			return '';
		}
	}

	/** Queue background extraction for a PDF (deduplicated by WP-Cron). */
	public static function defer( $post_id ) {
		$args = array( (int) $post_id );
		if ( ! wp_next_scheduled( self::CRON_HOOK, $args ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_HOOK, $args );
		}
	}

	/** WP-Cron: extract the text, then update the search entry. */
	public static function run_deferred( $post_id ) {
		self::allow_slow( true );
		BCCOHP_Search_Indexer::clear_pdf_text( $post_id, false );
		BCCOHP_Search_Indexer::pdf_text( $post_id );
		if ( bccohp_search_is_configured() ) {
			BCCOHP_Search_Indexer::sync_ids( array( (int) $post_id ) );
		}
	}

	public static function slow_allowed() {
		return self::$allow_slow || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
	}
}
