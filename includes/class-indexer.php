<?php
/**
 * Decides what gets indexed, turns posts into Typesense documents, and runs full rebuilds.
 *
 * Full rebuilds write to a fresh timestamped collection, then point the alias
 * (BCCOHP_TS_COLLECTION, default "bccohp_content") at it, so search keeps working during a rebuild.
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Indexer {

	const TAXONOMY       = 'search-category';
	const MAX_CONTENT    = 60000;   // characters of body/PDF text stored per document
	const PDF_TEXT_META  = '_bccohp_pdf_text';
	const PDF_CHECK_META = '_bccohp_pdf_text_checked';
	const EXCLUDE_META   = '_bccohp_search_exclude';
	const PRIORITY_META  = '_bccohp_search_priority';
	const SCHEMA_VERSION = 3;         // 2 adds type_rank (the front end sorts on it once a rebuild has added it); 3 adds stemming
	const REBUILD_OPTION = 'bccohp_search_rebuild';

	/** Post types indexed when published. PDFs are handled separately. */
	public static function post_types() {
		return apply_filters( 'bccohp_search_post_types', array( 'page', 'post', 'public_notification' ) );
	}

	/** Display label for each kind of result; also the "Type" filter values. */
	public static function type_label( $post ) {
		$labels = apply_filters(
			'bccohp_search_type_labels',
			array(
				'page'                => 'Web page',
				'post'                => 'News Article',
				'public_notification' => 'Public Notification',
				'attachment'          => 'PDF Document',
			)
		);
		return isset( $labels[ $post->post_type ] ) ? $labels[ $post->post_type ] : ucfirst( $post->post_type );
	}

	/**
	 * How far up a kind of result sorts among equally relevant results: web pages first, then news and
	 * public notifications, then PDFs. Filter: bccohp_search_type_ranks.
	 */
	public static function type_rank( $post ) {
		$ranks = apply_filters(
			'bccohp_search_type_ranks',
			array(
				'page'                => 3,
				'post'                => 2,
				'public_notification' => 2,
				'pdf'                 => 1,
			)
		);
		$key = self::is_pdf( $post ) ? 'pdf' : $post->post_type;
		return isset( $ranks[ $key ] ) ? (int) $ranks[ $key ] : 2;
	}

	/**
	 * Result order for keyword searches, as a template: the browser puts the cleaned search words in place
	 * of {q}. Typesense allows 3 sort fields:
	 *  1. Groups: every web page (pages, news, public notifications) before any PDF. Inside each,
	 *     titles that are exactly the search, then titles containing all its words, then the rest.
	 *  2. Relevance, grouped into a few tiers (filter bccohp_search_relevance_buckets).
	 *  3. Rank: the post's search priority, then pages > news and notices > PDFs.
	 * Pinned results still come first. Filter bccohp_search_pdfs_last (default true): false lets a strong
	 * PDF match rank among web pages again. sort_by_plain() is used when a search has no usable words.
	 */
	public static function sort_by() {
		if ( ! self::has_rank() ) {
			return '_text_match:desc,priority:desc,date:desc'; // Index built before type_rank existed.
		}
		if ( apply_filters( 'bccohp_search_pdfs_last', true ) ) {
			$groups = '_eval([(post_type:!=pdf && title:=`{q}`):5,(post_type:!=pdf && title:`{q}`):4,(post_type:!=pdf):3,(title:=`{q}`):2,(title:`{q}`):1]):desc';
		} else {
			$groups = '_eval([(title:=`{q}`):2,(title:`{q}`):1]):desc';
		}
		return $groups . ',' . self::relevance() . ',type_rank:desc';
	}

	public static function sort_by_plain() {
		if ( ! self::has_rank() ) {
			return '_text_match:desc,priority:desc,date:desc';
		}
		return ( apply_filters( 'bccohp_search_pdfs_last', true ) ? '_eval(post_type:!=pdf):desc,' : '' ) . self::relevance() . ',type_rank:desc';
	}

	private static function has_rank() {
		$last = get_option( 'bccohp_search_last_rebuild' );
		return is_array( $last ) && ! empty( $last['schema'] ) && (int) $last['schema'] >= 2;
	}

	private static function relevance() {
		$buckets = max( 1, (int) apply_filters( 'bccohp_search_relevance_buckets', 3 ) );
		return '_text_match(buckets: ' . $buckets . '):desc';
	}

	/** The alias the site reads and writes. */
	public static function alias() {
		return (string) bccohp_search_config( 'collection' );
	}

	/* ---------------------------------------------------------------------
	 * What gets indexed
	 * ------------------------------------------------------------------- */

	public static function is_pdf( $post ) {
		return $post && 'attachment' === $post->post_type && 'application/pdf' === $post->post_mime_type;
	}

	/** Whether a post has at least one Search Category term. */
	public static function has_search_category( $post_id ) {
		$terms = wp_get_object_terms( (int) $post_id, self::TAXONOMY, array( 'fields' => 'ids' ) );
		return ! is_wp_error( $terms ) && ! empty( $terms );
	}

	/**
	 * Whether a post belongs in the index right now.
	 *
	 * @param WP_Post|int|null $post
	 */
	public static function is_indexable( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}

		if ( self::is_pdf( $post ) ) {
			// Only PDFs tagged with at least one Search Category; untagged files stay out of search.
			$ok = ( 'inherit' === $post->post_status || 'publish' === $post->post_status )
				&& ( ! apply_filters( 'bccohp_search_require_pdf_category', true ) || self::has_search_category( $post->ID ) );
		} else {
			$ok = in_array( $post->post_type, self::post_types(), true )
				&& 'publish' === $post->post_status
				&& '' === (string) $post->post_password
				// Respect Yoast "Allow search engines to show this in results? No".
				&& '1' !== (string) get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true );
		}

		// The search page itself isn't a result.
		if ( $ok && 'page' === $post->post_type && (int) $post->ID === BCCOHP_Search_Frontend::search_page_id() ) {
			$ok = false;
		}
		if ( $ok && get_post_meta( $post->ID, self::EXCLUDE_META, true ) ) {
			$ok = false;
		}
		if ( $ok && in_array( (int) $post->ID, array_map( 'intval', (array) apply_filters( 'bccohp_search_excluded_ids', array() ) ), true ) ) {
			$ok = false;
		}

		return (bool) apply_filters( 'bccohp_search_is_indexable', $ok, $post );
	}

	/** IDs of everything that should be in the index, in a stable order. */
	public static function all_ids() {
		$ids = get_posts(
			array(
				'post_type'        => self::post_types(),
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		$pdfs = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_mime_type'   => 'application/pdf',
				'tax_query'        => apply_filters( 'bccohp_search_require_pdf_category', true )
					? array( array( 'taxonomy' => self::TAXONOMY, 'operator' => 'EXISTS' ) )
					: array(),
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'suppress_filters' => true,
				'no_found_rows'    => true,
			)
		);
		return array_values( array_map( 'intval', array_merge( $ids, $pdfs ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Documents
	 * ------------------------------------------------------------------- */

	/** Collection schema. */
	public static function schema( $name ) {
		// Stemming matches word forms: contact/contacts, standard/standards, dentist/dentists.
		$stem = (bool) apply_filters( 'bccohp_search_stemming', true );
		return array(
			'name'                  => $name,
			'default_sorting_field' => 'date',
			'token_separators'      => array( '-', '/', '_' ),
			'fields'                => array(
				array( 'name' => 'post_id', 'type' => 'int32' ),
				array( 'name' => 'post_type', 'type' => 'string', 'facet' => true ),
				array( 'name' => 'content_type', 'type' => 'string', 'facet' => true ),
				array( 'name' => 'title', 'type' => 'string', 'stem' => $stem ),
				array( 'name' => 'summary', 'type' => 'string', 'optional' => true, 'stem' => $stem ),
				array( 'name' => 'content', 'type' => 'string', 'optional' => true, 'stem' => $stem ),
				array( 'name' => 'url', 'type' => 'string', 'index' => false, 'optional' => true ),
				array( 'name' => 'date', 'type' => 'int64' ),
				array( 'name' => 'date_label', 'type' => 'string', 'index' => false, 'optional' => true ),
				array( 'name' => 'search_category', 'type' => 'string[]', 'facet' => true, 'optional' => true ),
				array( 'name' => 'news_category', 'type' => 'string[]', 'facet' => true, 'optional' => true ),
				array( 'name' => 'professional_type', 'type' => 'string', 'facet' => true, 'optional' => true ),
				array( 'name' => 'issuing_college', 'type' => 'string', 'facet' => true, 'optional' => true ),
				array( 'name' => 'action_taken', 'type' => 'string[]', 'facet' => true, 'optional' => true ),
				array( 'name' => 'location', 'type' => 'string', 'optional' => true ),
				array( 'name' => 'priority', 'type' => 'int32' ),
				array( 'name' => 'type_rank', 'type' => 'int32', 'optional' => true ),
			),
		);
	}

	/** Plain text from HTML or text: no tags, shortcodes, entities or runs of whitespace. */
	public static function clean_text( $text, $max = self::MAX_CONTENT ) {
		$text = (string) $text;
		// Drop invalid UTF-8 (some PDFs yield it); otherwise the document can't be sent to Typesense.
		if ( function_exists( 'mb_convert_encoding' ) && ! mb_check_encoding( $text, 'UTF-8' ) ) {
			$text = mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
		}
		$text = preg_replace( '#<(script|style|noscript)[^>]*>.*?</\1>#is', ' ', $text );
		$text = strip_shortcodes( $text );
		$text = preg_replace( '/\[[^\]]{1,200}\]/', ' ', $text ); // shortcodes whose plugin is inactive
		$text = preg_replace( '#<(br|/p|/div|/li|/h[1-6]|/tr)[^>]*>#i', "\n", $text );
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[\x{00A0}\x{202F}\x{2007}]/u', ' ', $text );
		// Repair punctuation garbled by an earlier PDF extractor (UTF-8 read as CP866), e.g. "BoardтАЩs".
		$text = strtr(
			$text,
			array(
				'тАЩ' => '’', 'тАШ' => '‘', 'тАЬ' => '“', 'тАЭ' => '”',
				'тАУ' => '–', 'тАФ' => '—', 'тАж' => '…', 'тАв' => '•',
			)
		);
		$text = preg_replace( '/[ \t\r\f\v]+/u', ' ', $text );
		$text = preg_replace( '/\s*\n\s*/u', "\n", $text );
		$text = trim( preg_replace( "/\n{2,}/", "\n", $text ) );
		if ( $max && function_exists( 'mb_substr' ) && mb_strlen( $text ) > $max ) {
			$text = mb_substr( $text, 0, $max );
		}
		return $text;
	}

	/** Decoded term names for a taxonomy. */
	private static function term_names( $post_id, $taxonomy, array $skip = array() ) {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( empty( $terms ) || is_wp_error( $terms ) ) {
			return array();
		}
		$names = array();
		foreach ( $terms as $term ) {
			if ( in_array( $term->slug, $skip, true ) ) {
				continue;
			}
			$names[] = html_entity_decode( $term->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return array_values( array_unique( $names ) );
	}

	/**
	 * Text of a PDF: cached text, then SearchWP's extracted text, then pdftotext, then the bundled
	 * PHP parser. The result is cached. Slow extraction is deferred to WP-Cron outside cron/CLI.
	 */
	public static function pdf_text( $post_id ) {
		$cached = get_post_meta( $post_id, self::PDF_TEXT_META, true );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}
		if ( get_post_meta( $post_id, self::PDF_CHECK_META, true ) ) {
			return ''; // Already tried; nothing extractable (e.g. a scanned PDF).
		}

		$text = get_post_meta( $post_id, 'searchwp_content', true );
		if ( ! is_string( $text ) || '' === trim( $text ) ) {
			$file = get_attached_file( $post_id );
			$text = self::extract_with_pdftotext( $file );
			if ( '' === trim( $text ) && BCCOHP_Search_PDF_Text::parser_available() ) {
				if ( ! BCCOHP_Search_PDF_Text::slow_allowed() ) {
					BCCOHP_Search_PDF_Text::defer( $post_id ); // Index by title now; text follows shortly.
					return '';
				}
				update_post_meta( $post_id, self::PDF_CHECK_META, time() ); // Mark first, so a crash isn't retried forever.
				$text = BCCOHP_Search_PDF_Text::extract_with_parser( $file );
			}
		}
		$text = self::clean_text( $text );

		update_post_meta( $post_id, self::PDF_TEXT_META, wp_slash( $text ) );
		update_post_meta( $post_id, self::PDF_CHECK_META, time() );
		return $text;
	}

	/** Forget cached PDF text, e.g. after the file is replaced. Optionally queue re-extraction. */
	public static function clear_pdf_text( $post_id, $requeue = true ) {
		delete_post_meta( $post_id, self::PDF_TEXT_META );
		delete_post_meta( $post_id, self::PDF_CHECK_META );
		delete_post_meta( $post_id, 'searchwp_content' ); // Stale once the file changes.
		if ( $requeue && BCCOHP_Search_PDF_Text::parser_available() && ! self::pdftotext_path() ) {
			BCCOHP_Search_PDF_Text::defer( $post_id );
		}
	}

	/** Path to pdftotext, or '' when it isn't available. */
	public static function pdftotext_path() {
		if ( ! function_exists( 'exec' ) ) {
			return '';
		}
		$candidates = array_filter(
			array(
				defined( 'BCCOHP_PDFTOTEXT' ) ? BCCOHP_PDFTOTEXT : '',
				'/opt/homebrew/bin/pdftotext',
				'/usr/local/bin/pdftotext',
				'/usr/bin/pdftotext',
			)
		);
		foreach ( $candidates as $path ) {
			if ( @is_executable( $path ) ) { // phpcs:ignore
				return $path;
			}
		}
		return '';
	}

	private static function extract_with_pdftotext( $file ) {
		$bin = self::pdftotext_path();
		if ( ! $bin || ! $file || ! is_readable( $file ) ) {
			return '';
		}
		$output = array();
		$code   = 1;
		exec( escapeshellarg( $bin ) . ' -q -enc UTF-8 ' . escapeshellarg( $file ) . ' - 2>/dev/null', $output, $code ); // phpcs:ignore
		return 0 === $code ? implode( "\n", $output ) : '';
	}

	/**
	 * Build the Typesense document for a post.
	 *
	 * @param WP_Post|int $post
	 * @return array|null
	 */
	public static function document( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return null;
		}

		$title = self::clean_text( get_the_title( $post ), 500 );
		$doc   = array(
			'id'           => (string) $post->ID,
			'post_id'      => (int) $post->ID,
			'post_type'    => self::is_pdf( $post ) ? 'pdf' : $post->post_type,
			'content_type' => self::type_label( $post ),
			'title'        => '' !== $title ? $title : '(untitled)',
			'date'         => (int) get_post_time( 'U', true, $post ),
			'date_label'   => get_the_date( 'F j, Y', $post ),
			'priority'     => (int) get_post_meta( $post->ID, self::PRIORITY_META, true ),
			// Sort rank: search priority (multiples of 10) first, then the kind of result (1–3).
			'type_rank'    => self::type_rank( $post ) + (int) get_post_meta( $post->ID, self::PRIORITY_META, true ),
		);

		$categories = self::term_names( $post->ID, self::TAXONOMY );
		if ( $categories ) {
			$doc['search_category'] = $categories;
		}

		if ( self::is_pdf( $post ) ) {
			$doc['url']     = wp_get_attachment_url( $post->ID );
			$doc['content'] = self::pdf_text( $post->ID );
			$summary        = self::clean_text( $post->post_excerpt ? $post->post_excerpt : $post->post_content, 400 );
		} else {
			$doc['url']     = get_permalink( $post );
			$doc['content'] = self::clean_text( $post->post_content );
			$summary        = self::clean_text( $post->post_excerpt, 400 );
		}
		if ( '' !== $summary ) {
			$doc['summary'] = $summary;
		}

		if ( 'post' === $post->post_type ) {
			$news = self::term_names( $post->ID, 'category', array( 'uncategorized' ) );
			if ( $news ) {
				$doc['news_category'] = $news;
			}
		}

		if ( 'public_notification' === $post->post_type ) {
			$doc = self::add_notification_fields( $doc, $post );
		}

		if ( '' === $doc['content'] ) {
			unset( $doc['content'] );
		}

		return apply_filters( 'bccohp_search_document', $doc, $post );
	}

	/** Public Notification ACF fields, stored as plain post meta by ACF. */
	private static function add_notification_fields( array $doc, $post ) {
		$type    = trim( (string) get_post_meta( $post->ID, 'registrant_type', true ) );
		$college = trim( (string) get_post_meta( $post->ID, 'issuing_college', true ) );
		$where   = trim( (string) get_post_meta( $post->ID, 'location', true ) );
		$actions = get_post_meta( $post->ID, 'action_taken', true );
		$actions = array_values( array_filter( array_map( 'trim', is_array( $actions ) ? $actions : array( (string) $actions ) ) ) );
		$when    = (string) get_post_meta( $post->ID, 'date', true ); // ACF date picker stores Ymd.

		if ( $type ) {
			$doc['professional_type'] = $type;
		}
		if ( $college ) {
			$doc['issuing_college'] = $college;
		}
		if ( $actions ) {
			$doc['action_taken'] = $actions;
		}
		if ( $where ) {
			$doc['location'] = $where;
		}
		if ( preg_match( '/^\d{8}$/', $when ) ) {
			$ts = strtotime( $when . ' 12:00:00 UTC' );
			if ( $ts ) {
				$doc['date']       = (int) $ts;
				$doc['date_label'] = wp_date( 'F j, Y', $ts );
			}
		}

		// Make these searchable as words too, e.g. "consent order dentist".
		$extra = implode( ' · ', array_filter( array_merge( array( $type, $college, $where ), $actions ) ) );
		if ( $extra ) {
			$doc['content'] = trim( $extra . "\n" . ( isset( $doc['content'] ) ? $doc['content'] : '' ) );
		}
		return $doc;
	}

	/* ---------------------------------------------------------------------
	 * Live writes (used by sync)
	 * ------------------------------------------------------------------- */

	/** Upsert or delete each post depending on whether it is indexable. */
	public static function sync_ids( array $ids ) {
		$client = BCCOHP_Search_Client::admin();
		$alias  = self::alias();
		$docs   = array();
		$failed = array();

		foreach ( array_unique( array_map( 'intval', $ids ) ) as $id ) {
			if ( self::is_indexable( $id ) ) {
				$doc = self::document( $id );
				if ( $doc ) {
					$docs[] = $doc;
				}
			} else {
				$result = $client->delete_document( $alias, $id );
				if ( is_wp_error( $result ) ) {
					$failed[] = $id;
					bccohp_search_log( 'Delete ' . $id . ': ' . $result->get_error_message() );
				}
			}
		}

		if ( $docs ) {
			$result = $client->import( $alias, $docs );
			if ( is_wp_error( $result ) ) {
				bccohp_search_log( 'Import: ' . $result->get_error_message() );
				$failed = array_merge( $failed, wp_list_pluck( $docs, 'post_id' ) );
			} else {
				foreach ( $result['failed'] as $f ) {
					bccohp_search_log( 'Import ' . $f['id'] . ': ' . $f['error'] );
					$failed[] = (int) $f['id'];
				}
			}
		}
		return $failed;
	}

	/* ---------------------------------------------------------------------
	 * Full rebuild (admin page and WP-CLI share these steps)
	 * ------------------------------------------------------------------- */

	/** Step 1: create a new empty collection. Returns the rebuild state. */
	public static function rebuild_start() {
		$client = BCCOHP_Search_Client::admin();
		$name   = self::alias() . '_' . gmdate( 'Ymd_His' );
		$result = $client->create_collection( self::schema( $name ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$state = array(
			'collection' => $name,
			'ids'        => self::all_ids(),
			'imported'   => 0,
			'skipped'    => 0,
			'failed'     => array(),
			'started'    => time(),
		);
		update_option( self::REBUILD_OPTION, $state, false );
		return $state;
	}

	/** Step 2: index the next batch. Returns the updated state. */
	public static function rebuild_batch( $offset, $size = 50 ) {
		$state = get_option( self::REBUILD_OPTION );
		if ( empty( $state['collection'] ) ) {
			return new WP_Error( 'bccohp_no_rebuild', 'No rebuild is in progress. Start a new rebuild.' );
		}
		$slice = array_slice( $state['ids'], (int) $offset, (int) $size );
		$docs  = array();
		foreach ( $slice as $id ) {
			if ( self::is_indexable( $id ) ) {
				$doc = self::document( $id );
				if ( $doc ) {
					$docs[] = $doc;
					continue;
				}
			}
			$state['skipped']++;
		}
		$result = BCCOHP_Search_Client::admin()->import( $state['collection'], $docs );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$state['imported'] += $result['imported'];
		$state['failed']    = array_merge( $state['failed'], $result['failed'] );
		update_option( self::REBUILD_OPTION, $state, false );
		return $state;
	}

	/** Step 3: add synonyms, point the alias at the new collection, remove the old one. */
	public static function rebuild_finish() {
		$state = get_option( self::REBUILD_OPTION );
		if ( empty( $state['collection'] ) ) {
			return new WP_Error( 'bccohp_no_rebuild', 'No rebuild is in progress.' );
		}
		$client = BCCOHP_Search_Client::admin();
		$alias  = self::alias();

		$tuning = BCCOHP_Search_Tuning::push( $state['collection'] );
		if ( is_wp_error( $tuning ) ) {
			bccohp_search_log( 'Tuning: ' . $tuning->get_error_message() );
		}

		$previous = $client->get_alias( $alias );
		$old      = ( is_array( $previous ) && ! empty( $previous['collection_name'] ) ) ? $previous['collection_name'] : '';

		// A real collection named like the alias (not an alias) would block the alias; refuse rather than delete it.
		if ( ! $old ) {
			$existing = $client->get_collection( $alias );
			if ( is_array( $existing ) && ! empty( $existing['name'] ) ) {
				return new WP_Error( 'bccohp_alias_conflict', sprintf( 'A collection named "%s" already exists. Delete it or set BCCOHP_TS_COLLECTION to another name.', $alias ) );
			}
		}

		$result = $client->upsert_alias( $alias, $state['collection'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( $old && $old !== $state['collection'] ) {
			$client->delete_collection( $old );
		}

		self::ensure_search_key();

		$state['finished'] = time();
		$state['schema']   = self::SCHEMA_VERSION;
		update_option( 'bccohp_search_last_rebuild', $state, false );
		delete_option( self::REBUILD_OPTION );
		delete_option( BCCOHP_Search_Sync::RETRY_OPTION );
		return $state;
	}

	/** Synonyms for terms people use interchangeably. Filterable. */
	public static function synonyms() {
		return apply_filters(
			'bccohp_search_synonyms',
			array(
				'licence'     => array( 'licence', 'license', 'licensing', 'licences', 'licenses' ),
				'anaesthesia' => array( 'anaesthesia', 'anesthesia', 'anaesthetic', 'anesthetic' ),
				'lda'         => array( 'lda', 'cda', 'dental assistant', 'certified dental assistant', 'licensed dental assistant' ),
				'hygienist'   => array( 'dh', 'dental hygienist', 'hygienist', 'rdh' ),
				'denturist'   => array( 'denturist', 'denture', 'dentures' ),
				'technician'  => array( 'dental technician', 'dental technologist', 'rdt' ),
				'complaint'   => array( 'complaint', 'complaints', 'concern', 'report a concern' ),
				'hpoa'        => array( 'hpoa', 'health professions and occupations act' ),
				'qa'          => array( 'qa', 'quality assurance', 'qap', 'quality assurance program' ),
				'register'    => array( 'register', 'registry', 'public register', 'find a professional' ),
				'bylaws'      => array( 'bylaws', 'bylaw', 'by-laws', 'by laws', 'by-law' ),
				'agm'         => array( 'agm', 'annual general meeting', 'annual meeting' ),
				'recordkeeping' => array( 'recordkeeping', 'record keeping', 'record-keeping' ),
				'consultation' => array( 'consultation', 'consultations', 'engagement' ),
				'ipac'        => array( 'ipac', 'infection control', 'infection prevention and control', 'infection prevention' ),
				'ce'          => array( 'continuing education', 'ce credits', 'ce', 'continuing competency' ),
				'radiography' => array( 'radiography', 'radiographs', 'x-ray', 'x-rays', 'xray' ),
			)
		);
	}

	public static function apply_synonyms( $collection ) {
		$client = BCCOHP_Search_Client::admin();
		foreach ( self::synonyms() as $id => $words ) {
			$result = $client->upsert_synonym( $collection, sanitize_key( $id ), array( 'synonyms' => array_values( $words ) ) );
			if ( is_wp_error( $result ) ) {
				bccohp_search_log( 'Synonym ' . $id . ': ' . $result->get_error_message() );
			}
		}
	}

	/**
	 * Make sure a search-only key exists for the browser. Typesense only reveals a key's value
	 * when it is created, so it is stored in an option. Skipped when BCCOHP_TS_SEARCH_KEY is defined.
	 */
	public static function ensure_search_key( $force = false ) {
		if ( defined( 'BCCOHP_TS_SEARCH_KEY' ) ) {
			return BCCOHP_TS_SEARCH_KEY;
		}
		$existing = bccohp_search_stored_key();
		if ( $existing && ! $force ) {
			return $existing;
		}
		$result = BCCOHP_Search_Client::admin()->create_key(
			array(
				'description' => 'Search-only key for ' . home_url(),
				'actions'     => array( 'documents:search' ),
				'collections' => array( '*' ),
			)
		);
		if ( is_wp_error( $result ) || empty( $result['value'] ) ) {
			return is_wp_error( $result ) ? $result : new WP_Error( 'bccohp_key', 'Typesense did not return a key.' );
		}
		update_option(
			'bccohp_search_key',
			array(
				'server' => bccohp_search_server_id(),
				'value'  => $result['value'],
			),
			false
		);
		return $result['value'];
	}
}
