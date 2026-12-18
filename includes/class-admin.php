<?php
/**
 * Tools → Site Search page (status and rebuild), plus per-item "Search" settings
 * (exclude, boost) on Pages, Posts, Public Notifications and PDFs.
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'wp_ajax_bccohp_search_rebuild', array( __CLASS__, 'ajax_rebuild' ) );
		add_action( 'wp_ajax_bccohp_search_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_bccohp_search_find_posts', array( __CLASS__, 'ajax_find_posts' ) );
		add_action( 'admin_post_bccohp_search_save_tuning', array( __CLASS__, 'save_tuning' ) );
		add_action( 'admin_post_bccohp_search_import_searchwp', array( __CLASS__, 'import_searchwp' ) );
		add_action( 'admin_post_bccohp_search_set_live', array( __CLASS__, 'set_live' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_boxes' ) );
		add_action( 'save_post', array( __CLASS__, 'save_meta_box' ), 10, 2 );
		add_filter( 'attachment_fields_to_edit', array( __CLASS__, 'attachment_fields' ), 10, 2 );
		add_filter( 'attachment_fields_to_save', array( __CLASS__, 'save_attachment_fields' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( BCCOHP_SEARCH_FILE ), array( __CLASS__, 'action_links' ) );
	}

	public static function menu() {
		add_management_page( 'Site Search', 'Site Search', 'manage_options', 'bccohp-search', array( __CLASS__, 'page' ) );
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=bccohp-search' ) ) . '">Settings</a>' );
		return $links;
	}

	/**
	 * Label => HTML value rows describing the current state.
	 *
	 * @param bool $check_server False skips the calls to Typesense, so the page can draw straight away
	 *                           and fill in the server rows afterwards.
	 */
	public static function status_rows( $check_server = true ) {
		$rows = array();
		if ( ! bccohp_search_is_configured() ) {
			$rows['Configuration'] = '<strong>Missing.</strong> Add BCCOHP_TS_ADMIN_KEY (and host/port if not localhost:8108) to wp-config.php.';
			return $rows;
		}

		$rows['Mode'] = bccohp_search_is_live()
			? '<strong style="color:#1a7f37">Live</strong> — everyone uses the new search; site searches (?s=) go to the search page'
			: '<strong style="color:#996800">Preview</strong> — only logged-in staff see the new search; visitors still use the current site search';

		$server = sprintf( '%s://%s:%d', bccohp_search_config( 'protocol' ), bccohp_search_config( 'host' ), bccohp_search_config( 'port' ) );
		if ( ! $check_server ) {
			$rows['Typesense server'] = esc_html( $server ) . ' — <span class="bccohp-checking">checking…</span>';
			$rows['Index']            = '<span class="bccohp-checking">checking…</span>';
		}
		$client = BCCOHP_Search_Client::admin();
		$health = $check_server ? $client->health() : null;
		$ok     = is_array( $health ) && ! empty( $health['ok'] );
		if ( $check_server ) {
		$rows['Typesense server'] = esc_html( $server ) . ' — ' . ( $ok ? '<span style="color:#1a7f37">connected</span>' : '<span style="color:#b32d2e">not reachable' . ( is_wp_error( $health ) ? ': ' . esc_html( $health->get_error_message() ) : '' ) . '</span>' );

		$alias  = BCCOHP_Search_Indexer::alias();
		$target = $ok ? $client->get_alias( $alias ) : null;
		if ( is_array( $target ) && ! empty( $target['collection_name'] ) ) {
			$info = $client->get_collection( $target['collection_name'] );
			$rows['Index'] = esc_html( $alias ) . ' → ' . esc_html( $target['collection_name'] ) . ( is_array( $info ) ? ' (' . number_format_i18n( (int) $info['num_documents'] ) . ' documents)' : '' );
		} else {
			$rows['Index'] = $ok ? 'Not built yet. Run a rebuild.' : '—';
		}
		}

		$last = get_option( 'bccohp_search_last_rebuild' );
		$rows['Last full rebuild'] = ! empty( $last['finished'] )
			? esc_html( wp_date( 'M j, Y g:i a', $last['finished'] ) ) . sprintf( ' — %d indexed, %d skipped, %d failed', $last['imported'], $last['skipped'], count( $last['failed'] ) )
			: 'Never';

		$retry = (array) get_option( BCCOHP_Search_Sync::RETRY_OPTION, array() );
		$rows['Waiting to retry'] = $retry ? count( $retry ) . ' item(s) — retried every 15 minutes' : 'None';

		if ( $ok && '' === (string) bccohp_search_config( 'search_key' ) && is_array( $target ) && ! empty( $target['collection_name'] ) ) {
			BCCOHP_Search_Indexer::ensure_search_key(); // Index exists on this server but its browser key doesn't yet.
		}
		$rows['Browser search key'] = '' !== (string) bccohp_search_config( 'search_key' ) ? 'Set for this server' : 'Not created yet (created on first rebuild)';
		$rows['Browser connects to'] = esc_html( sprintf( '%s://%s:%d', bccohp_search_config( 'public_protocol' ), bccohp_search_config( 'public_host' ), bccohp_search_config( 'public_port' ) ) );

		$pdftotext = BCCOHP_Search_Indexer::pdftotext_path();
		if ( $pdftotext ) {
			$rows['PDF text for new uploads'] = 'pdftotext at ' . esc_html( $pdftotext );
		} elseif ( BCCOHP_Search_PDF_Text::parser_available() ) {
			$rows['PDF text for new uploads'] = 'Built-in PDF reader (read in the background a few seconds after upload; files over ' . size_format( BCCOHP_Search_PDF_Text::max_bytes() ) . ' are indexed by title only)';
		} else {
			$rows['PDF text for new uploads'] = '<span style="color:#b32d2e">Not available</span> — this server is missing PHP’s mbstring, zlib or iconv extension, so new PDFs are searchable by title only.';
		}

		$page = BCCOHP_Search_Frontend::search_page_id();
		$rows['Search page'] = $page ? '<a href="' . esc_url( get_permalink( $page ) ) . '">' . esc_html( get_the_title( $page ) ) . '</a> — site searches (?s=) are sent here' : 'Not found. Add the [bccohp_search] shortcode to a page.';

		return $rows;
	}

	private static function status_rows_html( $rows ) {
		$html = '';
		foreach ( $rows as $label => $value ) {
			$html .= '<tr><th style="width:200px">' . esc_html( $label ) . '</th><td>' . wp_kses_post( $value ) . '</td></tr>';
		}
		return $html;
	}

	/** Fills in the status table after the page has loaded. */
	public static function ajax_status() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bccohp_search_rebuild', '_wpnonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_send_json_success( array( 'html' => self::status_rows_html( self::status_rows( true ) ) ) );
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$tab  = isset( $_GET['tab'] ) && 'tuning' === $_GET['tab'] ? 'tuning' : 'status'; // phpcs:ignore
		$base = admin_url( 'tools.php?page=bccohp-search' );
		echo '<div class="wrap"><h1>Site Search</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper" style="margin-bottom:16px">';
		printf( '<a href="%s" class="nav-tab%s">Status</a>', esc_url( $base ), 'status' === $tab ? ' nav-tab-active' : '' );
		printf( '<a href="%s" class="nav-tab%s">Synonyms &amp; pinned results</a>', esc_url( add_query_arg( 'tab', 'tuning', $base ) ), 'tuning' === $tab ? ' nav-tab-active' : '' );
		echo '</nav>';
		'tuning' === $tab ? self::tuning_page() : self::status_page();
		echo '</div>';
	}

	private static function notice() {
		$n = get_transient( 'bccohp_search_notice_' . get_current_user_id() );
		if ( ! $n ) {
			return;
		}
		delete_transient( 'bccohp_search_notice_' . get_current_user_id() );
		printf( '<div class="notice notice-%s is-dismissible">%s</div>', esc_attr( $n['type'] ), wp_kses_post( $n['html'] ) );
	}

	private static function set_notice( $type, $html ) {
		set_transient( 'bccohp_search_notice_' . get_current_user_id(), array( 'type' => $type, 'html' => $html ), 120 );
	}

	private static function status_page() {
		$nonce = wp_create_nonce( 'bccohp_search_rebuild' );
		?>
		<div>
			<p>Pages, News posts, Public Notifications and PDFs in the Media Library are indexed in Typesense. Changes sync automatically when content is saved.</p>
			<table class="widefat striped" style="max-width:900px">
				<tbody id="bccohp-status-rows">
				<?php echo self::status_rows_html( self::status_rows( false ) ); // phpcs:ignore -- built from escaped values ?>
				</tbody>
			</table>
			<script>
			( function () {
				var body = new FormData();
				body.append( 'action', 'bccohp_search_status' );
				body.append( '_wpnonce', <?php echo wp_json_encode( $nonce ); ?> );
				function failed( why ) {
					document.querySelectorAll( '#bccohp-status-rows .bccohp-checking' ).forEach( function ( el ) {
						el.style.color = '#b32d2e';
						el.textContent = 'couldn’t check (' + why + ')';
					} );
				}
				fetch( ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } )
					.then( function ( r ) { return r.ok ? r.json() : Promise.reject( 'server error ' + r.status ); } )
					.then( function ( r ) {
						if ( r && r.success ) { document.getElementById( 'bccohp-status-rows' ).innerHTML = r.data.html; } else { failed( 'not allowed' ); }
					} )
					.catch( function ( e ) { failed( typeof e === 'string' ? e : 'the request to this site failed' ); } );
			} )();
			</script>

			<?php if ( bccohp_search_is_configured() ) : ?>
			<h2><?php echo bccohp_search_is_live() ? 'Live' : 'Preview mode'; ?></h2>
			<?php if ( defined( 'BCCOHP_TS_LIVE' ) ) : ?>
				<p>Set by <code>BCCOHP_TS_LIVE</code> in wp-config.php.</p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bccohp_search_set_live">
					<?php wp_nonce_field( 'bccohp_search_set_live' ); ?>
					<?php if ( bccohp_search_is_live() ) : ?>
						<p>Switch back to preview to hand site search back to SearchWP / WordPress. Staff can keep testing at the search page.</p>
						<input type="hidden" name="live" value="0">
						<button type="submit" class="button">Switch back to preview</button>
					<?php else : ?>
						<p>While in preview, staff can test the search page and compare it with the current search. Going live sends every site search to the new search page and adds autocomplete to all search boxes. Deactivate SearchWP and FacetWP afterwards.</p>
						<input type="hidden" name="live" value="1">
						<button type="submit" class="button button-primary">Go live</button>
					<?php endif; ?>
				</form>
			<?php endif; ?>

			<h2>Rebuild the index</h2>
			<p>Builds a fresh copy of the index and switches the site over when it finishes. Search keeps working while it runs.</p>
			<p><button type="button" class="button button-primary" id="bccohp-rebuild">Rebuild index</button></p>
			<div id="bccohp-progress" hidden style="max-width:600px">
				<div style="background:#dcdcde;border-radius:3px;height:10px;overflow:hidden"><div id="bccohp-bar" style="background:#2271b1;height:10px;width:0"></div></div>
				<p id="bccohp-msg" aria-live="polite"></p>
			</div>
			<script>
			(function () {
				var btn = document.getElementById('bccohp-rebuild');
				var box = document.getElementById('bccohp-progress');
				var bar = document.getElementById('bccohp-bar');
				var msg = document.getElementById('bccohp-msg');
				var nonce = <?php echo wp_json_encode( $nonce ); ?>;
				var size = 40;
				function call(step, offset) {
					var body = new URLSearchParams({ action: 'bccohp_search_rebuild', step: step, offset: offset || 0, size: size, _wpnonce: nonce });
					return fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
						.then(function (r) { return r.json(); })
						.then(function (r) { if (!r.success) { throw new Error(r.data && r.data.message ? r.data.message : 'The request failed.'); } return r.data; });
				}
				btn.addEventListener('click', function () {
					btn.disabled = true; box.hidden = false; bar.style.width = '0'; msg.textContent = 'Creating a new index…';
					call('start').then(function (s) {
						var total = s.total, offset = 0;
						function next() {
							if (offset >= total) {
								msg.textContent = 'Switching the site to the new index…';
								return call('finish').then(function (f) {
									bar.style.width = '100%';
									msg.textContent = 'Done. ' + f.imported + ' indexed, ' + f.skipped + ' skipped, ' + f.failed + ' failed. Reloading…';
									setTimeout(function () { location.reload(); }, 1500);
								});
							}
							return call('batch', offset).then(function (b) {
								offset += size;
								bar.style.width = Math.min(100, Math.round(offset / total * 100)) + '%';
								msg.textContent = 'Indexed ' + Math.min(offset, total) + ' of ' + total + ' items…';
								return next();
							});
						}
						return next();
					}).catch(function (e) {
						msg.textContent = 'Rebuild stopped: ' + e.message + ' The site is still using the previous index.';
						btn.disabled = false;
					});
				});
			})();
			</script>
			<?php endif; ?>

			<h2>Controlling results</h2>
			<p>Each Page, Post, Public Notification and PDF has a <strong>Search</strong> box where editors can hide it from search or give it a boost. Search categories come from <em>Search Categories</em> on each item.</p>
		</div>
		<?php
	}

	public static function ajax_rebuild() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bccohp_search_rebuild', '_wpnonce', false ) ) {
			wp_send_json_error( array( 'message' => 'You don’t have permission to rebuild the index.' ), 403 );
		}
		@set_time_limit( 120 ); // phpcs:ignore
		BCCOHP_Search_Sync::pause();
		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';

		if ( 'start' === $step ) {
			$state = BCCOHP_Search_Indexer::rebuild_start();
			is_wp_error( $state ) ? wp_send_json_error( array( 'message' => $state->get_error_message() ) ) : wp_send_json_success( array( 'total' => count( $state['ids'] ), 'collection' => $state['collection'] ) );
		}
		if ( 'batch' === $step ) {
			$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
			$size   = isset( $_POST['size'] ) ? min( 200, max( 1, absint( $_POST['size'] ) ) ) : 40;
			$state  = BCCOHP_Search_Indexer::rebuild_batch( $offset, $size );
			is_wp_error( $state ) ? wp_send_json_error( array( 'message' => $state->get_error_message() ) ) : wp_send_json_success( array( 'imported' => $state['imported'] ) );
		}
		if ( 'finish' === $step ) {
			$state = BCCOHP_Search_Indexer::rebuild_finish();
			is_wp_error( $state ) ? wp_send_json_error( array( 'message' => $state->get_error_message() ) ) : wp_send_json_success(
				array(
					'imported' => $state['imported'],
					'skipped'  => $state['skipped'],
					'failed'   => count( $state['failed'] ),
				)
			);
		}
		wp_send_json_error( array( 'message' => 'Unknown step.' ), 400 );
	}

	/* ---------------- Synonyms & pinned results ---------------- */

	private static function tuning_page() {
		$tuning = BCCOHP_Search_Tuning::get();
		$ids    = array();
		foreach ( $tuning['pins'] as $p ) {
			$ids = array_merge( $ids, $p['pinned'], $p['hidden'] );
		}
		$items = array();
		foreach ( array_unique( $ids ) as $id ) {
			$items[ $id ] = self::item_summary( $id );
		}
		foreach ( $tuning['pins'] as &$p ) {
			$p['status'] = BCCOHP_Search_Tuning::pin_status( $p );
		}
		unset( $p );

		wp_enqueue_script( 'bccohp-search-tuning', BCCOHP_SEARCH_URL . 'assets/tuning.js', array(), BCCOHP_SEARCH_VERSION, true );
		wp_enqueue_style( 'bccohp-search-tuning', BCCOHP_SEARCH_URL . 'assets/tuning.css', array(), BCCOHP_SEARCH_VERSION );
		wp_localize_script(
			'bccohp-search-tuning',
			'BCCOHP_TUNING',
			array(
				'data'    => $tuning,
				'items'   => (object) $items,
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'bccohp_search_find_posts' ),
			)
		);
		$has_swp = is_array( get_option( 'searchwp_cro_settings' ) );
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="bccohp-tuning-form">
			<input type="hidden" name="action" value="bccohp_search_save_tuning">
			<?php wp_nonce_field( 'bccohp_search_save_tuning' ); ?>
			<input type="hidden" name="tuning" id="bccohp-tuning-json" value="">

			<section class="bst-section">
				<h2>Popular searches</h2>
				<p class="bst-intro">Shown as buttons on the search page before someone types, and in the empty header search box. One per line, up to 10. Pick these by hand: the raw search log is mostly spam and bot traffic, so it isn’t safe to show automatically.</p>
				<label class="screen-reader-text" for="bst-popular">Popular searches, one per line</label>
				<textarea id="bst-popular" class="large-text" rows="6"></textarea>
			</section>

			<section class="bst-section">
				<h2>Pinned results</h2>
				<p class="bst-intro">Put specific items at the top when someone searches certain words. Use an end date for anything time-sensitive, such as a Public Notification, so it doesn’t stay pinned forever.</p>
				<div id="bst-pins"></div>
				<p><button type="button" class="button" id="bst-add-pin">Add pinned search</button></p>
			</section>

			<section class="bst-section">
				<h2>Synonyms</h2>
				<p class="bst-intro"><strong>Same meaning</strong>: searching any word finds the others (licence, license). <strong>One-way</strong>: searching the first word also finds the others, but not the reverse (e.g. “teeth cleaning” also finds “dental hygienist”).</p>
				<div id="bst-synonyms"></div>
				<p><button type="button" class="button" id="bst-add-syn">Add synonym group</button></p>
			</section>

			<p class="submit"><button type="submit" class="button button-primary">Save and apply</button> <span class="bst-hint">Changes apply to search immediately. No rebuild needed.</span></p>
		</form>

		<?php if ( $has_swp ) : ?>
		<section class="bst-section">
			<h2>Import from SearchWP</h2>
			<p class="bst-intro">Copies SearchWP’s custom result orders into pinned searches. Searches that pin the same items are combined. Existing pinned searches are kept.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bccohp_search_import_searchwp">
				<?php wp_nonce_field( 'bccohp_search_import_searchwp' ); ?>
				<button type="submit" class="button">Import pinned searches from SearchWP</button>
			</form>
		</section>
		<?php endif; ?>
		<?php
	}

	/** Title, type and status for an item shown in the picker. */
	private static function item_summary( $id ) {
		$post = get_post( $id );
		if ( ! $post ) {
			return array( 'id' => (int) $id, 'title' => '(deleted item #' . (int) $id . ')', 'type' => '', 'ok' => false );
		}
		return array(
			'id'    => (int) $id,
			'title' => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
			'type'  => BCCOHP_Search_Indexer::type_label( $post ),
			'ok'    => BCCOHP_Search_Indexer::is_indexable( $post ),
		);
	}

	public static function ajax_find_posts() {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'bccohp_search_find_posts', 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}
		$q   = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		$out = array();
		$ids = array();
		// A post ID, or a page or PDF address pasted from the site, finds that item directly.
		if ( ctype_digit( $q ) && get_post( (int) $q ) ) {
			$ids[] = (int) $q;
		} elseif ( preg_match( '#^https?://#i', $q ) ) {
			$id = url_to_postid( $q );
			if ( ! $id ) {
				$id = attachment_url_to_postid( $q );
			}
			if ( $id ) {
				$ids[] = (int) $id;
			}
		}
		if ( ! $ids && strlen( $q ) >= 2 ) {
			// Pages, news and notices first, then PDFs, so a page isn't crowded out by PDFs with similar names.
			// suppress_filters keeps other search plugins (SearchWP) out of this lookup.
			$base = array(
				'post_status'      => array( 'publish', 'inherit' ),
				's'                => $q,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
			);
			$ids = array_merge(
				get_posts( $base + array( 'post_type' => BCCOHP_Search_Indexer::post_types(), 'posts_per_page' => 15 ) ),
				get_posts( $base + array( 'post_type' => 'attachment', 'post_mime_type' => 'application/pdf', 'posts_per_page' => 10 ) )
			);
		}
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post || ( 'attachment' === $post->post_type && ! BCCOHP_Search_Indexer::is_pdf( $post ) ) ) {
				continue;
			}
			$out[] = self::item_summary( $id );
		}
		wp_send_json_success( array_values( array_slice( $out, 0, 25 ) ) );
	}

	public static function save_tuning() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You don’t have permission to change search settings.' );
		}
		check_admin_referer( 'bccohp_search_save_tuning' );
		$raw = json_decode( wp_unslash( $_POST['tuning'] ?? '' ), true ); // phpcs:ignore
		if ( ! is_array( $raw ) ) {
			self::set_notice( 'error', '<p>Nothing was saved because the form didn’t send its data. Reload the page and try again.</p>' );
		} else {
			$report = BCCOHP_Search_Tuning::save( $raw );
			if ( is_wp_error( $report ) ) {
				self::set_notice( 'warning', '<p>' . esc_html( $report->get_error_message() ) . '</p>' );
			} else {
				$html = sprintf( '<p>Saved and applied: %d popular search(es), %d synonym group(s) and %d pinned search term(s).</p>', count( BCCOHP_Search_Tuning::popular() ), $report['synonyms'], $report['rules'] );
				foreach ( array_merge( $report['skipped'], $report['errors'] ) as $line ) {
					$html .= '<p>' . esc_html( $line ) . '</p>';
				}
				self::set_notice( $report['errors'] ? 'warning' : 'success', $html );
			}
		}
		wp_safe_redirect( admin_url( 'tools.php?page=bccohp-search&tab=tuning' ) );
		exit;
	}

	public static function set_live() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You don’t have permission to change search settings.' );
		}
		check_admin_referer( 'bccohp_search_set_live' );
		$live = ! empty( $_POST['live'] );
		update_option( 'bccohp_search_live', $live, true );
		self::set_notice( 'success', $live ? '<p>The new search is live for everyone. Remember to deactivate SearchWP and FacetWP.</p>' : '<p>Back in preview. Visitors use the previous site search again.</p>' );
		wp_safe_redirect( admin_url( 'tools.php?page=bccohp-search' ) );
		exit;
	}

	public static function import_searchwp() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You don’t have permission to change search settings.' );
		}
		check_admin_referer( 'bccohp_search_import_searchwp' );
		$r    = BCCOHP_Search_Tuning::import_searchwp();
		$push = BCCOHP_Search_Tuning::push();
		$html = sprintf( '<p>Imported %d pinned search(es) covering %d search term(s) from SearchWP.</p>', $r['added'], $r['terms'] );
		if ( $r['empty'] ) {
			$html .= '<p>These SearchWP searches had nothing pinned and weren’t imported: ' . esc_html( implode( ', ', $r['empty'] ) ) . '.</p>';
		}
		foreach ( array_unique( $r['skipped'] ) as $line ) {
			$html .= '<p>' . esc_html( $line ) . '</p>';
		}
		if ( is_wp_error( $push ) ) {
			$html .= '<p>' . esc_html( $push->get_error_message() ) . '</p>';
		}
		self::set_notice( 'success', $html );
		wp_safe_redirect( admin_url( 'tools.php?page=bccohp-search&tab=tuning' ) );
		exit;
	}

	/* ---------------- Per-item search settings ---------------- */

	public static function meta_boxes() {
		foreach ( BCCOHP_Search_Indexer::post_types() as $type ) {
			add_meta_box( 'bccohp-search', 'Search', array( __CLASS__, 'render_meta_box' ), $type, 'side', 'low' );
		}
	}

	public static function render_meta_box( $post ) {
		wp_nonce_field( 'bccohp_search_meta', 'bccohp_search_meta_nonce' );
		$exclude  = (bool) get_post_meta( $post->ID, BCCOHP_Search_Indexer::EXCLUDE_META, true );
		$priority = (int) get_post_meta( $post->ID, BCCOHP_Search_Indexer::PRIORITY_META, true );
		?>
		<p><label><input type="checkbox" name="bccohp_search_exclude" value="1" <?php checked( $exclude ); ?>> Hide from site search</label></p>
		<p><label for="bccohp_search_priority">Boost</label><br>
		<select name="bccohp_search_priority" id="bccohp_search_priority">
			<?php foreach ( self::priority_choices() as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $priority, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select></p>
		<p class="description">A boost lifts this item above others that match a search equally well.</p>
		<?php
	}

	private static function priority_choices() {
		return array(
			0  => 'Normal',
			10 => 'Higher',
			20 => 'Highest',
			-10 => 'Lower',
		);
	}

	public static function save_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST['bccohp_search_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['bccohp_search_meta_nonce'] ) ), 'bccohp_search_meta' ) ) {
			return;
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		self::store( $post_id, ! empty( $_POST['bccohp_search_exclude'] ), isset( $_POST['bccohp_search_priority'] ) ? (int) $_POST['bccohp_search_priority'] : 0 );
	}

	private static function store( $post_id, $exclude, $priority ) {
		$exclude ? update_post_meta( $post_id, BCCOHP_Search_Indexer::EXCLUDE_META, 1 ) : delete_post_meta( $post_id, BCCOHP_Search_Indexer::EXCLUDE_META );
		$priority = array_key_exists( $priority, self::priority_choices() ) ? $priority : 0;
		$priority ? update_post_meta( $post_id, BCCOHP_Search_Indexer::PRIORITY_META, $priority ) : delete_post_meta( $post_id, BCCOHP_Search_Indexer::PRIORITY_META );
	}

	public static function attachment_fields( $fields, $post ) {
		if ( ! BCCOHP_Search_Indexer::is_pdf( $post ) ) {
			return $fields;
		}
		$exclude  = (bool) get_post_meta( $post->ID, BCCOHP_Search_Indexer::EXCLUDE_META, true );
		$priority = (int) get_post_meta( $post->ID, BCCOHP_Search_Indexer::PRIORITY_META, true );
		$options  = '';
		foreach ( self::priority_choices() as $value => $label ) {
			$options .= sprintf( '<option value="%d"%s>%s</option>', $value, selected( $priority, $value, false ), esc_html( $label ) );
		}
		$fields['bccohp_search_exclude']  = array(
			'label' => 'Site search',
			'input' => 'html',
			'html'  => sprintf( '<label><input type="checkbox" name="attachments[%1$d][bccohp_search_exclude]" value="1" %2$s> Hide from site search</label>', $post->ID, checked( $exclude, true, false ) ),
		);
		$fields['bccohp_search_priority'] = array(
			'label' => 'Search boost',
			'input' => 'html',
			'html'  => sprintf( '<select name="attachments[%d][bccohp_search_priority]">%s</select>', $post->ID, $options ),
		);
		return $fields;
	}

	public static function save_attachment_fields( $post, $attachment ) {
		if ( isset( $attachment['bccohp_search_priority'] ) ) {
			self::store( (int) $post['ID'], ! empty( $attachment['bccohp_search_exclude'] ), (int) $attachment['bccohp_search_priority'] );
		}
		return $post;
	}
}
