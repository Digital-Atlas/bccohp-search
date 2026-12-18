/* BCCOHP site search: InstantSearch.js + Typesense adapter. */
(function () {
	'use strict';

	var cfg = window.BCCOHP_SEARCH;
	var root = document.getElementById('bccohp-search');
	if (!cfg || !root || !window.instantsearch || !window.TypesenseInstantSearchAdapter) {
		return;
	}

	var C = cfg.collection;
	var MARK_OPEN = '\u0002';
	var MARK_CLOSE = '\u0003';
	var SORTS = { newest: C + '/sort/date:desc', oldest: C + '/sort/date:asc' };

	/* ---------- helpers ---------- */

	function esc(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	// Escape text, then turn Typesense highlight markers into <mark>.
	function marked(s) {
		return esc(s).split(MARK_OPEN).join('<mark>').split(MARK_CLOSE).join('</mark>');
	}

	function safeUrl(u) {
		return /^https?:\/\//i.test(u || '') ? u : '#';
	}

	// Read a highlight from the raw Typesense hit (supports both highlight formats).
	function highlight(hit, field, kind) {
		var raw = hit._rawTypesenseHit || {};
		var h = raw.highlight && raw.highlight[field];
		if (h && !Array.isArray(h)) {
			if (kind === 'snippet' && h.snippet) { return h.snippet; }
			if (h.value) { return h.value; }
			if (h.snippet) { return h.snippet; }
		}
		var list = raw.highlights || [];
		for (var i = 0; i < list.length; i++) {
			if (list[i].field === field) {
				return kind === 'snippet' ? (list[i].snippet || list[i].value) : (list[i].value || list[i].snippet);
			}
		}
		return null;
	}

	function snippetFor(hit) {
		var s = highlight(hit, 'content', 'snippet') || highlight(hit, 'summary', 'snippet');
		if (s) {
			return '… ' + marked(s.trim()) + ' …';
		}
		if (hit.summary) {
			var plain = hit.summary.length > 220 ? hit.summary.slice(0, 220).replace(/\s+\S*$/, '') + ' …' : hit.summary;
			return esc(plain);
		}
		return '';
	}

	function typeClass(hit) {
		return { pdf: 'pdf', post: 'news', page: 'page', public_notification: 'notice' }[hit.post_type] || 'page';
	}

	// The address shown under a result's title, without https:// and the trailing slash.
	function prettyUrl(u) {
		try {
			var x = new URL(u);
			return decodeURIComponent((x.host + x.pathname).replace(/\/$/, ''));
		} catch (e) { return ''; }
	}

	function renderHit(hit) {
		var isPdf = hit.post_type === 'pdf';
		var title = highlight(hit, 'title', 'value');
		var meta = [];
		if (hit.date_label) { meta.push('<span>' + esc(hit.date_label) + '</span>'); }
		if (hit.professional_type) { meta.push('<span>' + esc(hit.professional_type) + '</span>'); }
		if (hit.action_taken && hit.action_taken.length) { meta.push('<span>' + esc(hit.action_taken.join(', ')) + '</span>'); }

		var chips = (hit.search_category || []).map(function (c) {
			return '<li class="bs-chip">' + esc(c) + '</li>';
		}).join('');

		var snippet = snippetFor(hit);

		return '<li class="bs-hit bs-hit--' + typeClass(hit) + '">' +
			'<span class="bs-badge bs-badge--' + typeClass(hit) + '">' + esc(hit.content_type) + '</span>' +
			'<h3 class="bs-hit-title"><a href="' + esc(safeUrl(hit.url)) + '"' + (isPdf ? ' target="_blank" rel="noopener"' : '') + '>' +
				(title ? marked(title) : esc(hit.title)) +
				(isPdf ? '<span class="bs-visually-hidden"> (PDF, opens in a new tab)</span>' : '') +
				'<span class="bs-hit-arrow" aria-hidden="true">→</span>' +
			'</a></h3>' +
			(prettyUrl(hit.url) ? '<p class="bs-hit-url">' + esc(prettyUrl(hit.url)) + '</p>' : '') +
			(snippet ? '<p class="bs-hit-snippet">' + snippet + '</p>' : '') +
			'<div class="bs-hit-foot">' +
				(meta.length ? '<p class="bs-hit-meta">' + meta.join('<span aria-hidden="true"> · </span>') + '</p>' : '') +
				(chips ? '<ul class="bs-chips" aria-label="Topics">' + chips + '</ul>' : '') +
			'</div>' +
		'</li>';
	}

	/* ---------- search client ---------- */

	var adapter = new window.TypesenseInstantSearchAdapter({
		server: {
			apiKey: cfg.key,
			nodes: [{ host: cfg.host, port: Number(cfg.port), protocol: cfg.protocol }],
			cacheSearchResultsForSeconds: 60
		},
		additionalSearchParameters: {
			query_by: 'title,search_category,summary,content',
			query_by_weights: '8,4,2,1',
			sort_by: cfg.sortByPlain || '_text_match:desc,priority:desc,date:desc',
			prioritize_exact_match: true,
			exclude_fields: 'content',
			highlight_fields: 'title,summary,content',
			highlight_full_fields: 'title',
			highlight_affix_num_tokens: 16,
			highlight_start_tag: MARK_OPEN,
			highlight_end_tag: MARK_CLOSE
		}
	});

	var routing = {
		router: window.instantsearch.routers.history({
			cleanUrlOnDispose: false,
			createURL: function (o) {
				var p = new URLSearchParams();
				var r = o.routeState;
				Object.keys(r).forEach(function (k) {
					var v = r[k];
					if (v == null || v === '') { return; }
					(Array.isArray(v) ? v : [v]).forEach(function (x) { p.append(k, x); });
				});
				var qs = p.toString();
				return o.location.pathname + (qs ? '?' + qs : '');
			},
			parseURL: function (o) {
				var p = new URLSearchParams(o.location.search);
				return {
					q: p.get('q') || undefined,
					type: p.getAll('type'),
					topic: p.getAll('topic'),
					profession: p.getAll('profession'),
					sort: p.get('sort') || undefined,
					page: p.get('page') || undefined
				};
			}
		}),
		stateMapping: {
			stateToRoute: function (ui) {
				var s = ui[C] || {};
				var rl = s.refinementList || {};
				var sort;
				if (s.sortBy === SORTS.newest) { sort = 'newest'; }
				if (s.sortBy === SORTS.oldest) { sort = 'oldest'; }
				return {
					q: s.query || undefined,
					type: rl.content_type,
					topic: rl.search_category,
					profession: rl.professional_type,
					sort: sort,
					page: s.page > 1 ? s.page : undefined
				};
			},
			routeToState: function (r) {
				var state = {};
				var rl = {};
				if (r.q) { state.query = r.q; }
				if (r.type && r.type.length) { rl.content_type = r.type; }
				if (r.topic && r.topic.length) { rl.search_category = r.topic; }
				if (r.profession && r.profession.length) { rl.professional_type = r.profession; }
				if (Object.keys(rl).length) { state.refinementList = rl; }
				if (r.sort && SORTS[r.sort]) { state.sortBy = SORTS[r.sort]; }
				if (r.page) { state.page = Number(r.page); }
				var out = {};
				out[C] = state;
				return out;
			}
		}
	};

	// Sort order for a keyword search: cfg.sortBy has {q} where the search words go (see sort_by() in
	// class-indexer.php). Characters with a meaning in Typesense filters are taken out first.
	function cleanWords(q) {
		return String(q || '').replace(/[`()\[\]{}&|!:=<>,\/\\"*]/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 100);
	}

	function sortFor(q) {
		var words = cleanWords(q);
		var tpl = cfg.sortBy || '_text_match:desc,priority:desc,date:desc';
		if (tpl.indexOf('{q}') === -1) { return tpl; }
		return words ? tpl.split('{q}').join(words) : (cfg.sortByPlain || '_text_match:desc');
	}

	// Newest/Oldest with a search term: items whose title, then summary, contains the words come first, each
	// group in date order; then everything else that matches, in date order. So recent pages that only mention
	// the words in passing don't crowd out the ones about them.
	function dateSortFor(q, dir) {
		var words = cleanWords(q);
		if (!words || (cfg.sortBy || '').indexOf('{q}') === -1) { return 'date:' + dir; }
		return '_eval([(title:`' + words + '`):2,(summary:`' + words + '`):1]):desc,date:' + dir;
	}

	// With no search term, "best match" has nothing to rank by, so list newest first instead. With one,
	// "best match" uses the sort order for those words (exact title matches first).
	var baseClient = adapter.searchClient;
	var searchClient = Object.assign({}, baseClient, {
		search: function (requests) {
			return baseClient.search(requests.map(function (r) {
				var q = r.params && r.params.query;
				if (q && (r.indexName === SORTS.newest || r.indexName === SORTS.oldest)) {
					return Object.assign({}, r, { indexName: C + '/sort/' + dateSortFor(q, r.indexName === SORTS.newest ? 'desc' : 'asc') });
				}
				if (r.indexName !== C) { return r; }
				return Object.assign({}, r, { indexName: q ? C + '/sort/' + sortFor(q) : SORTS.newest });
			}));
		}
	});

	var search = window.instantsearch({
		indexName: C,
		searchClient: searchClient,
		routing: routing,
		future: { preserveSharedStateOnUnmount: true }
	});

	var w = window.instantsearch.widgets;
	var conn = window.instantsearch.connectors;
	var debounce;

	// Filter options keep a fixed order: the order each option is first seen in (most results first).
	// Ticking an option, or filtering by another list, updates the counts without moving anything.
	function stableOrder() {
		var rank = {}, next = 0;
		return function (items) {
			items.forEach(function (i) {
				if (!Object.prototype.hasOwnProperty.call(rank, i.value)) { rank[i.value] = next++; }
			});
			return items.slice().sort(function (a, b) { return rank[a.value] - rank[b.value]; });
		};
	}

	function facet(container, attribute, limit, alphabetical) {
		return w.panel({
			hidden: function (o) { return !o.items || o.items.length === 0; }
		})(w.refinementList)({
			container: container,
			attribute: attribute,
			sortBy: alphabetical ? ['name:asc'] : ['count:desc', 'name:asc'],
			transformItems: alphabetical ? undefined : stableOrder(),
			limit: limit || 10,
			showMore: true,
			showMoreLimit: 30,
			cssClasses: { checkbox: 'bs-checkbox' }
		});
	}

	var customStats = conn.connectStats(function (o) {
		var el = o.widgetParams.container;
		var n = o.nbHits.toLocaleString();
		var noun = o.nbHits === 1 ? 'result' : 'results';
		var q = o.query && o.query !== '*' ? o.query : '';
		el.innerHTML = q
			? '<strong>' + n + '</strong> ' + noun + ' for “' + esc(q) + '”'
			: '<strong>' + n + '</strong> ' + (o.nbHits === 1 ? 'item' : 'items') + ', newest first';
	});

	var customHits = conn.connectHits(function (o) {
		var el = o.widgetParams.container;
		if (!o.results) {
			el.innerHTML = '<p class="bs-loading">Searching…</p>';
			return;
		}
		if (!o.items.length) {
			var q = o.results.query && o.results.query !== '*' ? o.results.query : '';
			el.innerHTML = '<div class="bs-empty"><p><strong>No results' + (q ? ' for “' + esc(q) + '”' : '') + '.</strong></p>' +
				'<p>Try fewer or different words, check the spelling, or remove a filter.</p></div>';
			return;
		}
		el.innerHTML = '<ol class="bs-hit-list">' + o.items.map(renderHit).join('') + '</ol>';
	});

	search.addWidgets([
		w.configure({ hitsPerPage: Number(cfg.perPage) || 12 }),
		w.searchBox({
			container: '#bs-searchbox',
			placeholder: cfg.placeholder || 'Search',
			autofocus: false,
			showLoadingIndicator: true,
			queryHook: function (query, run) {
				clearTimeout(debounce);
				debounce = setTimeout(function () { run(query); }, 200);
			}
		}),
		customStats({ container: document.getElementById('bs-stats') }),
		w.sortBy({
			container: '#bs-sort',
			items: [
				{ label: 'Best match', value: C },
				{ label: 'Newest first', value: SORTS.newest },
				{ label: 'Oldest first', value: SORTS.oldest }
			],
			// "Best match" needs a search term; without one, results are newest first.
			// With no search term the default is served newest first, so the default option reads
			// "Newest first" and the separate Newest option is dropped (or vice versa if it was chosen).
			transformItems: function (items) {
				var st = search.helper && search.helper.state;
				var q = st && st.query ? st.query.trim() : '';
				if (q) { return items; }
				var current = st ? st.index : C;
				return items.filter(function (i) {
					return current === SORTS.newest ? i.value !== C : i.value !== SORTS.newest;
				}).map(function (i) {
					return i.value === C ? Object.assign({}, i, { label: 'Newest first' }) : i;
				});
			}
		}),
		facet('#bs-topic', 'search_category', 12, true),
		facet('#bs-type', 'content_type', 6, true),
		w.clearRefinements({
			container: '#bs-clear',
			templates: { resetLabel: function () { return 'Clear all'; } }
		}),
		w.currentRefinements({
			container: '#bs-current',
			transformItems: function (items) {
				var names = { content_type: 'Type', search_category: 'Topic', professional_type: 'Profession' };
				return items.map(function (i) { i.label = names[i.attribute] || i.label; return i; });
			}
		}),
		customHits({ container: document.getElementById('bs-hits') }),
	]);

	// Profession filter: hidden for now (no taxonomy yet). Turn on with the
	// bccohp_search_show_profession_filter filter.
	if (cfg.showProfession) {
		document.getElementById('bs-profession-wrap').hidden = false;
		search.addWidgets([facet('#bs-profession', 'professional_type', 8)]);
	}

	search.addWidgets([
		w.pagination({ container: '#bs-pagination', padding: 2, showFirst: false, showLast: false })
	]);

	search.on('error', function () {
		document.getElementById('bs-hits').innerHTML =
			'<div class="bs-empty" role="alert"><p><strong>Search isn’t available right now.</strong></p><p>Please try again in a few minutes.</p></div>';
	});

	/* ---------- start state: before a search term or filter ---------- */

	var startEl = document.getElementById('bs-start');

	function isRefined(state) {
		var groups = [state.disjunctiveFacetsRefinements, state.facetsRefinements, state.hierarchicalFacetsRefinements];
		return groups.some(function (g) {
			return g && Object.keys(g).some(function (k) { return g[k] && g[k].length; });
		});
	}

	function renderPopular() {
		var list = (cfg.popular || []);
		var wrap = document.getElementById('bs-popular-wrap');
		if (!list.length) { wrap.hidden = true; return; }
		document.getElementById('bs-popular').innerHTML = list.map(function (term) {
			return '<li><button type="button" class="bs-popular-btn" data-term="' + esc(term) + '">' + esc(term) + '</button></li>';
		}).join('');
	}

	startEl.addEventListener('click', function (e) {
		var b = e.target.closest('.bs-popular-btn');
		if (!b) { return; }
		var term = b.getAttribute('data-term');
		search.setUiState(function (ui) {
			var next = Object.assign({}, ui);
			next[C] = Object.assign({}, ui[C], { query: term, page: 1 });
			return next;
		});
		var input = root.querySelector('.ais-SearchBox-input');
		if (input) { input.focus(); }
	});

	renderPopular();

	// Switch between the start screen, browsing (filters, no search term) and searching.
	search.on('render', function () {
		var st = search.helper && search.helper.state;
		if (!st) { return; }
		var hasQuery = !!(st.query && st.query.trim());
		var start = !hasQuery && !isRefined(st);
		root.classList.toggle('is-start', start);
		root.classList.toggle('is-browsing', !hasQuery && !start);
		startEl.hidden = !start;
	});

	// Preview: "Compare with current search" opens the same search in SearchWP / WordPress.
	var compare = document.getElementById('bs-compare');
	if (compare && cfg.compareUrl) {
		search.on('render', function () {
			var st = search.helper && search.helper.state;
			var q = st && st.query ? st.query.trim() : '';
			var u = new URL(cfg.compareUrl, location.href);
			u.searchParams.set('s', q);
			compare.href = u.toString();
			compare.textContent = q ? 'Compare “' + q + '” with current search' : 'Compare with current search';
		});
	}

	// Give generated controls stable ids so the visible labels point at them.
	search.on('render', function () {
		var input = root.querySelector('.ais-SearchBox-input');
		if (input && !input.id) { input.id = 'bs-q'; }
		var select = root.querySelector('.ais-SortBy-select');
		if (select && !select.id) { select.id = 'bs-sort-select'; }
	});

	// Scroll to the top of the results when changing page.
	root.addEventListener('click', function (e) {
		if (e.target.closest('.ais-Pagination-link')) {
			root.scrollIntoView({ behavior: 'smooth', block: 'start' });
		}
	});

	// Filters drawer on small screens.
	var toggle = root.querySelector('.bs-filters-toggle');
	if (toggle) {
		toggle.addEventListener('click', function () {
			var open = toggle.getAttribute('aria-expanded') === 'true';
			toggle.setAttribute('aria-expanded', String(!open));
			root.querySelector('.bs-filters').classList.toggle('is-open', !open);
		});
	}

	search.start();
})();
