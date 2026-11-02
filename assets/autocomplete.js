/*
 * BCCOHP search autocomplete: instant results under any site search box.
 * Follows the WAI-ARIA combobox pattern. Without JavaScript the form submits as normal.
 */
(function () {
	'use strict';

	var cfg = window.BCCOHP_AC;
	if (!cfg || !cfg.key || !window.fetch) { return; }

	var MIN_CHARS = 2;
	var OPEN = '\u0002', CLOSE = '\u0003';
	var endpoint = cfg.protocol + '://' + cfg.host + ':' + cfg.port + '/multi_search?x-typesense-api-key=' + encodeURIComponent(cfg.key);
	var count = 0;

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
	function titleHighlight(hit) {
		var h = hit.highlight && hit.highlight.title;
		if (h && (h.value || h.snippet)) { return h.value || h.snippet; }
		var list = hit.highlights || [];
		for (var i = 0; i < list.length; i++) { if (list[i].field === 'title') { return list[i].value || list[i].snippet; } }
		return null;
	}
	var TYPE_CLASS = { pdf: 'pdf', post: 'news', page: 'page', public_notification: 'notice' };

	function enhance(input) {
		if (input.dataset.bccohpAc || input.closest('#bccohp-search')) { return; }
		input.dataset.bccohpAc = '1';
		var n = ++count;
		var listId = 'bccohp-ac-list-' + n;
		var statusId = 'bccohp-ac-status-' + n;

		var wrap = input.parentElement;
		if (getComputedStyle(wrap).position === 'static') { wrap.style.position = 'relative'; }

		var list = document.createElement('div');
		list.className = 'bccohp-ac';
		list.id = listId;
		list.setAttribute('role', 'listbox');
		list.setAttribute('aria-label', 'Search suggestions');
		list.hidden = true;
		wrap.appendChild(list);

		var status = document.createElement('div');
		status.id = statusId;
		status.className = 'bccohp-ac-visually-hidden';
		status.setAttribute('role', 'status');
		status.setAttribute('aria-live', 'polite');
		wrap.appendChild(status);

		input.setAttribute('role', 'combobox');
		input.setAttribute('aria-autocomplete', 'list');
		input.setAttribute('aria-expanded', 'false');
		input.setAttribute('aria-controls', listId);
		input.setAttribute('autocomplete', 'off');

		var options = [], active = -1, timer, ctrl, lastQ = '';

		function close() {
			list.hidden = true;
			input.setAttribute('aria-expanded', 'false');
			input.removeAttribute('aria-activedescendant');
			active = -1;
		}

		function setActive(i) {
			options.forEach(function (o, j) { o.setAttribute('aria-selected', j === i ? 'true' : 'false'); });
			active = i;
			if (i >= 0) {
				input.setAttribute('aria-activedescendant', options[i].id);
				options[i].scrollIntoView({ block: 'nearest' });
			} else {
				input.removeAttribute('aria-activedescendant');
			}
		}

		function render(q, hits, found) {
			var html = hits.map(function (h, i) {
				var d = h.document;
				var t = titleHighlight(h);
				var isPdf = d.post_type === 'pdf';
				return '<a class="bccohp-ac-option" role="option" id="' + listId + '-' + i + '" aria-selected="false" href="' + esc(safeUrl(d.url)) + '"' + (isPdf ? ' target="_blank" rel="noopener"' : '') + '>' +
					'<span class="bccohp-ac-type bccohp-ac-type--' + (TYPE_CLASS[d.post_type] || 'page') + '">' + esc(d.content_type) + '</span>' +
					'<span class="bccohp-ac-title">' + (t ? marked(t) : esc(d.title)) + (isPdf ? '<span class="bccohp-ac-visually-hidden"> (PDF, opens in a new tab)</span>' : '') + '</span>' +
				'</a>';
			}).join('');
			if (!hits.length) {
				html = '<div class="bccohp-ac-empty">No quick matches. Press Enter to search everything.</div>';
			}
			html += '<a class="bccohp-ac-option bccohp-ac-all" role="option" id="' + listId + '-all" aria-selected="false" href="' + esc(seeAllUrl(q)) + '">' +
				(found > hits.length ? 'See all ' + found.toLocaleString() + ' results' : 'See all results') + ' for “' + esc(q) + '” →</a>';
			list.innerHTML = html;
			options = Array.prototype.slice.call(list.querySelectorAll('[role=option]'));
			active = -1;
			list.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			status.textContent = hits.length ? hits.length + ' suggestions. Use the up and down arrows to choose.' : 'No quick matches.';
		}

		// Empty box: offer the popular searches chosen by staff.
		function renderPopular() {
			var terms = cfg.popular || [];
			if (!terms.length) { return; }
			list.innerHTML = '<div class="bccohp-ac-heading" role="presentation">Popular searches</div>' + terms.map(function (t, i) {
				return '<a class="bccohp-ac-option bccohp-ac-popular" role="option" id="' + listId + '-p' + i + '" aria-selected="false" href="' + esc(seeAllUrl(t)) + '">' + esc(t) + '</a>';
			}).join('');
			options = Array.prototype.slice.call(list.querySelectorAll('[role=option]'));
			active = -1;
			list.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			status.textContent = terms.length + ' popular searches. Use the up and down arrows to choose.';
		}

		function query(q) {
			if (ctrl) { ctrl.abort(); }
			ctrl = new AbortController();
			var body = {
				searches: [{
					collection: cfg.collection,
					q: q,
					query_by: 'title,search_category,summary,content',
					query_by_weights: '8,4,2,1',
					prioritize_exact_match: true,
					sort_by: '_text_match:desc,priority:desc,date:desc',
					per_page: cfg.limit || 6,
					include_fields: 'title,url,post_type,content_type',
					highlight_fields: 'title',
					highlight_full_fields: 'title',
					highlight_start_tag: OPEN,
					highlight_end_tag: CLOSE
				}]
			};
			fetch(endpoint, { method: 'POST', body: JSON.stringify(body), signal: ctrl.signal })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					var res = r && r.results && r.results[0];
					if (!res || res.error || input.value.trim() !== q) { return; }
					render(q, res.hits || [], res.found || 0);
				})
				.catch(function () { /* Network trouble: the form still works on Enter. */ });
		}

		input.addEventListener('input', function () {
			var q = input.value.trim();
			clearTimeout(timer);
			if (q.length < MIN_CHARS) { lastQ = ''; if (!q) { renderPopular(); } else { close(); } return; }
			if (q === lastQ) { return; }
			timer = setTimeout(function () { lastQ = q; query(q); }, 150);
		});

		input.addEventListener('keydown', function (e) {
			var open = !list.hidden && options.length;
			if (e.key === 'ArrowDown') {
				if (!open) { if (!input.value.trim()) { renderPopular(); } else if (input.value.trim().length >= MIN_CHARS) { lastQ = ''; input.dispatchEvent(new Event('input')); } return; }
				e.preventDefault(); setActive(active < options.length - 1 ? active + 1 : 0);
			} else if (e.key === 'ArrowUp' && open) {
				e.preventDefault(); setActive(active > 0 ? active - 1 : options.length - 1);
			} else if (e.key === 'Enter' && open && active >= 0) {
				e.preventDefault(); options[active].click();
			} else if (e.key === 'Escape' && !list.hidden) {
				e.preventDefault(); close();
			}
		});

		input.addEventListener('blur', function () { setTimeout(function () { if (!list.contains(document.activeElement)) { close(); } }, 150); });
		input.addEventListener('focus', function () {
			var q = input.value.trim();
			if (!q) { renderPopular(); return; }
			if (options.length && q.length >= MIN_CHARS) { list.hidden = false; input.setAttribute('aria-expanded', 'true'); }
		});
		list.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep focus in the input while clicking
		list.addEventListener('mousemove', function (e) {
			var o = e.target.closest('[role=option]');
			if (o) { setActive(options.indexOf(o)); }
		});
	}

	function scan(root) {
		(root || document).querySelectorAll('input[name="s"], input.bccohp-search-box-input').forEach(enhance);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { scan(); });
	} else {
		scan();
	}
	// Search boxes added later (pop-ups, off-canvas menus).
	if (window.MutationObserver) {
		new MutationObserver(function (muts) {
			for (var i = 0; i < muts.length; i++) {
				if (muts[i].addedNodes.length) { scan(); break; }
			}
		}).observe(document.documentElement, { childList: true, subtree: true });
	}
})();
