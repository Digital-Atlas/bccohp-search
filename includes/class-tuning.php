<?php
/**
 * Search tuning managed by staff: synonyms and pinned searches.
 *
 * Stored in one option and pushed to Typesense as collection synonyms and
 * curation rules (overrides). Pushed on save and re-applied after every rebuild,
 * because synonyms and overrides belong to a collection and a rebuild makes a new one.
 *
 * Data shape:
 *   synonyms: [ { id, type: "equal"|"oneway", root, words: [] } ]
 *   pins:     [ { id, terms: [], match: "exact"|"contains", pinned: [ids], hidden: [ids], from: "Y-m-d", to: "Y-m-d", note } ]
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Tuning {

	const OPTION = 'bccohp_search_tuning';

	/** Current tuning; seeded with the default synonyms the first time. */
	public static function get() {
		$t = get_option( self::OPTION, null );
		if ( ! is_array( $t ) ) {
			$t = array(
				'synonyms' => self::default_synonyms(),
				'pins'     => array(),
			);
		}
		return array(
			'synonyms' => isset( $t['synonyms'] ) && is_array( $t['synonyms'] ) ? $t['synonyms'] : array(),
			'pins'     => isset( $t['pins'] ) && is_array( $t['pins'] ) ? $t['pins'] : array(),
			'popular'  => isset( $t['popular'] ) && is_array( $t['popular'] ) ? $t['popular'] : self::default_popular(),
		);
	}

	/**
	 * Starting list of popular searches: real topics from SearchWP's click history.
	 * Chosen by hand because the raw search log is full of spam and bot traffic.
	 */
	private static function default_popular() {
		return apply_filters(
			'bccohp_search_default_popular',
			array( 'Scope of practice', 'Continuing education', 'Quality assurance', 'Record keeping', 'Infection control', 'Sedation', 'Prescribing radiographs', 'Letter of good standing' )
		);
	}

	/** Popular searches shown on the search page and in the empty search box. */
	public static function popular() {
		$t = self::get();
		return $t['popular'];
	}

	private static function default_synonyms() {
		$out = array();
		foreach ( BCCOHP_Search_Indexer::synonyms() as $id => $words ) {
			$out[] = array(
				'id'    => sanitize_key( $id ),
				'type'  => 'equal',
				'root'  => '',
				'words' => array_values( $words ),
			);
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Validation
	 * ------------------------------------------------------------------- */

	private static function clean_words( $words ) {
		if ( is_string( $words ) ) {
			$words = explode( ',', $words );
		}
		$out = array();
		foreach ( (array) $words as $w ) {
			$w = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $w ) ) );
			$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w ) : strtolower( $w );
			if ( '' !== $w && mb_strlen( $w ) <= 80 ) {
				$out[] = $w;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 30 );
	}

	private static function clean_ids( $ids ) {
		$out = array();
		foreach ( (array) $ids as $id ) {
			$id = absint( $id );
			if ( $id && get_post( $id ) ) {
				$out[] = $id;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 10 );
	}

	private static function clean_date( $d ) {
		$d = trim( (string) $d );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $d ) ? $d : '';
	}

	private static function new_id( $prefix ) {
		return $prefix . substr( md5( uniqid( '', true ) ), 0, 8 );
	}

	/**
	 * Validate submitted tuning. Drops incomplete rows.
	 *
	 * @param array $raw
	 * @return array
	 */
	public static function sanitize( $raw ) {
		$clean = array( 'synonyms' => array(), 'pins' => array(), 'popular' => array() );
		$popular = isset( $raw['popular'] ) ? ( is_string( $raw['popular'] ) ? explode( "\n", $raw['popular'] ) : (array) $raw['popular'] ) : array();
		foreach ( $popular as $phrase ) {
			$phrase = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $phrase ) ) );
			if ( '' !== $phrase && mb_strlen( $phrase ) <= 60 && ! in_array( $phrase, $clean['popular'], true ) ) {
				$clean['popular'][] = $phrase;
			}
		}
		$clean['popular'] = array_slice( $clean['popular'], 0, 10 );
		$seen  = array();

		foreach ( (array) ( $raw['synonyms'] ?? array() ) as $row ) {
			$type  = ( isset( $row['type'] ) && 'oneway' === $row['type'] ) ? 'oneway' : 'equal';
			$words = self::clean_words( $row['words'] ?? array() );
			$root  = 'oneway' === $type ? implode( '', self::clean_words( array( $row['root'] ?? '' ) ) ) : '';
			if ( 'equal' === $type && count( $words ) < 2 ) {
				continue;
			}
			if ( 'oneway' === $type && ( '' === $root || ! $words ) ) {
				continue;
			}
			$id = sanitize_key( $row['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = self::new_id( 's' );
			}
			$seen[ $id ]         = true;
			$clean['synonyms'][] = array( 'id' => $id, 'type' => $type, 'root' => $root, 'words' => $words );
		}

		foreach ( (array) ( $raw['pins'] ?? array() ) as $row ) {
			$terms  = self::clean_words( $row['terms'] ?? array() );
			$pinned = self::clean_ids( $row['pinned'] ?? array() );
			$hidden = array_values( array_diff( self::clean_ids( $row['hidden'] ?? array() ), $pinned ) );
			if ( ! $terms || ( ! $pinned && ! $hidden ) ) {
				continue;
			}
			$from = self::clean_date( $row['from'] ?? '' );
			$to   = self::clean_date( $row['to'] ?? '' );
			if ( $from && $to && $to < $from ) {
				list( $from, $to ) = array( $to, $from );
			}
			$id = sanitize_key( $row['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				$id = self::new_id( 'p' );
			}
			$seen[ $id ]     = true;
			$clean['pins'][] = array(
				'id'     => $id,
				'terms'  => $terms,
				'match'  => ( isset( $row['match'] ) && 'contains' === $row['match'] ) ? 'contains' : 'exact',
				'pinned' => $pinned,
				'hidden' => $hidden,
				'from'   => $from,
				'to'     => $to,
				'note'   => sanitize_text_field( $row['note'] ?? '' ),
			);
		}
		return $clean;
	}

	/** Save and push. Returns the push report or WP_Error (the save itself always succeeds). */
	public static function save( array $raw ) {
		update_option( self::OPTION, self::sanitize( $raw ), false );
		return self::push();
	}

	/** "active", "scheduled" or "expired" for a pin, in the site's time zone. */
	public static function pin_status( array $pin ) {
		$today = wp_date( 'Y-m-d' );
		if ( ! empty( $pin['from'] ) && $pin['from'] > $today ) {
			return 'scheduled';
		}
		if ( ! empty( $pin['to'] ) && $pin['to'] < $today ) {
			return 'expired';
		}
		return 'active';
	}

	private static function date_ts( $date, $end ) {
		if ( ! $date ) {
			return null;
		}
		try {
			$dt = new DateTime( $date . ( $end ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );
			return $dt->getTimestamp();
		} catch ( Exception $e ) {
			return null;
		}
	}

	/* ---------------------------------------------------------------------
	 * Push to Typesense
	 * ------------------------------------------------------------------- */

	/**
	 * Make the collection's synonyms and overrides match the saved tuning exactly.
	 *
	 * @param string|null $collection Real collection name; defaults to the alias target.
	 * @return array{synonyms:int,rules:int,skipped:array,errors:array}|WP_Error
	 */
	public static function push( $collection = null ) {
		if ( ! bccohp_search_is_configured() ) {
			return new WP_Error( 'bccohp_not_configured', 'Typesense isn’t configured yet.' );
		}
		$client = BCCOHP_Search_Client::admin();
		if ( ! $collection ) {
			$alias = $client->get_alias( BCCOHP_Search_Indexer::alias() );
			if ( ! is_array( $alias ) || empty( $alias['collection_name'] ) ) {
				return new WP_Error( 'bccohp_no_index', 'Saved. The index hasn’t been built yet, so these settings will be applied on the first rebuild.' );
			}
			$collection = $alias['collection_name'];
		}

		$tuning = self::get();
		$report = array( 'synonyms' => 0, 'rules' => 0, 'skipped' => array(), 'errors' => array() );
		$sets   = $client->uses_sets();

		// Synonym definitions keyed by id.
		$synonyms = array();
		foreach ( $tuning['synonyms'] as $s ) {
			$body = array( 'synonyms' => array_values( $s['words'] ) );
			if ( 'oneway' === $s['type'] ) {
				$body['root'] = $s['root'];
			}
			$synonyms[ 'syn-' . $s['id'] ] = $body;
		}

		// Pinned searches: one curation rule per search term.
		$rules = array();
		foreach ( $tuning['pins'] as $p ) {
			$pinned = array();
			foreach ( $p['pinned'] as $id ) {
				if ( BCCOHP_Search_Indexer::is_indexable( $id ) ) {
					$pinned[] = $id;
				} else {
					$report['skipped'][] = sprintf( '“%s” isn’t in search results (unpublished, private or hidden), so it can’t be pinned.', get_the_title( $id ) );
				}
			}
			if ( ! $pinned && ! $p['hidden'] ) {
				continue;
			}
			$body = array(
				'remove_matched_tokens' => false,
				'stop_processing'       => true,
			);
			if ( $pinned ) {
				$body['includes'] = array();
				foreach ( array_values( $pinned ) as $i => $id ) {
					$body['includes'][] = array( 'id' => (string) $id, 'position' => $i + 1 );
				}
			}
			if ( $p['hidden'] ) {
				$body['excludes'] = array_map(
					function ( $id ) {
						return array( 'id' => (string) $id );
					},
					$p['hidden']
				);
			}
			$from = self::date_ts( $p['from'], false );
			$to   = self::date_ts( $p['to'], true );
			if ( $from ) {
				$body['effective_from_ts'] = $from;
			}
			if ( $to ) {
				$body['effective_to_ts'] = $to;
			}
			foreach ( array_values( $p['terms'] ) as $i => $term ) {
				$rule = array( 'query' => $term, 'match' => $p['match'] );
				if ( $sets ) {
					$rule['synonyms'] = true; // v30+: a pin for "bylaws" also fires for "by-laws".
				}
				$rules[ 'pin-' . $p['id'] . '-' . $i ] = array_merge( $body, array( 'rule' => $rule ) );
			}
		}

		if ( $sets ) {
			self::push_sets( $client, $collection, $synonyms, $rules, $report );
		} else {
			self::push_per_collection( $client, $collection, $synonyms, $rules, $report );
		}
		$report['skipped'] = array_values( array_unique( $report['skipped'] ) );
		return $report;
	}

	/** Set names for Typesense 30+, shared by every collection the alias points at. */
	public static function synonym_set_name() {
		return BCCOHP_Search_Indexer::alias() . '_synonyms';
	}

	public static function curation_set_name() {
		return BCCOHP_Search_Indexer::alias() . '_curation';
	}

	/** Typesense 30+: replace both sets wholesale, then link them to the collection. */
	private static function push_sets( $client, $collection, array $synonyms, array $rules, array &$report ) {
		$items = array();
		foreach ( $synonyms as $id => $body ) {
			$items[] = array_merge( array( 'id' => $id ), $body );
		}
		$r = $client->upsert_synonym_set( self::synonym_set_name(), $items );
		is_wp_error( $r ) ? $report['errors'][] = 'Synonyms: ' . $r->get_error_message() : $report['synonyms'] = count( $items );

		$items = array();
		foreach ( $rules as $id => $body ) {
			$items[] = array_merge( array( 'id' => $id ), $body );
		}
		$r = $client->upsert_curation_set( self::curation_set_name(), $items );
		is_wp_error( $r ) ? $report['errors'][] = 'Pinned results: ' . $r->get_error_message() : $report['rules'] = count( $items );

		$r = $client->patch_collection(
			$collection,
			array(
				'synonym_sets'  => array( self::synonym_set_name() ),
				'curation_sets' => array( self::curation_set_name() ),
			)
		);
		if ( is_wp_error( $r ) ) {
			$report['errors'][] = 'Linking synonyms and pinned results to the index: ' . $r->get_error_message();
		}
	}

	/** Typesense 29 and earlier: synonyms and overrides live on the collection itself. */
	private static function push_per_collection( $client, $collection, array $synonyms, array $rules, array &$report ) {
		$existing = $client->list_synonyms( $collection );
		if ( is_wp_error( $existing ) ) {
			$report['errors'][] = 'Synonyms: ' . $existing->get_error_message();
		} else {
			foreach ( $existing as $e ) {
				if ( ! isset( $synonyms[ $e['id'] ] ) ) {
					$client->delete_synonym( $collection, $e['id'] );
				}
			}
			foreach ( $synonyms as $id => $body ) {
				$r = $client->upsert_synonym( $collection, $id, $body );
				is_wp_error( $r ) ? $report['errors'][] = 'Synonym ' . implode( ', ', $body['synonyms'] ) . ': ' . $r->get_error_message() : $report['synonyms']++;
			}
		}

		$existing = $client->list_overrides( $collection );
		if ( is_wp_error( $existing ) ) {
			$report['errors'][] = 'Pinned results: ' . $existing->get_error_message();
			return;
		}
		foreach ( $existing as $e ) {
			if ( ! isset( $rules[ $e['id'] ] ) ) {
				$client->delete_override( $collection, $e['id'] );
			}
		}
		foreach ( $rules as $id => $body ) {
			$r = $client->upsert_override( $collection, $id, $body );
			is_wp_error( $r ) ? $report['errors'][] = 'Pinned search “' . $body['rule']['query'] . '”: ' . $r->get_error_message() : $report['rules']++;
		}
	}

	/* ---------------------------------------------------------------------
	 * Import from SearchWP Custom Results Order
	 * ------------------------------------------------------------------- */

	/**
	 * Turn SearchWP's custom result orders into pinned searches. Searches that pin the same items
	 * become one pinned search with several terms. Searches with nothing pinned are reported, not imported.
	 *
	 * @return array{added:int,terms:int,empty:array,skipped:array}
	 */
	public static function import_searchwp() {
		global $wpdb;
		$settings = get_option( 'searchwp_cro_settings' );
		$report   = array( 'added' => 0, 'terms' => 0, 'empty' => array(), 'skipped' => array() );
		if ( ! is_array( $settings ) ) {
			return $report;
		}

		$groups = array();
		foreach ( $settings as $key => $row ) {
			if ( empty( $row['query'] ) ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", $key ) );
			usort(
				$rows,
				function ( $a, $b ) {
					return (int) $b->meta_value - (int) $a->meta_value; // Higher number ranked first in SearchWP.
				}
			);
			$ids = array();
			foreach ( $rows as $r ) {
				if ( BCCOHP_Search_Indexer::is_indexable( (int) $r->post_id ) ) {
					$ids[] = (int) $r->post_id;
				} else {
					$report['skipped'][] = sprintf( '“%s” (pinned for “%s”) isn’t public, so it was left out.', get_the_title( (int) $r->post_id ), $row['query'] );
				}
			}
			if ( ! $ids ) {
				$report['empty'][] = $row['query'];
				continue;
			}
			$match = empty( $row['exact'] ) ? 'contains' : 'exact';
			$gkey  = $match . ':' . implode( ',', $ids );
			if ( ! isset( $groups[ $gkey ] ) ) {
				$groups[ $gkey ] = array( 'terms' => array(), 'match' => $match, 'pinned' => $ids );
			}
			$groups[ $gkey ]['terms'][] = $row['query'];
		}

		$tuning = self::get();
		$have   = array();
		foreach ( $tuning['pins'] as $p ) {
			foreach ( $p['terms'] as $t ) {
				$have[ $t ] = true;
			}
		}
		foreach ( $groups as $g ) {
			$terms = array_values( array_filter( self::clean_words( $g['terms'] ), function ( $t ) use ( $have ) { return ! isset( $have[ $t ] ); } ) );
			if ( ! $terms ) {
				continue;
			}
			$tuning['pins'][] = array(
				'id'     => self::new_id( 'p' ),
				'terms'  => $terms,
				'match'  => $g['match'],
				'pinned' => $g['pinned'],
				'hidden' => array(),
				'from'   => '',
				'to'     => '',
				'note'   => 'Imported from SearchWP',
			);
			$report['added']++;
			$report['terms'] += count( $terms );
		}
		update_option( self::OPTION, self::sanitize( $tuning ), false );
		return $report;
	}
}
