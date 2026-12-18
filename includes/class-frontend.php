<?php
/**
 * The search page: [bccohp_search] shortcode, its assets, and sending WordPress's own
 * ?s= searches (e.g. the header search box) to that page.
 */

defined( 'ABSPATH' ) || exit;

class BCCOHP_Search_Frontend {

	const SHORTCODE = 'bccohp_search';
	const PAGE_SLUG = 'search';

	public static function init() {
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'bccohp_search_box', array( __CLASS__, 'search_box' ) );
		add_shortcode( 'bccohp_search_button', array( __CLASS__, 'search_button' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'register_assets' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_autocomplete' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'noindex_preview_page' ) );
		add_filter( 'body_class', array( __CLASS__, 'body_class' ) );
		add_filter( 'hello_elementor_page_title', array( __CLASS__, 'hide_theme_title' ) );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_core_search' ), 1 );
	}

	/** Create the search page on activation if there isn't one. */
	public static function activate() {
		if ( self::search_page_id() ) {
			return;
		}
		wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Search',
				'post_name'    => self::PAGE_SLUG,
				'post_content' => '<!-- wp:shortcode -->[' . self::SHORTCODE . ']<!-- /wp:shortcode -->',
			)
		);
	}

	/** ID of the page holding the shortcode (filterable), or 0. */
	public static function search_page_id() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}
		$id = (int) apply_filters( 'bccohp_search_page_id', 0 );
		if ( ! $id ) {
			$page = get_page_by_path( self::PAGE_SLUG );
			if ( $page && 'publish' === $page->post_status ) {
				$id = (int) $page->ID;
			}
		}
		if ( ! $id ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND post_content LIKE %s LIMIT 1", '%[' . $wpdb->esc_like( self::SHORTCODE ) . ']%' ) );
		}
		$cached = $id;
		return $id;
	}

	/** Keep the search page out of search engines while it's in preview. */
	public static function noindex_preview_page( $robots ) {
		if ( ! bccohp_search_is_live() && is_page() && (int) get_queried_object_id() === self::search_page_id() ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}

	/** Send /?s=term to /site-search/?q=term once search is ready. */
	public static function redirect_core_search() {
		if ( is_admin() || ! is_search() || ! apply_filters( 'bccohp_search_redirect_core_search', true ) ) {
			return;
		}
		if ( ! bccohp_search_is_live() ) {
			return; // Preview: SearchWP / WordPress keep handling ?s= searches.
		}
		if ( '' === (string) bccohp_search_config( 'search_key' ) ) {
			return; // Not set up yet: leave WordPress search alone.
		}
		$page = self::search_page_id();
		if ( ! $page ) {
			return;
		}
		$url = get_permalink( $page );
		$q   = get_search_query( false );
		wp_safe_redirect( $q ? add_query_arg( 'q', rawurlencode( $q ), $url ) : $url, 302 );
		exit;
	}

	public static function register_assets() {
		$url = BCCOHP_SEARCH_URL . 'assets/';
		$ver = BCCOHP_SEARCH_VERSION;
		wp_register_script( 'bccohp-instantsearch', $url . 'vendor/instantsearch.production.min.js', array(), '4.75.0', true );
		wp_register_script( 'bccohp-typesense-adapter', $url . 'vendor/typesense-instantsearch-adapter.min.js', array(), '2.9.0', true );
		wp_register_script( 'bccohp-search', $url . 'search.js', array( 'bccohp-instantsearch', 'bccohp-typesense-adapter' ), $ver, true );
		wp_register_style( 'bccohp-search', $url . 'search.css', array(), $ver );
		wp_register_script( 'bccohp-autocomplete', $url . 'autocomplete.js', array(), $ver, true );
		wp_register_style( 'bccohp-autocomplete', $url . 'autocomplete.css', array(), $ver );
	}

	/** True on the page that holds the [bccohp_search] shortcode. */
	public static function is_search_page() {
		return is_page() && (int) get_queried_object_id() === self::search_page_id();
	}

	/** Lets the stylesheet line the search page up with the site's Elementor pages. */
	public static function body_class( $classes ) {
		if ( self::is_search_page() ) {
			$classes[] = 'bccohp-search-page';
		}
		return $classes;
	}

	/** The search page prints its own heading (styled like other pages), so hide the theme's. */
	public static function hide_theme_title( $show ) {
		return self::is_search_page() && bccohp_search_visible() ? false : $show;
	}

	/** Browser-side connection settings shared by the search page and autocomplete. */
	public static function client_config() {
		$page = self::search_page_id();
		return array(
			'host'       => (string) bccohp_search_config( 'public_host' ),
			'port'       => (int) bccohp_search_config( 'public_port' ),
			'protocol'   => (string) bccohp_search_config( 'public_protocol' ),
			'key'        => (string) bccohp_search_config( 'search_key' ),
			'collection' => BCCOHP_Search_Indexer::alias(),
			'searchUrl'  => $page ? get_permalink( $page ) : home_url( '/' ),
			'searchParam' => $page ? 'q' : 's',
			'popular'    => BCCOHP_Search_Tuning::popular(),
			'sortBy'     => BCCOHP_Search_Indexer::sort_by(),
			'sortByPlain' => BCCOHP_Search_Indexer::sort_by_plain(),
			'registry'   => self::registry(),
		);
	}

	/**
	 * The "Looking for an oral health professional? Search public registry" pointer, shown under the search
	 * page's search box and at the bottom of the search panel. Filter bccohp_search_registry; an empty url
	 * hides it.
	 */
	public static function registry() {
		return (array) apply_filters(
			'bccohp_search_registry',
			array(
				'url'   => 'https://apps.oralhealthbc.ca/apps/public-register/',
				'text'  => 'Looking for an oral health professional?',
				'label' => 'Search public registry',
			)
		);
	}

	/**
	 * Autocomplete on every search box on the site (WordPress/SearchWP forms with name="s",
	 * and [bccohp_search_box]). Without JavaScript the forms still submit normally.
	 */
	public static function enqueue_autocomplete() {
		if ( ! apply_filters( 'bccohp_search_autocomplete', true ) || '' === (string) bccohp_search_config( 'search_key' ) ) {
			return;
		}
		if ( ! bccohp_search_visible() ) {
			return; // Preview: only staff see autocomplete.
		}
		wp_enqueue_style( 'bccohp-autocomplete' );
		wp_enqueue_script( 'bccohp-autocomplete' );
		wp_localize_script( 'bccohp-autocomplete', 'BCCOHP_AC', array_merge(
				self::client_config(),
				array(
					'limit'        => 6,
					'popularLimit' => 5,
					'placeholder'  => 'Search the site, PDFs and notices',
					'shortcut'     => (bool) apply_filters( 'bccohp_search_shortcut', true ),
					// Links that open the search panel for people who see the new search. The header's
					// existing drawer link (#toggle-my-content) is included so visitors keep the old drawer.
					'openLinks'    => array_values( (array) apply_filters( 'bccohp_search_open_links', array( '#search', '#toggle-my-content' ) ) ),
				)
			)
		);
	}

	/** [bccohp_search_box placeholder="…"]: a plain search form for headers/menus that submits to the search page. */
	public static function search_box( $atts ) {
		$atts = shortcode_atts( array( 'placeholder' => 'Search' ), $atts, 'bccohp_search_box' );
		$page = self::search_page_id();
		$new  = $page && bccohp_search_visible(); // Visitors in Preview get the current WordPress/SearchWP search.
		$id   = 'bccohp-box-' . wp_rand( 1000, 99999 );
		ob_start();
		?>
		<form class="bccohp-search-box" role="search" method="get" action="<?php echo esc_url( $new ? get_permalink( $page ) : home_url( '/' ) ); ?>">
			<label class="bccohp-ac-visually-hidden" for="<?php echo esc_attr( $id ); ?>">Search this site</label>
			<input type="search" id="<?php echo esc_attr( $id ); ?>" name="<?php echo $new ? 'q' : 's'; ?>" class="bccohp-search-box-input" placeholder="<?php echo esc_attr( $atts['placeholder'] ); ?>" autocomplete="off">
			<button type="submit" class="bccohp-search-box-submit"><span class="bccohp-ac-visually-hidden">Search</span><svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M10 2a8 8 0 1 0 4.9 14.3l5.4 5.4 1.4-1.4-5.4-5.4A8 8 0 0 0 10 2Zm0 2a6 6 0 1 1 0 12 6 6 0 0 1 0-12Z"/></svg></button>
		</form>
		<?php
		return ob_get_clean();
	}

	/**
	 * [bccohp_search_button label="Search"]: opens the plugin's own search panel. Any link to "#search",
	 * or any element with data-bccohp-search or class "bccohp-search-open", opens it too.
	 * Without JavaScript (or for visitors during Preview) it's a plain link to the search page.
	 */
	public static function search_button( $atts ) {
		$atts = shortcode_atts( array( 'label' => 'Search', 'icon_only' => '' ), $atts, 'bccohp_search_button' );
		$page = self::search_page_id();
		$href = $page ? get_permalink( $page ) : home_url( '/?s=' );
		$live = bccohp_search_visible() && '' !== (string) bccohp_search_config( 'search_key' );
		$icon = '<svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
		$text = '' !== $atts['icon_only'] ? '<span class="bccohp-ac-visually-hidden">' . esc_html( $atts['label'] ) . '</span>' : '<span class="bccohp-search-button-label">' . esc_html( $atts['label'] ) . '</span>';
		return sprintf(
			'<a class="bccohp-search-button" href="%s"%s>%s%s</a>',
			esc_url( $href ),
			$live ? ' data-bccohp-search aria-haspopup="dialog"' : '',
			$icon,
			$text
		);
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'per_page' => 12,
				'placeholder' => 'Search the site, PDFs and notices',
				'intro'       => 'Type a keyword in the search box above to see results from across the site, including pages, news, PDFs and public notifications.',
				'title'       => null, // Defaults to the page's title; title="" hides the heading.
				// Pointer under the search box to the separate Public Registry; registry_url="" hides it.
				// Defaults come from registry() (filter bccohp_search_registry).
				'registry_url'   => null,
				'registry_text'  => null,
				'registry_label' => null,
			),
			$atts,
			self::SHORTCODE
		);

		$key = (string) bccohp_search_config( 'search_key' );
		if ( '' === $key ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p><strong>Site search isn’t set up yet.</strong> Go to <a href="' . esc_url( admin_url( 'tools.php?page=bccohp-search' ) ) . '">Tools → Site Search</a> and run a rebuild.</p>';
			}
			return '';
		}

		if ( ! bccohp_search_visible() ) {
			// Preview: visitors who find this page get the normal WordPress search form.
			return get_search_form( array( 'echo' => false ) );
		}

		wp_enqueue_style( 'bccohp-search' );
		wp_enqueue_script( 'bccohp-search' );
		wp_localize_script(
			'bccohp-search',
			'BCCOHP_SEARCH',
			array_merge(
				self::client_config(),
				array(
					'perPage'        => max( 1, (int) $atts['per_page'] ),
					'placeholder'    => (string) $atts['placeholder'],
					// Profession filter is built but hidden until there's a taxonomy for it.
					'showProfession' => (bool) apply_filters( 'bccohp_search_show_profession_filter', false ),
					'preview'        => ! bccohp_search_is_live(),
					'compareUrl'     => home_url( '/' ),
				)
			)
		);

		ob_start();
		?>
		<?php
		$heading = null === $atts['title'] ? get_the_title() : (string) $atts['title'];
		?>
		<div class="bccohp-search" id="bccohp-search">
			<?php if ( '' !== trim( $heading ) ) : ?>
			<h1 class="bs-page-title"><?php echo esc_html( $heading ); ?></h1>
			<?php endif; ?>
			<?php if ( ! bccohp_search_is_live() ) : ?>
			<div class="bs-preview" role="note">
				<strong>Preview.</strong> Only logged-in staff can see this search; visitors still use the current site search.
				<a id="bs-compare" href="<?php echo esc_url( home_url( '/?s=' ) ); ?>" target="_blank" rel="noopener">Compare with current search</a>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					· <a href="<?php echo esc_url( admin_url( 'tools.php?page=bccohp-search' ) ); ?>">Go live in Tools → Site Search</a>
				<?php endif; ?>
			</div>
			<?php endif; ?>
			<?php
			$reg = self::registry();
			foreach ( array( 'url', 'text', 'label' ) as $k ) {
				if ( null !== $atts[ 'registry_' . $k ] ) {
					$reg[ $k ] = (string) $atts[ 'registry_' . $k ];
				}
			}
			?>
			<div class="bs-searchbar" role="search">
				<label class="bs-visually-hidden" for="bs-q">Search</label>
				<div id="bs-searchbox"></div>
			</div>
			<?php if ( '' !== trim( (string) ( $reg['url'] ?? '' ) ) ) : ?>
			<p class="bs-also">
				<?php echo esc_html( $reg['text'] ?? '' ); ?>
				<a href="<?php echo esc_url( $reg['url'] ); ?>"><?php echo esc_html( $reg['label'] ?? 'Search public registry' ); ?></a>
			</p>
			<?php endif; ?>
			<div class="bs-layout">
				<aside class="bs-filters" aria-label="Filter results">
					<button type="button" class="bs-filters-toggle" aria-expanded="false" aria-controls="bs-filter-panel">Filters</button>
					<div class="bs-filter-panel" id="bs-filter-panel">
						<div class="bs-filter-head">
							<h2 class="bs-filter-heading">Filter options</h2>
							<div id="bs-clear"></div>
						</div>
						<div class="bs-filter-body">
						<section class="bs-facet">
							<h2 class="bs-facet-title" id="bs-topic-title">Topic</h2>
							<div id="bs-topic" aria-labelledby="bs-topic-title"></div>
						</section>
						<section class="bs-facet">
							<h2 class="bs-facet-title" id="bs-type-title">Type</h2>
							<div id="bs-type" aria-labelledby="bs-type-title"></div>
						</section>
						<section class="bs-facet" id="bs-profession-wrap" hidden>
							<h2 class="bs-facet-title" id="bs-profession-title">Profession</h2>
							<div id="bs-profession" aria-labelledby="bs-profession-title"></div>
						</section>
						</div>
					</div>
				</aside>
				<div class="bs-results">
					<div class="bs-start" id="bs-start" hidden>
						<?php if ( '' !== trim( (string) $atts['intro'] ) ) : ?>
						<p class="bs-start-intro"><?php echo esc_html( $atts['intro'] ); ?></p>
						<?php endif; ?>
						<section class="bs-start-block" id="bs-popular-wrap">
							<h2 class="bs-start-title">Popular searches</h2>
							<ul class="bs-popular" id="bs-popular"></ul>
						</section>
					</div>
					<div class="bs-toolbar">
						<div id="bs-stats" aria-live="polite"></div>
						<div class="bs-sort"><label for="bs-sort-select">Sort</label><div id="bs-sort"></div></div>
					</div>
					<div id="bs-current"></div>
					<div id="bs-hits"></div>
					<nav id="bs-pagination" aria-label="Search results pages"></nav>
				</div>
			</div>
			<noscript><p>Search needs JavaScript. You can still <a href="<?php echo esc_url( home_url( '/' ) ); ?>">browse the site</a>.</p></noscript>
		</div>
		<?php
		return ob_get_clean();
	}
}
