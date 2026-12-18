/* Tools → Site Search → Synonyms & pinned results editor. */
(function () {
	'use strict';
	var cfg = window.BCCOHP_TUNING;
	var form = document.getElementById('bccohp-tuning-form');
	if (!cfg || !form) { return; }

	var state = JSON.parse(JSON.stringify(cfg.data || { synonyms: [], pins: [] }));
	var items = cfg.items || {};
	var pinsEl = document.getElementById('bst-pins');
	var synEl = document.getElementById('bst-synonyms');
	var uid = 0;

	function esc(s) {
		return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}
	function words(v) { return v.split(',').map(function (w) { return w.trim(); }).filter(Boolean); }
	function today() { var d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
	function status(p) {
		if (p.from && p.from > today()) { return 'scheduled'; }
		if (p.to && p.to < today()) { return 'expired'; }
		return 'active';
	}
	var STATUS = { active: 'Active', scheduled: 'Scheduled', expired: 'Expired' };

	/* ---------- item chips + picker ---------- */

	function chip(id, list, i, ordered) {
		var it = items[id] || { title: 'Item #' + id, type: '', ok: true };
		return '<li class="bst-chip' + (it.ok ? '' : ' is-problem') + '">' +
			(ordered ? '<span class="bst-pos">' + (i + 1) + '</span>' : '') +
			'<span class="bst-chip-text"><span class="bst-chip-title">' + esc(it.title) + '</span>' +
			(it.type ? ' <span class="bst-chip-type">' + esc(it.type) + '</span>' : '') +
			(it.ok ? '' : ' <span class="bst-chip-warn">not in search results</span>') + '</span>' +
			(ordered ? '<button type="button" class="bst-icon" data-act="up" data-list="' + list + '" data-i="' + i + '" aria-label="Move up"' + (i === 0 ? ' disabled' : '') + '>↑</button>' +
				'<button type="button" class="bst-icon" data-act="down" data-list="' + list + '" data-i="' + i + '" aria-label="Move down">↓</button>' : '') +
			'<button type="button" class="bst-icon" data-act="remove" data-list="' + list + '" data-i="' + i + '" aria-label="Remove ' + esc(it.title) + '">✕</button>' +
		'</li>';
	}

	function picker(list, label) {
		var id = 'bst-pick-' + (++uid);
		return '<div class="bst-picker"><label class="screen-reader-text" for="' + id + '">' + esc(label) + '</label>' +
			'<input type="search" id="' + id + '" class="regular-text bst-pick-input" data-list="' + list + '" placeholder="Paste the page address or ID" autocomplete="off" aria-describedby="' + id + '-help">' +
			'<ul class="bst-pick-results" hidden></ul>' +
			'<p class="description bst-pick-help" id="' + id + '-help">Paste the page’s address (for example https://oralhealthbc.ca/about/) or its ID (the number after post= in the address of its edit screen). ' +
			'Searching by title may not be reliable: a page’s title in WordPress can differ from the heading shown on the page.</p></div>';
	}

	/* ---------- pinned searches ---------- */

	function renderPins() {
		if (!state.pins.length) {
			pinsEl.innerHTML = '<p class="bst-empty">No pinned searches yet.</p>';
			return;
		}
		pinsEl.innerHTML = state.pins.map(function (p, n) {
			var st = status(p);
			return '<div class="bst-card" data-pin="' + n + '">' +
				'<div class="bst-card-head"><span class="bst-status bst-status--' + st + '">' + STATUS[st] + '</span>' +
				'<input type="text" class="bst-note" data-f="note" value="' + esc(p.note) + '" placeholder="Note (optional)" aria-label="Note">' +
				'<button type="button" class="button-link bst-delete" data-act="del-pin">Delete</button></div>' +
				'<div class="bst-grid">' +
					'<label>When someone searches<input type="text" class="large-text" data-f="terms" value="' + esc((p.terms || []).join(', ')) + '" placeholder="e.g. renewal, annual renewal"><span class="description">Separate several searches with commas.</span></label>' +
					'<label>Match<select data-f="match"><option value="exact"' + (p.match !== 'contains' ? ' selected' : '') + '>Exactly these words</option><option value="contains"' + (p.match === 'contains' ? ' selected' : '') + '>Search includes these words</option></select></label>' +
					'<label>Starts<input type="date" data-f="from" value="' + esc(p.from) + '"></label>' +
					'<label>Ends<input type="date" data-f="to" value="' + esc(p.to) + '"></label>' +
				'</div>' +
				'<div class="bst-lists">' +
					'<div><h4>Show first, in this order</h4><ul class="bst-chips">' + (p.pinned || []).map(function (id, i) { return chip(id, 'pinned', i, true); }).join('') + '</ul>' + picker('pinned', 'Add an item to pin') + '</div>' +
					'<div><h4>Hide from these results</h4><ul class="bst-chips">' + (p.hidden || []).map(function (id, i) { return chip(id, 'hidden', i, false); }).join('') + '</ul>' + picker('hidden', 'Add an item to hide') + '</div>' +
				'</div>' +
			'</div>';
		}).join('');
	}

	/* ---------- synonyms ---------- */

	function renderSyns() {
		if (!state.synonyms.length) {
			synEl.innerHTML = '<p class="bst-empty">No synonyms yet.</p>';
			return;
		}
		synEl.innerHTML = '<table class="widefat striped bst-syn-table"><thead><tr><th style="width:150px">Type</th><th>Words</th><th style="width:70px"></th></tr></thead><tbody>' +
			state.synonyms.map(function (s, n) {
				var one = s.type === 'oneway';
				return '<tr data-syn="' + n + '"><td><select data-f="type" aria-label="Synonym type"><option value="equal"' + (one ? '' : ' selected') + '>Same meaning</option><option value="oneway"' + (one ? ' selected' : '') + '>One-way</option></select></td>' +
					'<td>' + (one
						? '<div class="bst-oneway"><input type="text" data-f="root" value="' + esc(s.root) + '" placeholder="When someone searches…" aria-label="When someone searches"><span aria-hidden="true">→</span><input type="text" class="large-text" data-f="words" value="' + esc((s.words || []).join(', ')) + '" placeholder="also find… (comma separated)" aria-label="Also find"></div>'
						: '<input type="text" class="large-text" data-f="words" value="' + esc((s.words || []).join(', ')) + '" placeholder="Words that mean the same, comma separated" aria-label="Words that mean the same">') +
					'</td><td><button type="button" class="button-link bst-delete" data-act="del-syn">Delete</button></td></tr>';
			}).join('') + '</tbody></table>';
	}

	/* ---------- events ---------- */

	function pinOf(el) { var c = el.closest('[data-pin]'); return c ? state.pins[+c.dataset.pin] : null; }
	function synOf(el) { var r = el.closest('[data-syn]'); return r ? state.synonyms[+r.dataset.syn] : null; }

	form.addEventListener('input', function (e) {
		var f = e.target.dataset.f;
		if (!f) { return; }
		var p = pinOf(e.target), s = synOf(e.target);
		var v = e.target.value;
		if (p) {
			p[f] = f === 'terms' ? words(v) : v;
			if (f === 'from' || f === 'to') {
				var st = status(p), pill = e.target.closest('.bst-card').querySelector('.bst-status');
				pill.className = 'bst-status bst-status--' + st; pill.textContent = STATUS[st];
			}
		} else if (s) {
			s[f] = f === 'words' ? words(v) : v;
		}
	});

	form.addEventListener('change', function (e) {
		var s = synOf(e.target);
		if (s && e.target.dataset.f === 'type') { s.type = e.target.value; renderSyns(); }
		var p = pinOf(e.target);
		if (p && e.target.dataset.f === 'match') { p.match = e.target.value; }
	});

	form.addEventListener('click', function (e) {
		var b = e.target.closest('[data-act]');
		if (!b) { return; }
		var act = b.dataset.act, p = pinOf(b);
		if (act === 'del-pin') { state.pins.splice(+b.closest('[data-pin]').dataset.pin, 1); renderPins(); }
		if (act === 'del-syn') { state.synonyms.splice(+b.closest('[data-syn]').dataset.syn, 1); renderSyns(); }
		if (p && (act === 'remove' || act === 'up' || act === 'down')) {
			var list = p[b.dataset.list], i = +b.dataset.i;
			if (act === 'remove') { list.splice(i, 1); }
			if (act === 'up' && i > 0) { list.splice(i - 1, 0, list.splice(i, 1)[0]); }
			if (act === 'down' && i < list.length - 1) { list.splice(i + 1, 0, list.splice(i, 1)[0]); }
			renderPins();
		}
		if (act === 'pick') {
			var it = JSON.parse(b.dataset.item);
			items[it.id] = it;
			var target = p[b.dataset.list];
			var other = p[b.dataset.list === 'pinned' ? 'hidden' : 'pinned'];
			if (target.indexOf(it.id) === -1) { target.push(it.id); }
			var j = other.indexOf(it.id); if (j !== -1) { other.splice(j, 1); }
			renderPins();
		}
	});

	// Item search for the pickers.
	var timer, ctrl;
	form.addEventListener('input', function (e) {
		if (!e.target.classList.contains('bst-pick-input')) { return; }
		var input = e.target, box = input.nextElementSibling, q = input.value.trim();
		clearTimeout(timer);
		if (q.length < 2 && !/^\d+$/.test(q)) { box.hidden = true; return; }
		timer = setTimeout(function () {
			if (ctrl) { ctrl.abort(); }
			ctrl = new AbortController();
			fetch(cfg.ajaxUrl + '?action=bccohp_search_find_posts&nonce=' + encodeURIComponent(cfg.nonce) + '&q=' + encodeURIComponent(q), { credentials: 'same-origin', signal: ctrl.signal })
				.then(function (r) { return r.json(); })
				.then(function (r) {
					var list = (r && r.data) || [];
					box.innerHTML = list.length ? list.map(function (it) {
						return '<li><button type="button" data-act="pick" data-list="' + input.dataset.list + '" data-item="' + esc(JSON.stringify(it)) + '">' +
							esc(it.title) + ' <span class="bst-chip-type">' + esc(it.type) + '</span>' + (it.ok ? '' : ' <span class="bst-chip-warn">not in search results</span>') + '</button></li>';
					}).join('') : '<li class="bst-none">No matching items</li>';
					box.hidden = false;
				}).catch(function () {});
		}, 250);
	});
	form.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && e.target.matches('input:not([type=submit])')) { e.preventDefault(); }
	});

	document.getElementById('bst-add-pin').addEventListener('click', function () {
		state.pins.push({ id: '', terms: [], match: 'exact', pinned: [], hidden: [], from: '', to: '', note: '' });
		renderPins();
		var cards = pinsEl.querySelectorAll('.bst-card');
		cards[cards.length - 1].querySelector('[data-f=terms]').focus();
	});
	document.getElementById('bst-add-syn').addEventListener('click', function () {
		state.synonyms.push({ id: '', type: 'equal', root: '', words: [] });
		renderSyns();
		var rows = synEl.querySelectorAll('[data-syn]');
		rows[rows.length - 1].querySelector('[data-f=words]').focus();
	});

	var popularEl = document.getElementById('bst-popular');
	popularEl.value = (state.popular || []).join('\n');
	popularEl.addEventListener('input', function () {
		state.popular = popularEl.value.split('\n').map(function (l) { return l.trim(); }).filter(Boolean);
	});

	form.addEventListener('submit', function () {
		document.getElementById('bccohp-tuning-json').value = JSON.stringify(state);
	});

	renderPins();
	renderSyns();
})();
