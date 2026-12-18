/*
 * BCCOHP search: instant results in two places.
 *
 * 1. A self-contained search panel (full-screen on phones), drawn entirely by this script. It opens from
 *    [bccohp_search_button], any element with data-bccohp-search, any link to "#search"
 *    (or the other anchors in cfg.openLinks), or the "/" key
 *    (Ctrl/Cmd+K too). It doesn't depend on the theme's own search toggle.
 * 2. A dropdown under existing search boxes (name="s" forms and [bccohp_search_box]).
 *
 * Both follow the WAI-ARIA combobox pattern. Without JavaScript, the forms still submit to the search page.
 */
(function () {
	'use strict';

	var cfg = window.BCCOHP_AC;
	if (!cfg || !cfg.key || !window.fetch) { return; }

	var MIN_CHARS = 2;
	var LIMIT = Number(cfg.limit) || 6;
	var POPULAR_LIMIT = Number(cfg.popularLimit) || 5;
	var OPEN = '\u0002', CLOSE = '\u0003';
	var endpoint = cfg.protocol + '://' + cfg.host + ':' + Number(cfg.port) + '/multi_search?x-typesense-api-key=' + encodeURIComponent(cfg.key);
	var uid = 0;

	/* ---------- helpers ---------- */

	function esc(s) {
		return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}
	function marked(s) { return esc(s).split(OPEN).join('<mark>').split(CLOSE).join('</mark>'); }
	function safeUrl(u) { return /^https?:\/\//i.test(u || '') ? u : '#'; }
	function seeAllUrl(q) {
		var u = new URL(cfg.searchUrl, location.href);
		u.searchParams.set(cfg.searchParam || 'q', q);
		return u.toString();
	}
	function highlight(hit, field, kind) {
		var h = hit.highlight && hit.highlight[field];
		if (h && !Array.isArray(h)) {
			if (kind === 'snippet' && h.snippet) { return h.snippet; }
			if (h.value) { return h.value; }
			if (h.snippet) { return h.snippet; }
		}
		var list = hit.highlights || [];
		for (var i = 0; i < list.length; i++) {
			if (list[i].field === field) { return kind === 'snippet' ? (list[i].snippet || list[i].value) : (list[i].value || list[i].snippet); }
		}
		return null;
	}

	var TYPE = { pdf: 'pdf', post: 'news', page: 'page', public_notification: 'notice' };
	var svg = function (paths) {
		return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">' + paths + '</svg>';
	};
	var ICONS = {
		search: svg('<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>'),
		page: svg('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>'),
		news: svg('<path d="M4 5h13v14H6a2 2 0 0 1-2-2z"/><path d="M17 9h3v8a2 2 0 0 1-2 2"/><path d="M8 9h5M8 13h5"/>'),
		pdf: svg('<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M8.5 16v-3h1a1 1 0 0 1 0 2h-1M12.5 13v3h.7a1.3 1.3 0 0 0 1.3-1.3v-.4a1.3 1.3 0 0 0-1.3-1.3zM16.5 16v-3h1.5M16.5 14.5h1.2"/>'),
		notice: svg('<path d="M12 3 4 6v6c0 4.5 3.4 8 8 9 4.6-1 8-4.5 8-9V6z"/><path d="M12 8v4M12 16h.01"/>'),
		close: svg('<path d="M6 6l12 12M18 6 6 18"/>'),
		arrow: svg('<path d="M5 12h14M13 6l6 6-6 6"/>')
	};

	// Sort order for a keyword search: cfg.sortBy has {q} where the search words go (see sort_by() in
	// class-indexer.php). Characters with a meaning in Typesense filters are taken out first.
	function sortFor(q) {
		var words = String(q || '').replace(/[`()\[\]{}&|!:=<>,\/\\"*]/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 100);
		var tpl = cfg.sortBy || '_text_match:desc,priority:desc,date:desc';
		if (tpl.indexOf('{q}') === -1) { return tpl; }
		return words ? tpl.split('{q}').join(words) : (cfg.sortByPlain || '_text_match:desc');
	}

	var cache = {};
	function fetchHits(q) {
		if (cache[q]) { return cache[q]; }
		var body = {
			searches: [{
				collection: cfg.collection,
				q: q,
				query_by: 'title,search_category,summary,content',
				query_by_weights: '8,4,2,1',
				prioritize_exact_match: true,
				sort_by: sortFor(q),
				per_page: LIMIT,
				exclude_fields: 'content',
				highlight_fields: 'title,summary,content',
				highlight_full_fields: 'title',
				highlight_affix_num_tokens: 10,
				highlight_start_tag: OPEN,
				highlight_end_tag: CLOSE
			}]
		};
		cache[q] = fetch(endpoint, { method: 'POST', body: JSON.stringify(body) })
			.then(function (r) { return r.json(); })
			.then(function (r) {
				var res = r && r.results && r.results[0];
				if (!res || res.error) { throw new Error('search failed'); }
				return res;
			});
		cache[q].catch(function () { delete cache[q]; });
		return cache[q];
	}

	/* ---------- rows ---------- */

	function popularTerms() { return (cfg.popular || []).slice(0, POPULAR_LIMIT); }

	// Popular searches that complete what's been typed ("sed" -> "Sedation").
	function completions(q) {
		var lq = q.toLowerCase();
		return (cfg.popular || []).filter(function (t) {
			var lt = t.toLowerCase();
			return lt !== lq && lt.indexOf(lq) !== -1;
		}).slice(0, 2);
	}

	function termRow(term, q) {
		var label = esc(term);
		if (q) {
			var i = term.toLowerCase().indexOf(q.toLowerCase());
			if (i !== -1) { label = esc(term.slice(0, i)) + '<mark>' + esc(term.slice(i, i + q.length)) + '</mark>' + esc(term.slice(i + q.length)); }
		}
		return { href: seeAllUrl(term), html: '<span class="bccohp-ac-icon bccohp-ac-icon--search">' + ICONS.search + '</span><span class="bccohp-ac-text"><span class="bccohp-ac-term">' + label + '</span></span>' };
	}

	function hitRow(hit) {
		var d = hit.document, type = TYPE[d.post_type] || 'page', isPdf = type === 'pdf';
		var title = highlight(hit, 'title', 'value');
		var snip = highlight(hit, 'content', 'snippet') || highlight(hit, 'summary', 'snippet');
		var snippet = snip ? marked(snip.trim()) : (d.summary ? esc(d.summary) : '');
		return {
			href: safeUrl(d.url),
			newTab: isPdf,
			html: '<span class="bccohp-ac-icon bccohp-ac-icon--' + type + '" title="' + esc(d.content_type) + '">' + ICONS[type] + '</span>' +
				'<span class="bccohp-ac-text"><span class="bccohp-ac-title">' + (title ? marked(title) : esc(d.title)) + '</span>' +
				(snippet ? '<span class="bccohp-ac-sep" aria-hidden="true"> — </span><span class="bccohp-ac-snippet">' + snippet + '</span>' : '') +
				'<span class="bccohp-ac-visually-hidden"> (' + esc(d.content_type) + (isPdf ? ', opens in a new tab' : '') + ')</span></span>'
		};
	}

	/* ---------- shared combobox controller ---------- */

	function Combobox(input, list, status) {
		this.input = input; this.list = list; this.status = status;
		this.options = []; this.active = -1; this.timer = null; this.lastQ = null; this.onOpen = null; this.onClose = null;
		var self = this, id = 'bccohp-ac-' + (++uid);
		list.id = list.id || id;
		list.setAttribute('role', 'listbox');
		list.setAttribute('aria-label', 'Search suggestions');
		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-controls', list.id);
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('autocomplete', 'off');

		input.addEventListener('input', function () { self.update(); });
		input.addEventListener('keydown', function (e) { self.keydown(e); });
		list.addEventListener('mousedown', function (e) { if (e.target.closest('[role=option]')) { e.preventDefault(); } });
		list.addEventListener('mousemove', function (e) {
			var o = e.target.closest('[role=option]');
			if (o && self.options.indexOf(o) !== self.active) { self.setActive(self.options.indexOf(o), true); }
		});
	}

	Combobox.prototype.render = function (sections) {
		var html = '', n = 0, listId = this.list.id;
		sections.forEach(function (sec) {
			if (sec.heading) { html += '<div class="bccohp-ac-heading" role="presentation">' + esc(sec.heading) + '</div>'; }
			if (sec.note) { html += '<div class="bccohp-ac-note" role="presentation">' + sec.note + '</div>'; }
			(sec.rows || []).forEach(function (r) {
				html += '<a class="bccohp-ac-row' + (sec.cls ? ' ' + sec.cls : '') + '" role="option" aria-selected="false" id="' + listId + '-' + (n++) + '" href="' + esc(r.href) + '"' +
					(r.newTab ? ' target="_blank" rel="noopener"' : '') + ' tabindex="-1">' + r.html + '</a>';
			});
		});
		this.list.innerHTML = html;
		this.options = Array.prototype.slice.call(this.list.querySelectorAll('[role=option]'));
		this.active = -1;
		this.input.removeAttribute('aria-activedescendant');
		this.show();
	};

	Combobox.prototype.show = function () {
		this.list.hidden = false;
		this.input.setAttribute('aria-expanded', 'true');
		if (this.onOpen) { this.onOpen(); }
	};

	Combobox.prototype.hide = function () {
		this.list.hidden = true;
		this.input.setAttribute('aria-expanded', 'false');
		this.input.removeAttribute('aria-activedescendant');
		this.active = -1;
	};

	Combobox.prototype.setActive = function (i, fromMouse) {
		this.options.forEach(function (o, j) { o.setAttribute('aria-selected', j === i ? 'true' : 'false'); });
		this.active = i;
		if (i >= 0) {
			this.input.setAttribute('aria-activedescendant', this.options[i].id);
			if (!fromMouse) { this.options[i].scrollIntoView({ block: 'nearest' }); }
		} else {
			this.input.removeAttribute('aria-activedescendant');
		}
	};

	Combobox.prototype.showPopular = function () {
		var terms = popularTerms();
		if (!terms.length) { this.hide(); return; }
		this.render([{ heading: 'Popular searches', rows: terms.map(function (t) { return termRow(t); }) }]);
		this.status.textContent = terms.length + ' popular searches. Use the up and down arrows to choose.';
	};

	Combobox.prototype.update = function () {
		var self = this, q = this.input.value.trim();
		clearTimeout(this.timer);
		if (q.length < MIN_CHARS) {
			this.lastQ = null;
			if (!q) { this.showPopular(); } else { this.hide(); }
			return;
		}
		if (q === this.lastQ) { return; }
		this.timer = setTimeout(function () {
			self.lastQ = q;
			fetchHits(q).then(function (res) {
				if (self.input.value.trim() !== q) { return; }
				var hits = res.hits || [];
				var sections = [{ cls: 'bccohp-ac-row--query', rows: [termRow(q)].concat(completions(q).map(function (t) { return termRow(t, q); })) }];
				if (hits.length) {
					sections.push({ heading: res.found > hits.length ? 'Top results' : 'Results', rows: hits.map(hitRow) });
					if (res.found > hits.length) {
						sections.push({ cls: 'bccohp-ac-row--all', rows: [{ href: seeAllUrl(q), html: '<span class="bccohp-ac-text">See all ' + res.found.toLocaleString() + ' results</span><span class="bccohp-ac-icon bccohp-ac-icon--plain">' + ICONS.arrow + '</span>' }] });
					}
				} else {
					sections.push({ note: 'No quick matches. Press Enter to search everything.' });
				}
				self.render(sections);
				self.status.textContent = hits.length ? hits.length + ' results. Use the up and down arrows to choose.' : 'No quick matches.';
			}).catch(function () { /* Search unreachable: Enter still goes to the search page. */ });
		}, 150);
	};

	Combobox.prototype.keydown = function (e) {
		var open = !this.list.hidden && this.options.length;
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			if (!open) { this.lastQ = null; this.update(); return; }
			this.setActive(this.active < this.options.length - 1 ? this.active + 1 : 0);
		} else if (e.key === 'ArrowUp' && open) {
			e.preventDefault();
			this.setActive(this.active > 0 ? this.active - 1 : this.options.length - 1);
		} else if (e.key === 'Enter' && open && this.active >= 0) {
			e.preventDefault();
			this.options[this.active].click();
		} else if (e.key === 'Escape') {
			if (this.onClose) { e.preventDefault(); this.onClose(); }
			else if (!this.list.hidden) { e.preventDefault(); this.hide(); }
		}
	};

	/* ---------- 1. the search panel ---------- */

	var panel = null, opener = null;

	// "Looking for an oral health professional? Search public registry" bar at the bottom of the panel.
	function registryBar() {
		var r = cfg.registry || {};
		if (!r.url) { return ''; }
		return '<p class="bccohp-sp-registry">' + esc(r.text || '') + ' <a href="' + esc(safeUrl(r.url)) + '">' +
			esc(r.label || 'Search public registry') + '<span aria-hidden="true"> →</span></a></p>';
	}

	function buildPanel() {
		var root = document.createElement('div');
		root.className = 'bccohp-sp';
		root.hidden = true;
		root.innerHTML =
			'<div class="bccohp-sp-backdrop" data-close></div>' +
			'<div class="bccohp-sp-dialog" role="dialog" aria-modal="true" aria-label="Search this site">' +
				'<form class="bccohp-sp-bar" role="search" method="get" action="' + esc(cfg.searchUrl) + '">' +
					'<span class="bccohp-sp-glass">' + ICONS.search + '</span>' +
					'<label class="bccohp-ac-visually-hidden" for="bccohp-sp-input">Search this site</label>' +
					'<input id="bccohp-sp-input" class="bccohp-sp-input" type="search" name="' + esc(cfg.searchParam || 'q') + '" placeholder="' + esc(cfg.placeholder || 'Search') + '" enterkeyhint="search">' +
					'<button type="button" class="bccohp-sp-close" data-close aria-label="Close search">' + ICONS.close + '</button>' +
				'</form>' +
				'<div class="bccohp-sp-results"><div class="bccohp-sp-list"></div></div>' +
				registryBar() +
				'<div class="bccohp-ac-visually-hidden" role="status" aria-live="polite"></div>' +
			'</div>';
		document.body.appendChild(root);

		var input = root.querySelector('.bccohp-sp-input');
		var box = new Combobox(input, root.querySelector('.bccohp-sp-list'), root.querySelector('[role=status]'));
		box.onClose = closePanel;

		root.addEventListener('click', function (e) { if (e.target.closest('[data-close]')) { closePanel(); } });
		// Keep keyboard focus inside the panel while it's open.
		root.addEventListener('keydown', function (e) {
			if (e.key !== 'Tab') { return; }
			var f = Array.prototype.slice.call(root.querySelectorAll('input, button, a[href]:not([tabindex="-1"])')).filter(function (el) { return el.offsetParent; });
			if (!f.length) { return; }
			if (e.shiftKey && document.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); }
			else if (!e.shiftKey && document.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
		});
		return { root: root, input: input, box: box };
	}

	function openPanel(from) {
		if (!panel) { panel = buildPanel(); }
		opener = from || document.activeElement;
		panel.root.hidden = false;
		document.documentElement.classList.add('bccohp-sp-open');
		panel.input.value = '';
		panel.box.lastQ = null;
		panel.box.showPopular();
		setTimeout(function () { panel.input.focus(); }, 0);
	}

	function closePanel() {
		if (!panel || panel.root.hidden) { return; }
		panel.root.hidden = true;
		document.documentElement.classList.remove('bccohp-sp-open');
		if (opener && opener.focus) { opener.focus(); }
	}

	// Open from the plugin's button, data-bccohp-search elements, or links to #search (and any other
	// anchors listed in cfg.openLinks, e.g. the header's existing search-drawer link). Runs in the capture
	// phase so the theme's own handler for that link doesn't also fire.
	var OPEN_SELECTOR = ['[data-bccohp-search]', '.bccohp-search-open'].concat(
		(cfg.openLinks || ['#search']).reduce(function (all, h) {
			h = String(h).replace(/"/g, '');
			return all.concat(['a[href="' + h + '"]', 'a[href$="/' + h + '"]']);
		}, [])
	).join(', ');
	document.addEventListener('click', function (e) {
		var t = e.target.closest(OPEN_SELECTOR);
		if (!t || e.target.closest('.bccohp-sp')) { return; }
		e.preventDefault();
		e.stopImmediatePropagation();
		openPanel(t);
	}, true);

	// "/" or Ctrl/Cmd+K opens the panel unless you're typing somewhere.
	document.addEventListener('keydown', function (e) {
		var el = document.activeElement, typing = el && (el.isContentEditable || /^(input|textarea|select)$/i.test(el.tagName));
		if ((e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) || ((e.ctrlKey || e.metaKey) && (e.key === 'k' || e.key === 'K'))) {
			if (!cfg.shortcut) { return; }
			e.preventDefault();
			openPanel(el);
		}
	});

	/* ---------- 2. dropdown under existing search boxes ---------- */

	function enhance(input) {
		if (input.dataset.bccohpAc || input.closest('#bccohp-search') || input.closest('.bccohp-sp')) { return; }
		input.dataset.bccohpAc = '1';
		var wrap = input.parentElement;
		if (getComputedStyle(wrap).position === 'static') { wrap.style.position = 'relative'; }
		var list = document.createElement('div');
		list.className = 'bccohp-ac';
		list.hidden = true;
		wrap.appendChild(list);
		var status = document.createElement('div');
		status.className = 'bccohp-ac-visually-hidden';
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');
		wrap.appendChild(status);
		var box = new Combobox(input, list, status);
		input.addEventListener('focus', function () { if (!input.value.trim()) { box.showPopular(); } else if (box.options.length) { box.show(); } });
		input.addEventListener('blur', function () { setTimeout(function () { box.hide(); }, 150); });
	}

	function scan() {
		document.querySelectorAll('input[name="s"], input.bccohp-search-box-input').forEach(enhance);
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', scan); } else { scan(); }
	if (window.MutationObserver) {
		new MutationObserver(function (muts) {
			for (var i = 0; i < muts.length; i++) { if (muts[i].addedNodes.length) { scan(); break; } }
		}).observe(document.documentElement, { childList: true, subtree: true });
	}

	// Public hooks for themes: window.bccohpSearch.open() / .close()
	window.bccohpSearch = { open: openPanel, close: closePanel };
})();
