<?php
/**
 * Minimal Typesense REST client built on the WordPress HTTP API (no Composer dependency).
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Client {

	/** @var string */
	private $base;

	/** @var string */
	private $key;

	public function __construct( $host, $port, $protocol, $key ) {
		$this->base = sprintf( '%s://%s:%d', $protocol, $host, (int) $port );
		$this->key  = (string) $key;
	}

	/** Client for server-side indexing, using the admin key. */
	public static function admin() {
		return new self(
			bccohp_search_config( 'host' ),
			bccohp_search_config( 'port' ),
			bccohp_search_config( 'protocol' ),
			bccohp_search_config( 'admin_key' )
		);
	}

	/**
	 * Send a request.
	 *
	 * @param string            $method HTTP verb.
	 * @param string            $path   Path beginning with "/".
	 * @param array|string|null $body   Array is sent as JSON, string as-is (JSONL for imports).
	 * @param int               $timeout Seconds.
	 * @return array|string|WP_Error Decoded JSON, raw string, or error.
	 */
	public function request( $method, $path, $body = null, $timeout = 30 ) {
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array( 'X-TYPESENSE-API-KEY' => $this->key ),
		);
		if ( is_array( $body ) ) {
			$args['body']                    = wp_json_encode( $body );
			$args['headers']['Content-Type'] = 'application/json';
		} elseif ( is_string( $body ) ) {
			$args['body']                    = $body;
			$args['headers']['Content-Type'] = 'text/plain';
		}

		$response = wp_remote_request( $this->base . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$data = json_decode( $raw, true );

		if ( $code >= 400 ) {
			$message = ( is_array( $data ) && isset( $data['message'] ) ) ? $data['message'] : 'Typesense returned HTTP ' . $code;
			return new WP_Error( 'typesense_http_' . $code, $message, array( 'status' => $code ) );
		}
		return ( null === $data && '' !== $raw ) ? $raw : $data;
	}

	public function health() {
		return $this->request( 'GET', '/health', null, 5 );
	}

	public function get_collection( $name ) {
		return $this->request( 'GET', '/collections/' . rawurlencode( $name ) );
	}

	public function create_collection( array $schema ) {
		return $this->request( 'POST', '/collections', $schema );
	}

	public function delete_collection( $name ) {
		return $this->request( 'DELETE', '/collections/' . rawurlencode( $name ) );
	}

	public function get_alias( $alias ) {
		return $this->request( 'GET', '/aliases/' . rawurlencode( $alias ) );
	}

	public function upsert_alias( $alias, $collection ) {
		return $this->request( 'PUT', '/aliases/' . rawurlencode( $alias ), array( 'collection_name' => $collection ) );
	}

	/**
	 * Bulk upsert documents.
	 *
	 * @return array{imported:int,failed:array}|WP_Error
	 */
	public function import( $collection, array $documents ) {
		if ( empty( $documents ) ) {
			return array( 'imported' => 0, 'failed' => array() );
		}
		$lines = array();
		foreach ( $documents as $doc ) {
			$lines[] = wp_json_encode( $doc );
		}
		$result = $this->request(
			'POST',
			'/collections/' . rawurlencode( $collection ) . '/documents/import?action=upsert',
			implode( "\n", $lines ),
			120
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		// The response is JSONL: one {"success":true} or error object per line, in input order.
		$rows     = is_array( $result ) ? array( $result ) : array_filter( explode( "\n", (string) $result ) );
		$imported = 0;
		$failed   = array();
		$i        = 0;
		foreach ( $rows as $row ) {
			$line = is_array( $row ) ? $row : json_decode( $row, true );
			if ( ! empty( $line['success'] ) ) {
				$imported++;
			} else {
				$failed[] = array(
					'id'    => isset( $documents[ $i ]['id'] ) ? $documents[ $i ]['id'] : null,
					'error' => isset( $line['error'] ) ? $line['error'] : 'Unknown error',
				);
			}
			$i++;
		}
		return array( 'imported' => $imported, 'failed' => $failed );
	}

	public function delete_document( $collection, $id ) {
		$result = $this->request( 'DELETE', '/collections/' . rawurlencode( $collection ) . '/documents/' . rawurlencode( (string) $id ) );
		// A missing document is already in the state we want.
		if ( is_wp_error( $result ) && 404 === (int) ( $result->get_error_data()['status'] ?? 0 ) ) {
			return true;
		}
		return $result;
	}

	public function create_key( array $body ) {
		return $this->request( 'POST', '/keys', $body );
	}

	/** Server info, e.g. {"state":1,"version":"30.2"}. Needs the admin key. */
	public function debug() {
		return $this->request( 'GET', '/debug', null, 10 );
	}

	/** Major server version (e.g. 30), or 0 if unknown. Cached per request. */
	public function server_major() {
		static $cache = array();
		if ( ! isset( $cache[ $this->base ] ) ) {
			$info                 = $this->debug();
			$cache[ $this->base ] = ( is_array( $info ) && ! empty( $info['version'] ) && preg_match( '/^v?(\d+)/', $info['version'], $m ) ) ? (int) $m[1] : 0;
		}
		return $cache[ $this->base ];
	}

	/** Typesense 30+ keeps synonyms and curation rules in standalone sets linked to collections. */
	public function uses_sets() {
		return $this->server_major() >= 30;
	}

	public function patch_collection( $name, array $body ) {
		return $this->request( 'PATCH', '/collections/' . rawurlencode( $name ), $body );
	}

	public function upsert_synonym_set( $name, array $items ) {
		return $this->request( 'PUT', '/synonym_sets/' . rawurlencode( $name ), array( 'items' => array_values( $items ) ) );
	}

	public function upsert_curation_set( $name, array $items ) {
		return $this->request( 'PUT', '/curation_sets/' . rawurlencode( $name ), array( 'items' => array_values( $items ) ) );
	}

	public function list_synonyms( $collection ) {
		$r = $this->request( 'GET', '/collections/' . rawurlencode( $collection ) . '/synonyms' );
		return is_wp_error( $r ) ? $r : ( isset( $r['synonyms'] ) ? $r['synonyms'] : array() );
	}

	public function delete_synonym( $collection, $id ) {
		return $this->request( 'DELETE', '/collections/' . rawurlencode( $collection ) . '/synonyms/' . rawurlencode( $id ) );
	}

	public function list_overrides( $collection ) {
		$r = $this->request( 'GET', '/collections/' . rawurlencode( $collection ) . '/overrides' );
		return is_wp_error( $r ) ? $r : ( isset( $r['overrides'] ) ? $r['overrides'] : array() );
	}

	public function upsert_override( $collection, $id, array $body ) {
		return $this->request( 'PUT', '/collections/' . rawurlencode( $collection ) . '/overrides/' . rawurlencode( $id ), $body );
	}

	public function delete_override( $collection, $id ) {
		return $this->request( 'DELETE', '/collections/' . rawurlencode( $collection ) . '/overrides/' . rawurlencode( $id ) );
	}

	public function upsert_synonym( $collection, $id, array $body ) {
		return $this->request( 'PUT', '/collections/' . rawurlencode( $collection ) . '/synonyms/' . rawurlencode( $id ), $body );
	}
}
