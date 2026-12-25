/* Library page: filters, grid, selection + bulk actions, viewer, and the "Add files" picker. */
(function () {
	'use strict';

	const { api, el, toast, formatSize, formatDuration, debounce, withLoading, faceEl } = BA;
	const $ = (id) => document.getElementById(id);
	const LIB = 'api/library.php';
	const TAX = 'api/taxonomy.php';
	const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });

	const state = {
		q: '', type: '', sort: 'added_desc', untagged: false, missing: false, nothumbs: false, favorite: false, dmin: '', dmax: '',
		terms: new Set(), notTerms: new Set(), // terms a file must have (OR in a category, AND across) / terms a file must not have
		items: [], els: [], start: 0, total: 0, cols: 1, pitch: 0, gap: 12, winBusy: false, req: 0, // the window: see "grid" below
		selected: new Map(), lastClicked: -1, // selected: id -> item (kept after its tile leaves the window); lastClicked: list position
		categories: [], allCats: new Set(), // allCats: categories where a file must have EVERY ticked tag (not just one)
		view: -1, dirty: false, focusCat: null,
		lastId: null, lastAbs: -1, lastSig: null, // the file last opened in the viewer (highlighted in the grid), its list position, and the filters it belongs to
	};

	// ---------------------------------------------------------------- taxonomy

	let termById = new Map(); // term id -> {id, name, count, photo}

	async function loadTaxonomy() {
		const d = await api(TAX);
		state.categories = d.categories;
		termById = new Map(d.categories.flatMap((c) => c.terms.map((t) => [t.id, t])));
		for (const c of state.categories) c.terms.sort(byName);
		const valid = new Set(state.categories.flatMap((c) => c.terms.map((t) => t.id)));
		for (const id of [...state.terms]) if (!valid.has(id)) state.terms.delete(id); // term was deleted
		for (const id of [...state.notTerms]) if (!valid.has(id)) state.notTerms.delete(id);
		refreshFacets();
		renderDatalists();
		renderBulkCategories();
	}

	function findTerm(catId, name) {
		const cat = state.categories.find((c) => c.id === catId);
		const n = name.trim().toLowerCase();
		return cat ? cat.terms.find((t) => t.name.toLowerCase() === n) : undefined;
	}

	function renderDatalists() {
		$('datalists').replaceChildren(...state.categories.map((c) =>
			el('datalist', { id: 'dl-' + c.id }, c.terms.map((t) => el('option', { value: t.name })))));
	}

	// ---------------------------------------------------------------- filters: the bar above the results, the panel, saved filters
	//
	// The bar always shows what is narrowing the list (each chip removes itself). The panel is where tags are chosen: one
	// column per category, a click cycles a tag through "must have" -> "must not have" -> off.

	const SAVED_KEY = 'browser-app.saved-filters';
	const PANEL_ROWS = 200; // rows one column draws; search (or a letter) narrows the rest
	const BAR_CHIPS = 3; // chips one category shows in the bar; the rest are under "+N more"

	const panel = { open: false, cols: [], letters: new Map(), text: '', scope: '' };

	const STATUS = [['favorite', 'Favourites'], ['untagged', 'Untagged'], ['missing', 'Missing files'], ['nothumbs', 'Videos without previews']];

	const STATUS_TITLES = { favorite: 'Only files you marked with the heart', untagged: 'Only files that have no tag at all', missing: 'Only files that are no longer where the library expects them', nothumbs: 'Only videos that have no hover previews yet (pending or failed)' };

	const termMark = (id) => (state.terms.has(id) ? 'in' : state.notTerms.has(id) ? 'out' : '');

	/** One filter changed: redraw the bar and the open panel, reload the results. */
	function filtersChanged() {
		renderBar();
		if (panel.open) { panel.cols.forEach(fillCol); updatePanelCount(); }
		loadItems(true);
	}

	/** The tag list was reloaded (or the page just opened). */
	function refreshFacets() {
		renderBar();
		if (panel.open) buildPanel();
	}

	/** Tick (on) or untick (off) several terms at once; either way they stop being excluded. */
	function setTerms(terms, on) {
		for (const t of terms) { on ? state.terms.add(t.id) : state.terms.delete(t.id); state.notTerms.delete(t.id); }
		filtersChanged();
	}

	/** Exclude (on) or stop excluding (off) several terms at once; excluded terms stop being required. */
	function excludeTerms(terms, on) {
		for (const t of terms) {
			if (on) { state.notTerms.add(t.id); state.terms.delete(t.id); } else state.notTerms.delete(t.id);
		}
		filtersChanged();
	}

	/** Off -> must have -> must not have -> off. */
	function cycleTerm(id) {
		const now = termMark(id);
		state.terms.delete(id);
		state.notTerms.delete(id);
		if (now === '') state.terms.add(id);
		else if (now === 'in') state.notTerms.add(id);
		filtersChanged();
	}

	function toggleMatchAll(catId) {
		state.allCats.has(catId) ? state.allCats.delete(catId) : state.allCats.add(catId);
		filtersChanged();
	}

	// ---- the bar ----

	function activeCount() {
		return [state.q, state.type, state.untagged, state.missing, state.nothumbs, state.favorite].filter(Boolean).length
			+ state.terms.size + state.notTerms.size;
	}

	function renderBar() {
		const chip = (text, cls, remove, title) => el('span', { className: 'fchip ' + cls, title: title || '' }, text,
			el('button', { type: 'button', 'aria-label': 'Remove ' + text, onclick: remove }, '×'));
		const plain = (text, remove) => chip(text, '', remove);
		const set = (key, value, control) => () => { state[key] = value; if (control) control(); filtersChanged(); };
		const chips = [];
		if (state.q) chips.push(plain('"' + state.q + '"', set('q', '', () => { $('q').value = ''; })));
		if (state.type) chips.push(plain(state.type === 'video' ? 'Videos' : 'Images', set('type', '', () => { $('type').value = ''; })));
		for (const [key, label] of STATUS) if (state[key]) chips.push(plain(label, set(key, false)));
		for (const cat of state.categories) {
			const inc = cat.terms.filter((t) => state.terms.has(t.id));
			const out = cat.terms.filter((t) => state.notTerms.has(t.id));
			if (!inc.length && !out.length) continue;
			const all = [...inc.map((t) => [t, 'in']), ...out.map((t) => [t, 'out'])];
			const one = ([t, kind]) => chip((kind === 'out' ? 'not ' : '') + t.name, kind,
				() => { state.terms.delete(t.id); state.notTerms.delete(t.id); filtersChanged(); }, kind === 'out' ? 'Must not have it' : 'Must have it');
			const rest = all.slice(BAR_CHIPS);
			chips.push(el('span', { className: 'fgroup' },
				el('span', { className: 'fgroup-name' }, cat.name + (state.allCats.has(cat.id) && inc.length > 1 ? ' (all of)' : '') + ':'),
				...all.slice(0, BAR_CHIPS).map(one),
				rest.length ? el('details', { className: 'fmore' }, el('summary', { className: 'fchip more' }, '+' + rest.length + ' more'),
					el('div', { className: 'fmore-panel' }, ...rest.map(one))) : null));
		}
		const n = activeCount();
		$('fb-open').textContent = 'Filters' + (n ? ' (' + n + ')' : '');
		$('fb-clear').hidden = !n;
		$('fchips').replaceChildren(...chips);
		const wasOpen = !!$('fsaved').querySelector('details[open]');
		const menu = savedMenu();
		menu.open = wasOpen;
		$('fsaved').replaceChildren(menu);
	}

	function clearAll() {
		forgetLast();
		Object.assign(state, { q: '', type: '', untagged: false, missing: false, nothumbs: false, favorite: false, dmin: '', dmax: '' });
		state.terms.clear(); state.notTerms.clear(); state.allCats.clear(); panel.text = ''; panel.scope = ''; panel.letters.clear();
		syncControls();
		filtersChanged();
	}

	/** Puts the page's own controls (search box, tick boxes, length list) in line with `state`. */
	function syncControls(dur) {
		$('q').value = state.q; $('type').value = state.type;
		if (dur) { $('f-dur').value = dur.select; $('f-dmin').value = dur.min; $('f-dmax').value = dur.max; } else { $('f-dur').value = ''; $('f-dmin').value = ''; $('f-dmax').value = ''; }
		$('f-dur-custom').hidden = $('f-dur').value !== 'custom';
	}

	// ---- saved filters (kept in this browser) ----

	function readSaved() {
		try {
			const list = JSON.parse(localStorage.getItem(SAVED_KEY));
			return Array.isArray(list) ? list.filter((x) => x && typeof x.name === 'string' && x.f) : [];
		} catch (e) { return []; }
	}

	function writeSaved(list) {
		try { localStorage.setItem(SAVED_KEY, JSON.stringify(list)); } catch (e) { toast('Could not save in this browser.', true); }
	}

	function saveCurrent() {
		const name = (prompt('Name for this set of filters:') || '').trim();
		if (!name) return;
		const f = {
			q: state.q, type: state.type, untagged: state.untagged, missing: state.missing, nothumbs: state.nothumbs, favorite: state.favorite,
			dmin: state.dmin, dmax: state.dmax, dur: { select: $('f-dur').value, min: $('f-dmin').value, max: $('f-dmax').value },
			terms: [...state.terms], notTerms: [...state.notTerms], allCats: [...state.allCats],
		};
		writeSaved([...readSaved().filter((x) => x.name.toLowerCase() !== name.toLowerCase()), { name, f }]);
		toast('Saved "' + name + '".');
		renderBar();
	}

	function applySaved(item) {
		const f = item.f;
		const valid = new Set(state.categories.flatMap((c) => c.terms.map((t) => t.id)));
		forgetLast();
		Object.assign(state, {
			q: f.q || '', type: f.type || '', untagged: !!f.untagged, missing: !!f.missing, nothumbs: !!f.nothumbs, favorite: !!f.favorite,
			dmin: f.dmin || '', dmax: f.dmax || '',
		});
		state.terms = new Set((f.terms || []).filter((id) => valid.has(id)));
		state.notTerms = new Set((f.notTerms || []).filter((id) => valid.has(id)));
		state.allCats = new Set((f.allCats || []).filter((id) => state.categories.some((c) => c.id === id)));
		syncControls(f.dur);
		filtersChanged();
	}

	function savedMenu() {
		const saved = readSaved();
		const menu = el('details', { className: 'fsaved' }, el('summary', { className: 'btn small' }, 'Saved' + (saved.length ? ' (' + saved.length + ')' : '')),
			el('div', { className: 'fsaved-panel' },
				el('div', { className: 'fsaved-title' }, 'Quick filters'),
				...STATUS.map(([key, label]) => el('label', { className: 'fb-file', title: STATUS_TITLES[key] },
					el('input', { type: 'checkbox', checked: !!state[key], onchange: (e) => { state[key] = e.target.checked; filtersChanged(); } }), ' ' + label)),
				el('div', { className: 'fsaved-title' }, 'Saved filters'),
				...saved.map((item) => el('div', { className: 'fsaved-row' },
					el('button', { type: 'button', className: 'fsaved-apply', onclick: () => { menu.open = false; applySaved(item); } }, item.name),
					el('button', { type: 'button', className: 'fsaved-del', title: 'Delete "' + item.name + '"', 'aria-label': 'Delete ' + item.name,
						onclick: () => { writeSaved(readSaved().filter((x) => x.name !== item.name)); renderBar(); } }, '×'))),
				saved.length ? null : el('p', { className: 'muted small' }, 'Nothing saved yet.'),
				el('button', { type: 'button', className: 'btn small', onclick: () => { menu.open = false; saveCurrent(); } }, 'Save current filters...')));
		return menu;
	}

	// ---- the panel ----

	function openPanel() {
		panel.open = true;
		$('fpanel').hidden = false;
		$('fp-search').value = panel.text;
		buildPanel();
	}

	function closePanel() {
		panel.open = false;
		$('fpanel').hidden = true;
	}

	function updatePanelCount() {
		$('fp-count').textContent = state.total ? state.total.toLocaleString() + (state.total === 1 ? ' file' : ' files') + (filtersActive() ? ' match' : '') : (filtersActive() ? 'No files match' : '');
	}

	function buildPanel() {
		if (!state.categories.some((c) => String(c.id) === panel.scope)) panel.scope = '';
		$('fp-scope').replaceChildren(el('option', { value: '' }, 'All categories'), ...state.categories.map((c) => el('option', { value: String(c.id) }, c.name)));
		$('fp-scope').value = panel.scope;
		const col = buildCol();
		panel.cols = [col];
		$('fp-body').replaceChildren(col.root);
		sortCol(col); fillCol(col);
		updatePanelCount();
	}

	function applyScope() { searchPanel(); }

	function searchPanel() {
		panel.letters.clear();
		panel.cols.forEach((col) => { rebuildLetters(col); sortCol(col); fillCol(col); });
	}

	const firstLetter = (name) => { const c = [...name][0].toUpperCase(); return /[A-Z]/.test(c) ? c : '#'; };

	/** Every tag of the chosen category (or of all), each remembering its category's name. */
	function allTerms() {
		const cats = state.categories.filter((c) => !panel.scope || String(c.id) === panel.scope);
		return cats.flatMap((c) => c.terms.map((t) => Object.assign({}, t, { catName: c.name, catId: c.id })));
	}

	function matching(col) {
		const f = panel.text.trim().toLowerCase();
		const letter = panel.letters.get('all');
		return allTerms().filter((t) => (!f || t.name.toLowerCase().includes(f)) && (!letter || firstLetter(t.name) === letter));
	}

	/** Chosen tags first, then A-Z (or most files). Decided here, not on every click, so a row does not jump away from the pointer. */
	function sortCol(col) {
		const rank = (t) => (termMark(t.id) ? 0 : 1);
		col.order = matching(col).sort((a, b) => rank(a) - rank(b) || byName(a, b));
	}

	function fillCol(col) {
		const keep = col.list.scrollTop;
		const rows = col.order.slice(0, PANEL_ROWS);
		col.list.replaceChildren(...(rows.length ? rows.map(itemRow) : [el('div', { className: 'muted small pad' }, panel.text ? 'No match' : 'Nothing here yet')]));
		col.more.textContent = col.order.length > PANEL_ROWS ? (col.order.length - PANEL_ROWS).toLocaleString() + ' more: type to narrow the list' : '';
		col.list.scrollTop = keep;
		const all = allTerms();
		const on = all.filter((t) => state.terms.has(t.id)).length, off = all.filter((t) => state.notTerms.has(t.id)).length;
		col.badge.textContent = (on ? on + ' wanted' : '') + (on && off ? ', ' : '') + (off ? off + ' excluded' : '');
		col.matches.forEach(([cat, btn]) => {
			btn.textContent = cat.name + ': ' + (state.allCats.has(cat.id) ? 'all' : 'any');
			btn.classList.toggle('on', state.allCats.has(cat.id));
		});
	}

	function itemRow(t) {
		const s = termMark(t.id);
		return el('button', {
			type: 'button', className: 'fp-item ' + s, 'aria-pressed': s ? 'true' : 'false',
			title: s === 'in' ? 'Must have "' + t.name + '" - click to exclude it instead' : s === 'out' ? 'Must NOT have "' + t.name + '" - click to switch it off' : 'Click to require "' + t.name + '"',
			onclick: () => cycleTerm(t.id),
		}, el('span', { className: 'fp-mark' }, s === 'in' ? '✓' : s === 'out' ? '−' : ''),
		t.photo ? faceEl(t.id, t.name, t.photo, 24) : null,
		el('span', { className: 'nm' }, t.name), el('span', { className: 'fp-cat' }, t.catName), el('span', { className: 'count' }, t.count));
	}

	function rebuildLetters(col) {
		const terms = allTerms();
		if (terms.length > 30) {
			const have = [...new Set(terms.map((t) => firstLetter(t.name)))].sort();
			col.letters.replaceChildren(...have.map((l) => el('button', {
				type: 'button', className: panel.letters.get('all') === l ? 'on' : '',
				onclick: (e) => {
					panel.letters.get('all') === l ? panel.letters.delete('all') : panel.letters.set('all', l);
					[...e.currentTarget.parentNode.children].forEach((b) => b.classList.toggle('on', panel.letters.get('all') === b.textContent));
					sortCol(col); fillCol(col);
				},
			}, l)));
		} else col.letters.replaceChildren();
	}

	function buildCol() {
		const col = { order: [], list: el('div', { className: 'fp-list' }), more: el('div', { className: 'muted small fp-more' }), badge: el('span', { className: 'muted small' }), letters: el('div', { className: 'fp-letters' }), matches: [] };
		col.matches = state.categories.filter((c) => c.terms.length > 1 && (!panel.scope || String(c.id) === panel.scope)).map((cat) => [cat, el('button', {
			type: 'button', className: 'fp-match', title: 'Any: files with at least one of the wanted ' + cat.name + '. All: files that have every wanted one.',
			onclick: () => toggleMatchAll(cat.id),
		})]);
		const act = (label, fn) => el('button', { type: 'button', className: 'btn small', onclick: (e) => { e.currentTarget.closest('details').open = false; fn(matching(col)); } }, label);
		const menu = el('details', { className: 'fp-menu' }, el('summary', { title: 'Actions for the tags shown (after the search)' }, '⋯'),
			el('div', { className: 'fp-menu-panel' },
				act('Want all shown', (list) => setTerms(list, true)), act('Clear shown', (list) => setTerms(list, false)),
				act('Exclude all shown', (list) => excludeTerms(list, true)), act('Stop excluding shown', (list) => excludeTerms(list, false))));
		rebuildLetters(col);
		col.root = el('section', { className: 'fp-col' },
			el('div', { className: 'fp-head' }, col.badge, el('span', { className: 'spacer' }), ...col.matches.map((m) => m[1]), menu),
			col.letters, col.list, col.more);
		return col;
	}

	// ---- display settings (kept in this browser) ----------------------------------------------------
	//   pageSize  = how many files each scroll loads;  maxShown = the most tiles ever kept on the page;
	//   whole     = false: the scrollbar covers only the loaded files (default);  true: it covers the whole list.

	const SETTINGS_KEY = 'browser-app.display';

	function clampInt(v, lo, hi, dflt) {
		const n = parseInt(v, 10);
		return Number.isNaN(n) ? dflt : Math.min(hi, Math.max(lo, n));
	}

	/** pageSize 10-200; maxShown at least 2 pages (so there is always room to slide) and at most 1000. */
	function normalizeSettings(s) {
		const pageSize = clampInt(s && s.pageSize, 10, 200, 50);
		const maxShown = clampInt(s && s.maxShown, pageSize * 2, 1000, pageSize * 2);
		const cols = clampInt(s && s.cols, 0, 12, 0); // cards per row: 0 = automatic (as many as fit), else exactly this many
		return { pageSize, maxShown, whole: !!(s && s.whole), cols }; // whole: scrollbar covers the whole list (else only the loaded files)
	}

	function readSettings() {
		try { return normalizeSettings(JSON.parse(localStorage.getItem(SETTINGS_KEY))); } catch (e) { return normalizeSettings({}); }
	}

	let settings = readSettings();

	// ---------------------------------------------------------------- grid (a sliding window over the result list)
	//
	// Only a window of the results (at most `maxShown` tiles) is ever in the page. `state.items` / `state.els` are the
	// tiles in the window and `state.start` is the position of the first one in the full list. Empty spacer rows above
	// and below stand in for everything outside the window, so the scrollbar and scroll position behave as if all
	// results were on the page. The window always starts on a row boundary (start is a multiple of the column count),
	// so dropping or adding whole rows never reshuffles the tiles that stay.

	const topSp = el('div', { className: 'win-spacer', hidden: true });
	const botSp = el('div', { className: 'win-spacer', hidden: true });
	const MARGIN = 500; // px: start loading when the edge of the window is this close to the viewport
	const scrollState = { lastY: 0, ticking: false };
	const topbarHeight = () => document.querySelector('.topbar').getBoundingClientRect().height + (document.querySelector('#sbars')?.getBoundingClientRect().height || 0);

	function query() {
		const p = new URLSearchParams();
		if (state.q) p.set('q', state.q);
		if (state.type) p.set('type', state.type);
		if (state.untagged) p.set('untagged', '1');
		if (state.missing) p.set('missing', '1');
		if (state.nothumbs) p.set('nothumbs', '1');
		if (state.favorite) p.set('favorite', '1');
		if (state.dmin !== '') p.set('dmin', state.dmin);
		if (state.dmax !== '') p.set('dmax', state.dmax);
		state.terms.forEach((id) => p.append('terms[]', id));
		state.allCats.forEach((id) => p.append('all_cats[]', id));
		state.notTerms.forEach((id) => p.append('not_terms[]', id));
		p.set('sort', state.sort);
		return p;
	}

	function filtersActive() {
		return !!(state.q || state.type || state.untagged || state.missing || state.nothumbs || state.favorite || state.dmin !== '' || state.dmax !== '' || state.terms.size || state.notTerms.size);
	}

	/** Fades the grid and shows the "Loading..." pill while a fresh result set is fetched. */
	function setGridBusy(on) {
		$('grid').classList.toggle('dim', on);
		$('grid-loader').hidden = !on;
	}

	/** Rows [offset, offset + limit) of the current results. The server caps one request at 200, so big ranges are split. */
	async function fetchRange(offset, limit) {
		const starts = [];
		for (let o = offset; o < offset + limit; o += 200) starts.push(o);
		const parts = await Promise.all(starts.map((o) => {
			const p = query();
			p.set('offset', o);
			p.set('limit', Math.min(200, offset + limit - o));
			return api(LIB + '?' + p);
		}));
		return { items: parts.flatMap((r) => r.items), total: parts[parts.length - 1].total };
	}

	function columns() {
		const t = getComputedStyle($('grid')).gridTemplateColumns;
		return Math.max(1, t && t !== 'none' ? t.trim().split(/\s+/).length : 1);
	}

	/** Reads the column count and the exact height of one row (tile + gap) from the rendered grid. */
	function measure() {
		state.cols = columns();
		state.gap = parseFloat(getComputedStyle($('grid')).rowGap) || 0;
		const els = state.els;
		if (els.length > state.cols) state.pitch = els[state.cols].getBoundingClientRect().top - els[0].getBoundingClientRect().top;
		else if (els.length) state.pitch = els[0].getBoundingClientRect().height + state.gap;
	}

	function setSpacer(sp, rows) {
		const on = rows > 0 && state.pitch > 0;
		sp.hidden = !on;
		sp.style.height = on ? (rows * state.pitch - state.gap) + 'px' : ''; // the grid's row gap supplies the last `gap`
	}

	/**
	 * "Whole list" mode: empty rows above/below stand in for every file outside the window, so the scrollbar covers the
	 * whole list and can be dragged anywhere. Otherwise (default) there are no spacers: the page is only as long as the
	 * loaded files, and captureAnchor/restoreAnchor keep what you are looking at still when rows are added or dropped.
	 */
	function applySpacers() {
		setSpacer(topSp, settings.whole ? Math.round(state.start / state.cols) : 0);
		setSpacer(botSp, settings.whole ? Math.ceil((state.total - state.start - state.items.length) / state.cols) : 0);
	}

	/** How many tiles may be in the page: the setting, but never less than what fits on screen plus some slack. */
	function windowMax() {
		const screen = state.pitch ? (Math.ceil(window.innerHeight / state.pitch) + 4) * state.cols : 0;
		return Math.max(settings.maxShown, 2 * settings.pageSize, screen);
	}

	/** Remembers a visible tile and where it is on screen, so its position can be restored after the layout changes. */
	function captureAnchor() {
		const top = topbarHeight();
		for (let i = 0; i < state.els.length; i++) {
			const r = state.els[i].getBoundingClientRect();
			if (r.bottom > top + 1) return { id: state.items[i].id, top: r.top };
		}
		return null;
	}

	function restoreAnchor(a) {
		if (!a) return;
		const i = state.items.findIndex((x) => x.id === a.id);
		if (i < 0) return;
		const d = state.els[i].getBoundingClientRect().top - a.top;
		if (Math.abs(d) > 0.5) window.scrollBy(0, d);
		scrollState.lastY = window.scrollY; // our own correction is not a user scroll
	}

	function renderStatus() {
		const n = state.total;
		let t = n ? n.toLocaleString() + (n === 1 ? ' file' : ' files') + (filtersActive() ? ' match the filters' : ' in the library') : '';
		if (n && state.items.length < n) t += '  ·  showing ' + (state.start + 1).toLocaleString() + '–' + (state.start + state.items.length).toLocaleString();
		$('status').textContent = t;
	}

	function renderEmpty() {
		$('grid').replaceChildren(filtersActive()
			? el('div', { className: 'empty' }, el('p', {}, 'Nothing matches these filters.'))
			: el('div', { className: 'empty' },
				el('p', {}, 'Your library is empty.'),
				el('p', { className: 'muted' }, 'Add files or folders from this computer. They stay where they are - the app only remembers their location.'),
				el('button', { className: 'btn primary', onclick: openPicker }, '+ Add files')));
		state.els = [];
	}

	/** (Re)creates every tile of the current window. */
	function buildDom() {
		if (!state.items.length) return renderEmpty();
		state.els = state.items.map((it) => makeTile(it));
		// Size the spacers for the NEW window before swapping the tiles in. Measuring forces a layout, and if the page
		// were momentarily shorter than the scroll position (old spacers + new tiles) the browser would clamp the scroll
		// and land on the wrong rows after a big jump. The previous row height is close enough for that moment.
		if (state.pitch > 0) {
			state.cols = columns();
			applySpacers();
		}
		$('grid').replaceChildren(topSp, ...state.els, botSp);
		measure();
		applySpacers();
	}

	/**
	 * Drops tiles from one end when the window is over its limit (whole rows at the top, so nothing reflows).
	 * A tile that is on screen is NEVER dropped, even if that leaves the window over its limit for a while: on a tall
	 * screen the visible tiles alone can exceed it, and dropping them would make the page jump and re-load forever.
	 */
	function dropExcess(side) {
		const excess = state.items.length - windowMax();
		if (excess <= 0) return;
		const cols = state.cols;
		const inView = state.view >= 0 ? state.view - state.start : -1; // never drop the video/photo open in the viewer
		const top = topbarHeight(), vh = window.innerHeight;
		if (side === 'top') {
			let above = 0; // tiles lying completely above the viewport
			while (above < state.els.length && state.els[above].getBoundingClientRect().bottom < top) above++;
			let k = Math.min(Math.ceil(excess / cols) * cols, state.items.length - cols, Math.floor(above / cols) * cols);
			if (inView >= 0) k = Math.min(k, Math.floor(inView / cols) * cols);
			if (k <= 0) return;
			for (let i = 0; i < k; i++) state.els[i].remove();
			state.els.splice(0, k);
			state.items.splice(0, k);
			state.start += k;
		} else {
			let below = 0; // tiles lying completely below the viewport
			for (let i = state.els.length - 1; i >= 0 && state.els[i].getBoundingClientRect().top > vh; i--) below++;
			let k = Math.min(excess, state.items.length - cols, below);
			if (inView >= 0) k = Math.min(k, state.items.length - 1 - inView);
			if (k <= 0) return;
			for (let i = state.els.length - k; i < state.els.length; i++) state.els[i].remove();
			state.els.splice(-k);
			state.items.splice(-k);
		}
	}

	/** (Re)starts from the first rows of the current results. Called whenever the filters, sort or settings change. */
	async function loadItems() {
		const req = ++state.req;
		const sig = query().toString();
		if (sig !== state.lastSig) { // the filters / search / sort changed: the last watched file no longer belongs to this list
			state.lastSig = sig;
			forgetLast();
		}
		state.selected.clear();
		state.lastClicked = -1;
		setGridBusy(true);
		try {
			const d = await fetchRange(0, settings.pageSize);
			if (req !== state.req) return; // a newer change superseded this request
			state.items = d.items;
			state.start = 0;
			state.total = d.total;
			buildDom();
			window.scrollTo(0, 0);
			scrollState.lastY = 0;
			renderStatus();
			updateBulk();
			afterRender();
		} catch (e) {
			if (req === state.req) toast(e.message, true);
		} finally {
			if (req === state.req) setGridBusy(false);
		}
	}

	/**
	 * Re-reads the rows now on screen after an edit, delete or tag change, without jumping: same scroll position, same
	 * selection. `gone` are ids that were just removed, so they leave the selection. Use loadItems() for a new search.
	 */
	async function refreshInPlace(gone) {
		(gone || []).forEach((id) => state.selected.delete(id));
		if (!state.els.length) return loadItems();
		const req = ++state.req;
		const anchor = captureAnchor();
		try {
			const d = await fetchRange(state.start, Math.max(state.items.length, settings.pageSize));
			if (req !== state.req) return;
			if (!d.items.length) return loadItems();
			const still = new Set(d.items.map((x) => x.id));
			state.items.forEach((x) => { if (!still.has(x.id)) state.selected.delete(x.id); }); // rows that no longer match leave the selection
			state.total = d.total;
			state.items = d.items;
			buildDom();
			restoreAnchor(anchor);
			renderStatus();
			updateBulk();
			afterRender();
		} catch (e) {
			if (req === state.req) toast(e.message, true);
		}
	}

	/** Scrolled down to the end of the window: load the next rows below, drop rows from the top if over the limit. */
	async function loadMore() {
		if (state.winBusy || state.start + state.items.length >= state.total) return;
		if (columns() !== state.cols) return realign();
		state.winBusy = true;
		const req = state.req;
		try {
			const d = await fetchRange(state.start + state.items.length, settings.pageSize);
			if (req !== state.req) return;
			state.total = d.total;
			if (d.items.length) {
				const anchor = captureAnchor();
				const fresh = d.items.map((it) => makeTile(it));
				state.items.push(...d.items);
				state.els.push(...fresh);
				$('grid').insertBefore(fragmentOf(fresh), botSp);
				dropExcess('top');
				applySpacers();
				restoreAnchor(anchor);
			} else {
				applySpacers(); // the list got shorter meanwhile
			}
			renderStatus();
			updateBulk();
		} catch (e) {
			toast(e.message, true);
		} finally {
			state.winBusy = false;
			afterRender();
		}
	}

	/** Scrolled up to the start of the window: load the previous rows above, drop rows from the bottom if over the limit. */
	async function loadPrev() {
		if (state.winBusy || state.start <= 0) return;
		if (columns() !== state.cols) return realign();
		state.winBusy = true;
		const req = state.req;
		try {
			const m = Math.min(state.start, Math.ceil(settings.pageSize / state.cols) * state.cols); // whole rows
			const d = await fetchRange(state.start - m, m);
			if (req !== state.req) return;
			state.total = d.total;
			if (d.items.length !== m) { // the list changed under us: the row alignment can't be trusted, so re-window
				await rewindowRun(state.start, captureAnchor(), req);
				return;
			}
			const anchor = captureAnchor();
			const fresh = d.items.map((it) => makeTile(it));
			state.items.unshift(...d.items);
			state.els.unshift(...fresh);
			$('grid').insertBefore(fragmentOf(fresh), topSp.nextSibling);
			state.start -= m;
			applySpacers();
			restoreAnchor(anchor); // first put what you were looking at back where it was ...
			dropExcess('bottom'); // ... then drop only what is really below the screen
			applySpacers();
			renderStatus();
			updateBulk();
		} catch (e) {
			toast(e.message, true);
		} finally {
			state.winBusy = false;
			afterRender();
		}
	}

	function fragmentOf(els) {
		const f = document.createDocumentFragment();
		els.forEach((e) => f.append(e));
		return f;
	}

	/** Builds a fresh window around list position `target` (jumped there with the scrollbar, End/Home, or a resize). */
	async function rewindowRun(target, anchor, req) {
		state.cols = columns();
		const max = windowMax();
		const winStart = Math.max(0, Math.floor((target - Math.floor(max / 2)) / state.cols) * state.cols);
		const d = await fetchRange(winStart, max);
		if (req !== state.req) return;
		state.total = d.total;
		if (!d.items.length && d.total > 0) { loadItems(); return; } // fell off the end of a shrunken list
		state.items = d.items;
		state.start = winStart;
		buildDom();
		restoreAnchor(anchor);
		renderStatus();
		updateBulk();
	}

	async function rewindow(target, anchor) {
		if (state.winBusy) return;
		state.winBusy = true;
		$('grid-loader').hidden = false;
		try {
			await rewindowRun(target, anchor, state.req);
		} catch (e) {
			toast(e.message, true);
		} finally {
			state.winBusy = false;
			$('grid-loader').hidden = true;
			afterRender();
		}
	}

	/** After the window width changed: same columns = just re-measure; different columns = rows must be re-cut. */
	async function realign() {
		if (!state.els.length || state.winBusy) return;
		const anchor = captureAnchor();
		if (columns() === state.cols) {
			measure();
			applySpacers();
			restoreAnchor(anchor);
			return;
		}
		const abs = anchor ? state.start + state.items.findIndex((x) => x.id === anchor.id) : state.start;
		await rewindow(abs, anchor);
	}

	/** List position of the row in the middle of the viewport (from the scroll position alone; works over the spacers). */
	function indexAtViewportCenter() {
		const gridTop = $('grid').getBoundingClientRect().top + window.scrollY;
		const row = Math.floor((window.scrollY + window.innerHeight / 2 - gridTop) / state.pitch);
		return Math.min(state.total - 1, Math.max(0, row * state.cols));
	}

	/**
	 * Decides whether the window must move. `dir` is the scroll direction (>0 down, <0 up, 0 = no scrolling, just
	 * re-check). Only the direction being scrolled loads, which is what stops the window ping-ponging at the edges.
	 */
	function checkWindow(dir) {
		if (state.winBusy || !state.els.length || state.pitch <= 0) return;
		if (!$('viewer').hidden || !$('picker').hidden || !$('del').hidden || !$('settings').hidden) return;
		const vh = window.innerHeight, top = topbarHeight();
		const first = state.els[0].getBoundingClientRect();
		const last = state.els[state.els.length - 1].getBoundingClientRect();
		if (settings.whole && (last.bottom < top || first.top > vh)) { // the viewport is over a spacer: nothing to see there, re-window
			rewindow(indexAtViewportCenter());
			return;
		}
		if (dir >= 0 && state.start + state.items.length < state.total && last.bottom < vh + MARGIN) loadMore();
		else if (dir < 0 && state.start > 0 && first.top > top - MARGIN) loadPrev();
		// At the very top of a page that has earlier files, scrolling can't produce another scroll event, so don't wait for one.
		else if (!settings.whole && state.start > 0 && window.scrollY < 5) loadPrev();
	}

	/** Home key in "loaded files only" mode: cut a window at the very first files (the selection is kept) and go to the top. */
	async function jumpToStart() {
		await rewindow(0);
		window.scrollTo(0, 0);
		scrollState.lastY = 0;
	}

	/** End key in "loaded files only" mode: cut a window around the last files and go to the bottom of it. */
	async function jumpToEnd() {
		await rewindow(state.total - 1);
		window.scrollTo(0, document.documentElement.scrollHeight);
		scrollState.lastY = window.scrollY;
	}

	/** After anything that changed the tiles: re-check (e.g. a tall window can need another page to fill the screen). */
	function afterRender() {
		requestAnimationFrame(() => checkWindow(0));
	}

	function onScroll() {
		if (scrollState.ticking) return;
		scrollState.ticking = true;
		requestAnimationFrame(() => {
			scrollState.ticking = false;
			const y = window.scrollY;
			const dir = y - scrollState.lastY;
			scrollState.lastY = y;
			checkWindow(dir);
		});
	}

	const thumbUrl = (id, i) => 'api/thumb.php?id=' + id + '&n=' + i;

	/**
	 * Fills a video's thumb box with its preview frames. Moving the mouse across the tile scrubs through
	 * them left-to-right (like a timeline); a bar shows the position and the badge shows the time.
	 * Only the cover frame is loaded until the first hover, so a big grid stays light.
	 */
	function attachScrub(box, item, badge) {
		const times = item.thumbs;
		const n = times.length;
		const cover = Math.min(n - 1, Math.floor(n * 0.3)); // ~30% in: usually past intros/black frames
		const total = item.duration ? formatDuration(item.duration) : '';
		const restingBadge = badge ? badge.textContent : '';
		const fill = el('i');
		const frames = new Array(n);
		const frame = (i) => {
			if (!frames[i]) {
				frames[i] = el('img', { src: thumbUrl(item.id, i), alt: '', draggable: false, onerror: (e) => e.target.classList.add('broken') });
				box.insertBefore(frames[i], box.firstChild);
			}
			return frames[i];
		};
		let current = cover;
		const show = (i) => {
			if (i === current) return;
			frames[current].classList.remove('on');
			frame(i).classList.add('on');
			current = i;
		};

		box.classList.add('frames');
		frame(cover).classList.add('on');
		frames[cover].loading = 'lazy';
		box.append(el('div', { className: 'scrub' }, fill));

		box.addEventListener('mouseenter', () => { for (let i = 0; i < n; i++) frame(i); }); // preload the rest
		box.addEventListener('mousemove', (e) => {
			const r = box.getBoundingClientRect();
			const i = Math.min(n - 1, Math.floor(Math.max(0, Math.min(0.999, (e.clientX - r.left) / r.width)) * n));
			show(i);
			fill.style.width = ((i + 1) / n * 100) + '%';
			if (badge) badge.textContent = formatDuration(times[i]) + (total ? ' / ' + total : '');
		});
		box.addEventListener('mouseleave', () => {
			show(cover);
			fill.style.width = '0';
			if (badge) badge.textContent = restingBadge;
		});
	}

	const indexOf = (item) => state.items.findIndex((x) => x.id === item.id); // position in the window (it shifts as the window slides)

	/** Short quality label from the shorter side, so portrait videos are named like landscape ones. */
	function qualityLabel(w, h) {
		const side = Math.min(w, h);
		return side >= 2160 ? '4K' : side >= 1440 ? '1440p' : side >= 1080 ? '1080p' : side >= 720 ? '720p' : side >= 480 ? '480p' : 'SD';
	}

	/** Labels on a tile: file type top left, resolution (and video quality) top right, duration bottom left, date added and size bottom right, file name along the bottom. */
	function tileCorners(item) {
		const known = item.width && item.height;
		const res = known ? [item.width + '×' + item.height, item.type === 'video' ? qualityLabel(item.width, item.height) : ''].filter(Boolean).join(' · ') : '';
		const when = [item.added_at ? item.added_at.slice(0, 10) : '', formatSize(item.size)].filter(Boolean).join(' · ');
		return [
			el('span', { className: 'corner tl', title: 'File type' }, item.ext.toUpperCase()),
			res ? el('span', { className: 'corner tr', title: 'Resolution' }, res) : null,
			el('span', { className: 'corner br', title: 'Date added and file size' }, when),
			el('div', { className: 'cap-in' }, item.name)];
	}

	/** The round play button at the right centre of a video card: opens the video in the player chosen in Settings. */
	function quickPlayButton(item) {
		return el('button', {
			className: 'quickplay', type: 'button', title: 'Play now', 'aria-label': 'Play ' + item.name,
			onclick: (e) => { e.stopPropagation(); quickPlay(item, e.currentTarget); },
			ondblclick: (e) => e.stopPropagation(),
		}, '▶');
	}

	function quickPlay(item, btn) {
		const want = BA.player.get().quick;
		const external = want === 'browser' ? null : players.find((p) => p.key === want) || players[0]; // a player that is not on this PC falls back to the first one
		if (!external) {
			window.open('play/?id=' + item.id, '_blank', 'noopener');
			return;
		}
		playNow([item.id], external, btn);
	}

	function makeTile(item) {
		const box = el('div', { className: 'thumb' });
		let badge = null;
		if (item.type === 'image') {
			box.append(el('img', { src: 'api/thumb.php?id=' + item.id, loading: 'lazy', alt: '', draggable: false, onerror: (e) => e.target.classList.add('broken') }));
		} else {
			badge = item.duration ? el('span', { className: 'badge' }, formatDuration(item.duration)) : null;
			if (item.thumbs.length) {
				attachScrub(box, item, badge);
			} else {
				box.append(el('div', { className: 'vph' }, el('span', { className: 'vicon' }, '▶'), el('span', {}, item.thumb_status === 2 ? 'Preview failed' : 'No preview yet')));
			}
		}
		box.append(
			el('input', { type: 'checkbox', className: 'sel', title: 'Select (shift-click for a range)', onclick: (e) => { e.stopPropagation(); onSelect(indexOf(item), e.shiftKey, e.target.checked); } }),
			...tileCorners(item),
			badge,
			item.type === 'video' && !item.is_missing ? quickPlayButton(item) : null,
			item.is_missing ? el('span', { className: 'badge warn' }, 'Missing') : null,
			el('span', { className: 'fav-badge', title: 'Favourite' }, '♥'));
		const tile = el('div', {
			className: 'tile' + (item.is_missing ? ' missing' : '') + (item.is_favorite ? ' fav' : ''), title: item.name,
			// "select mode": while anything is selected, a click on a tile ticks / unticks it (shift = range) instead of opening it;
			// double-click still opens it (its two clicks cancel out)
			onclick: (e) => {
				if (state.selected.size === 0) return openViewer(state.start + indexOf(item));
				onSelect(indexOf(item), e.shiftKey, !state.selected.has(item.id));
			},
			ondblclick: () => { if (state.selected.size > 0) openViewer(state.start + indexOf(item)); },
		},
			box);
		if (state.selected.has(item.id)) { // a tile rebuilt while selected (window slid back, or refreshed)
			tile.classList.add('selected');
			tile.querySelector('.sel').checked = true;
		}
		if (state.lastId === item.id) markTile(tile, item);
		return tile;
	}

	/** Replaces a loaded item and its tile with fresh data from the server (keeps the selection). */
	function swapTile(fresh) {
		if (state.selected.has(fresh.id)) state.selected.set(fresh.id, fresh); // keep the selection's snapshot current
		const i = state.items.findIndex((x) => x.id === fresh.id);
		if (i < 0) return; // not in the window
		state.items[i] = fresh;
		const tile = makeTile(fresh);
		state.els[i].replaceWith(tile);
		state.els[i] = tile;
	}

	/** Re-fetches loaded videos that were waiting for previews and swaps their tiles in place. */
	async function refreshVideoTiles() {
		const waiting = state.items.filter((i) => i.type === 'video' && !i.thumbs.length && i.thumb_status !== 2 && !i.is_missing);
		if (!waiting.length) return;
		const d = await api(LIB + '?ids=' + waiting.slice(0, 200).map((i) => i.id).join(','));
		for (const fresh of d.items) {
			if (fresh.thumbs.length || fresh.thumb_status === 2) swapTile(fresh);
		}
		updateBulk();
	}

	/** For a selection run: swaps in the tiles of videos that finished (done or failed) and drops them from `waiting`. */
	async function refreshFinished(waiting) {
		const loaded = new Set(state.items.map((i) => i.id));
		for (const id of [...waiting]) if (!loaded.has(id)) waiting.delete(id); // not on screen: nothing to update
		const ids = [...waiting].slice(0, 200);
		if (!ids.length) return;
		const d = await api(LIB + '?ids=' + ids.join(','));
		for (const fresh of d.items) {
			if (fresh.thumb_status === 1 || fresh.thumb_status === 2) {
				swapTile(fresh);
				waiting.delete(fresh.id);
			}
		}
		updateBulk();
	}

	// ---------------------------------------------------------------- video preview generation

	const gen = { running: false, stop: false, stats: null, scope: null }; // scope = {total, left} while working on a selection

	function renderGen() {
		const s = gen.stats;
		const box = $('tb');
		const todo = s ? s.pending + s.running + s.failed : 0;
		const link = $('fb-prev');
		link.hidden = !s || todo === 0 || !!gen.scope;
		link.textContent = '\u2699 Previews (' + todo.toLocaleString() + ')';
		link.title = todo.toLocaleString() + ' videos have no hover preview yet. Open Library tools to make them.';
		box.hidden = !s || !gen.scope;
		if (box.hidden) return;
		const run = $('tb-run');
		const pct = gen.scope
			? Math.round(((gen.scope.total - gen.scope.left) / gen.scope.total) * 100)
			: (s.total ? Math.round((s.done / s.total) * 100) : 0);
		$('tb-bar').style.width = pct + '%';
		$('tb-progress').hidden = !s.ffmpeg;
		if (!s.ffmpeg) {
			$('tb-text').textContent = "ffmpeg was not found, so video previews can't be made. Run tools\\get-ffmpeg.ps1 (or start.bat and answer Yes), or set FFMPEG_PATH in config.local.php, then reload.";
			run.hidden = true;
			return;
		}
		$('tb-text').classList.toggle('spin', gen.running);
		$('tb-progress').classList.toggle('active', gen.running && !gen.stop);
		run.classList.toggle('spin', gen.running && !gen.stop); // (a spinner only - it must stay clickable as "Stop")
		$('tb-text').textContent = gen.scope
			? 'Selected videos: ' + (gen.scope.total - gen.scope.left) + ' of ' + gen.scope.total + ' done...'
			: s.done.toLocaleString() + ' of ' + s.total.toLocaleString() + ' videos have previews'
				+ (s.failed ? ' (' + s.failed + ' failed)' : '') + (gen.running ? ' - working...' : '');
		run.hidden = !gen.running;
		run.textContent = gen.running ? (gen.stop ? 'Stopping...' : 'Stop') : 'Generate previews (' + (s.pending + s.running).toLocaleString() + ')';
		run.disabled = gen.running && gen.stop;
		run.classList.toggle('primary', !gen.running);
	}

	async function loadGenStats() {
		try {
			gen.stats = await api(LIB + '?thumbs=status');
		} catch (e) { gen.stats = null; }
		renderGen();
	}

	async function toggleGen() {
		if (gen.running) { gen.stop = true; renderGen(); return; }
		gen.running = true;
		gen.stop = false;
		renderGen();
		try {
			while (!gen.stop) {
				const r = await api(LIB, { action: 'thumbs_run', seconds: 3 });
				gen.stats = r;
				renderGen();
				await refreshVideoTiles();
				if (r.run.processed === 0) break; // queue drained (or another worker holds the rest)
			}
		} catch (e) {
			toast(e.message, true);
		} finally {
			gen.running = false;
			gen.stop = false;
			await loadGenStats();
			refreshVideoTiles().catch(() => {});
		}
	}

	/**
	 * Makes previews for just these videos (the selection / the open video). Videos that already have
	 * previews are skipped unless `force` (regenerate). Same Stop button and progress panel as the full run.
	 */
	async function generateFor(videos, force) {
		if (gen.running) return toast('Preview generation is already running - stop it first.', true);
		if (!gen.stats || !gen.stats.ffmpeg) return toast('ffmpeg was not found - see Configuration -> Library tools.', true);
		gen.running = true;
		gen.stop = false;
		renderGen();
		updateBulk();
		let done = 0, failed = 0, total = 0;
		try {
			const q = await api(LIB, { action: 'thumbs_queue', ids: videos.map((v) => v.id), force: !!force });
			const ids = q.queued;
			const waiting = new Set(ids);
			total = ids.length;
			if (!total) {
				toast('Nothing to do - those videos already have previews.');
				return;
			}
			gen.scope = { total, left: total };
			gen.stats = q;
			renderGen();
			while (!gen.stop) {
				const r = await api(LIB, { action: 'thumbs_run', seconds: 3, ids });
				gen.stats = r;
				gen.scope.left = r.remaining;
				done += r.run.done;
				failed += r.run.failed;
				renderGen();
				await refreshFinished(waiting);
				if (r.remaining === 0 || r.run.processed === 0) break;
			}
			toast((gen.stop && done + failed < total ? 'Stopped: ' : '') + 'previews made for ' + done + ' of ' + total + ' video' + (total === 1 ? '' : 's')
				+ (failed ? ' (' + failed + ' failed)' : '') + '.', failed > 0);
		} catch (e) {
			toast(e.message, true);
		} finally {
			gen.running = false;
			gen.stop = false;
			gen.scope = null;
			await loadGenStats();
			updateBulk();
		}
	}

	// ---------------------------------------------------------------- selection + bulk

	/** Opens the Auto tag page in a new tab for some files. The new tab gets a copy of sessionStorage, so this tab keeps its filters. */
	function openAutoTag(kind, scope) {
		try { sessionStorage.setItem('pixel-library.autotag', JSON.stringify(scope)); } catch (e) { return toast('Too many files to hand over - filter instead of selecting.', true); }
		window.open('auto-tag/?scope=' + kind, '_blank');
	}

	function setSelected(i, on) { // i = position in the window
		const item = state.items[i];
		on ? state.selected.set(item.id, item) : state.selected.delete(item.id);
		const tile = state.els[i];
		if (tile) {
			tile.classList.toggle('selected', on);
			tile.querySelector('.sel').checked = on;
		}
	}

	function onSelect(index, shift, on) {
		const abs = state.start + index;
		if (shift && state.lastClicked >= 0) { // range: only the part of it that is in the window can be ticked
			const lo = Math.max(0, Math.min(state.lastClicked, abs) - state.start);
			const hi = Math.min(state.items.length - 1, Math.max(state.lastClicked, abs) - state.start);
			for (let i = lo; i <= hi; i++) setSelected(i, on);
		} else {
			setSelected(index, on);
		}
		state.lastClicked = abs;
		updateBulk();
	}
	function selectedVideos() {
		return [...state.selected.values()].filter((i) => i.type === 'video' && !i.is_missing);
	}

	function updateBulk() {
		const n = state.selected.size;
		$('bulkbar').hidden = n === 0;
		$('bulk-count').textContent = n + ' selected';
		// "Generate previews" for the selected videos: those without previews, or (if all have them) regenerate
		const vids = selectedVideos();
		const todo = vids.filter((v) => v.thumb_status !== 1);
		const btn = $('bulk-thumbs');
		btn.hidden = vids.length === 0 || !gen.stats || !gen.stats.ffmpeg;
		btn.textContent = todo.length ? 'Generate previews (' + todo.length + ')' : 'Regenerate previews (' + vids.length + ')';
		btn.disabled = gen.running;
		btn.classList.toggle('spin', gen.running);
		btn.title = gen.running ? 'Preview generation is already running' : 'Make hover previews for the selected videos only';
		renderBulkPlay();
	}

	function generateSelected() {
		const vids = selectedVideos();
		if (!vids.length) return;
		const todo = vids.filter((v) => v.thumb_status !== 1);
		if (todo.length) return generateFor(vids, false); // videos that already have previews are skipped
		if (!confirm('All ' + vids.length + ' selected video' + (vids.length === 1 ? ' has' : 's have') + ' previews already.\n\nRegenerate ' + (vids.length === 1 ? 'it' : 'them') + '?')) return;
		generateFor(vids, true);
	}

	function renderBulkCategories() {
		const sel = $('bulk-cat');
		const prev = sel.value;
		sel.replaceChildren(...state.categories.map((c) => el('option', { value: c.id }, c.name)));
		if (prev && state.categories.some((c) => String(c.id) === prev)) sel.value = prev;
		$('bulk-term').setAttribute('list', sel.value ? 'dl-' + sel.value : '');
	}

	function bulkTag(remove) {
		return withLoading($(remove ? 'bulk-unapply' : 'bulk-apply'), () => bulkTagRun(remove));
	}

	/**
	 * "beach, sunset, Actors: Jane Doe, Jane Roe" -> [{catId, name}, ...]. Names are separated by commas; a
	 * "Category:" in front of a name (only when it is a real category) switches to that category for it and
	 * for the names after it. Names without a prefix use the category picked in the bar.
	 */
	function parseTermList(text, defaultCatId) {
		const out = [];
		let catId = defaultCatId;
		for (const part of text.split(',')) {
			let name = part.trim();
			const colon = name.indexOf(':');
			if (colon > 0) {
				const cat = state.categories.find((c) => c.name.toLowerCase() === name.slice(0, colon).trim().toLowerCase());
				if (cat) { catId = cat.id; name = name.slice(colon + 1).trim(); }
			}
			if (name && !out.some((x) => x.catId === catId && x.name.toLowerCase() === name.toLowerCase())) out.push({ catId, name });
		}
		return out;
	}

	async function bulkTagRun(remove) {
		const list = parseTermList($('bulk-term').value, Number($('bulk-cat').value));
		if (!list.length || list.some((x) => !x.catId)) return toast('Choose a category and type one or more names (separated by commas) first.', true);
		const ids = [...state.selected.keys()];
		const catName = (id) => state.categories.find((c) => c.id === id).name;
		try {
			let done = list, missing = [];
			if (remove) {
				const found = list.map((x) => findTerm(x.catId, x.name));
				done = list.filter((x, i) => found[i]);
				missing = list.filter((x, i) => !found[i]).map((x) => '"' + x.name + '" (' + catName(x.catId) + ')');
				if (!done.length) return toast('Nothing to remove - not found: ' + missing.join(', ') + '.', true);
				await api(TAX, { action: 'unassign', media_ids: ids, term_ids: found.filter(Boolean).map((t) => t.id) });
			} else {
				const terms = {};
				list.forEach((x) => (terms[x.catId] = terms[x.catId] || []).push(x.name));
				await api(TAX, { action: 'assign_named', media_ids: ids, terms });
			}
			toast((remove ? 'Removed ' : 'Applied ') + done.map((x) => '"' + x.name + '"').join(', ') + (remove ? ' from ' : ' to ') + ids.length + ' file(s).'
				+ (missing.length ? ' Not found: ' + missing.join(', ') + '.' : ''), missing.length > 0);
			$('bulk-term').value = '';
			await loadTaxonomy();
			if (state.untagged || state.favorite || state.terms.size || state.notTerms.size) refreshInPlace(); // results may have changed
		} catch (e) { toast(e.message, true); }
	}

	async function removeFromLibrary(ids, btn) {
		const msg = 'Remove ' + ids.length + ' file' + (ids.length === 1 ? '' : 's') + ' from the library?\n\nThe files on your computer are NOT deleted - only their entries and tags in this app.';
		if (!confirm(msg)) return false;
		return withLoading(btn, async () => {
			try {
				await api(LIB, { action: 'remove', ids });
				toast('Removed ' + ids.length + ' from the library.');
				await Promise.all([refreshInPlace(ids), loadTaxonomy(), loadGenStats()]);
				return true;
			} catch (e) { toast(e.message, true); return false; }
		});
	}

	// ---------------------------------------------------------------- deleting files (they go to the Recycle Bin)

	const del = { onConfirm: null };

	/** Asks for confirmation (typing DELETE when more than one file), then runs onConfirm() with a spinner on the button. */
	function openDeleteDialog(items, onConfirm) {
		const n = items.length;
		const total = items.reduce((sum, i) => sum + (i.size || 0), 0);
		$('del-title').textContent = 'Move ' + (n === 1 ? 'this file' : n.toLocaleString() + ' files') + ' to the Recycle Bin?';
		$('del-body').replaceChildren(
			el('p', {}, el('strong', {}, n === 1 ? 'This file' : 'These ' + n.toLocaleString() + ' files'), ' will be moved to the Recycle Bin (' + formatSize(total) + '), so you can still restore ' + (n === 1 ? 'it' : 'them') + ' from there.'),
			el('ul', { className: 'del-list' },
				items.slice(0, 6).map((i) => el('li', {}, i.name)),
				n > 6 ? el('li', { className: 'muted' }, '...and ' + (n - 6).toLocaleString() + ' more') : null),
			el('p', { className: 'del-warn' }, 'Their library entries, tags and previews are removed. Emptying the Recycle Bin is what deletes them for good.'));
		const needPhrase = n > 1;
		$('del-phrase-wrap').hidden = !needPhrase;
		$('del-phrase').value = '';
		$('del-go').disabled = needPhrase;
		del.onConfirm = onConfirm;
		$('del').hidden = false;
		(needPhrase ? $('del-phrase') : $('del-cancel')).focus(); // Enter must never confirm by accident
	}

	function closeDeleteDialog() {
		$('del').hidden = true;
		del.onConfirm = null;
	}

	function deleteFromDisk(items) {
		if (!items.length) return;
		openDeleteDialog(items, async () => {
			const viewerOpen = !$('viewer').hidden;
			if (viewerOpen) stopStage(); // stop streaming the video so it isn't held open while we delete it
			let r;
			try {
				r = await api(LIB, { action: 'delete_files', ids: items.map((i) => i.id), confirm: 'DELETE' });
			} catch (e) {
				toast(e.message, true);
				if (viewerOpen && !$('viewer').hidden) showViewer();
				return;
			}
			const f = r.failed.length;
			let msg = r.deleted || r.already_gone
				? 'Moved ' + r.deleted + ' file' + (r.deleted === 1 ? '' : 's') + ' to the Recycle Bin' + (r.bytes ? ' (' + formatSize(r.bytes) + ')' : '')
				: 'Nothing was moved';
			if (r.already_gone) msg += '; ' + r.already_gone + ' were already gone (entries cleaned up)';
			if (f) msg += '. ' + f + ' could NOT be moved to the Recycle Bin and ' + (f === 1 ? 'was' : 'were') + ' kept: ' + r.failed.slice(0, 2).map((x) => x.name).join(', ') + (f > 2 ? ', ...' : '') + ' - ' + r.failed[0].reason;
			toast(msg, f > 0);
			if (viewerOpen && !$('viewer').hidden) (r.deleted || r.already_gone) ? closeViewer() : showViewer();
			// the dialog closes now; the grid refreshes behind it (not awaited: nothing more to confirm)
			Promise.all([refreshInPlace(items.map((i) => i.id)), loadTaxonomy(), loadGenStats()]).catch(() => {});
		});
	}

	// ---------------------------------------------------------------- viewer

	function openViewer(i) {
		state.view = i;
		state.dirty = false;
		$('viewer').hidden = false;
		document.body.classList.add('noscroll');
		showViewer();
	}

	/** The item open in the viewer. state.view is its position in the FULL list, so it survives the window sliding. */
	const viewItem = () => state.items[state.view - state.start];

	function closeViewer() {
		stopStage();
		$('viewer').hidden = true;
		document.body.classList.remove('noscroll');
		const tile = state.els[state.view - state.start];
		state.view = -1;
		if (state.dirty && (state.untagged || state.favorite || state.terms.size || state.notTerms.size)) refreshInPlace();
		else if (tile && tile.isConnected) { // the viewer may have moved the window: bring the last-viewed tile back into view
			const r = tile.getBoundingClientRect();
			if (r.top < topbarHeight() || r.bottom > window.innerHeight) {
				tile.scrollIntoView({ block: 'center' });
				scrollState.lastY = window.scrollY;
			}
		}
		state.dirty = false;
		markLast();
		afterRender();
	}

	// ---- last watched: after you close the viewer, the file you were on is highlighted in the grid until the filters change or the page reloads ----

	function markTile(tile, item) {
		tile.classList.add('last');
		tile.querySelector('.thumb').append(el('span', { className: 'badge last-tag' }, item.type === 'video' ? 'Last watched' : 'Last viewed'));
	}

	function forgetLast() {
		state.lastId = null;
		state.lastAbs = -1;
		document.querySelectorAll('.tile.last').forEach((t) => { t.classList.remove('last', 'pulse'); const b = t.querySelector('.last-tag'); if (b) b.remove(); });
		updateLastButton();
	}

	/** Puts the highlight on the tile of the last opened file (if its tile is in the window) and refreshes the button. */
	function markLast() {
		document.querySelectorAll('.tile.last').forEach((t) => { t.classList.remove('last', 'pulse'); const b = t.querySelector('.last-tag'); if (b) b.remove(); });
		const i = state.items.findIndex((x) => x.id === state.lastId);
		if (i >= 0 && state.els[i]) markTile(state.els[i], state.items[i]);
		updateLastButton();
	}

	function updateLastButton() {
		const b = $('btn-last');
		if (b) b.hidden = state.lastId === null;
	}

	/** Scrolls to the last watched file, cutting a new window around it if it is far away in the list. */
	async function goToLast() {
		if (state.lastId === null) return;
		let i = state.items.findIndex((x) => x.id === state.lastId);
		if (i < 0 && state.lastAbs >= 0) {
			await rewindow(state.lastAbs);
			i = state.items.findIndex((x) => x.id === state.lastId);
		}
		if (i < 0 || !state.els[i]) return toast('The last watched file is no longer in this list.', true);
		const tile = state.els[i];
		tile.scrollIntoView({ block: 'center' });
		scrollState.lastY = window.scrollY;
		markLast();
		tile.classList.add('pulse');
		setTimeout(() => tile.classList.remove('pulse'), 2600);
	}

	/** Shown instead of a video the browser cannot play: why, and what can be done about it. */
	function unplayable(item) {
		return el('div', { className: 'v-unplayable' },
			el('h3', {}, "This video can't be played in the browser"),
			el('p', { className: 'muted' }, 'Its format is not supported by browsers (or the file is no longer at its saved location). You can open it in your video player, or make an MP4 copy that the browser can play. The original is never changed.'),
			el('div', { className: 'set-foot' },
				el('button', { className: 'btn primary', type: 'button', onclick: () => BA.convertDialog([item]) }, 'Make a playable copy...'),
				el('button', { className: 'btn', type: 'button', onclick: (e) => quickPlay(item, e.currentTarget) }, 'Play in my player')));
	}

	/** The <video> of the viewer, set up from the player settings (Settings page): volume, mute, speed, autoplay, play-next. */
	/** A video's preview frames, shown before it plays. Clicking one plays from that moment. */
	function previewGrid(item, play) {
		const more = el('button', {
			className: 'btn small', type: 'button', disabled: item.thumbs.length >= 30 || !(gen.stats && gen.stats.ffmpeg),
			onclick: (e) => withLoading(e.currentTarget, async () => {
				try {
					await api(LIB, { action: 'thumbs_more', id: item.id });
					await refreshFinished(new Set([item.id]));
					if (viewItem() && viewItem().id === item.id && !$('viewer').hidden) showViewer();
				} catch (err) { toast(err.message, true); }
			}),
		}, 'More previews');
		// ---- marking: tick frames, choose a tag; the marks are kept by time, shown on the nearest preview ----
		const MARKS = 'api/frame_tags.php';
		const wanted = $('viewer').dataset.ai || 'tags';
		const category = state.categories.find((c) => c.name.toLowerCase() === wanted);
		const ticked = new Set();
		let marking = false;
		let marks = [];
		const rows = item.thumbs.map(() => el('div', { className: 'v-marks' }));
		const shots = item.thumbs.map((time, i) => el('button', {
			type: 'button', className: 'v-shot', title: 'Play from ' + formatDuration(time),
			onclick: (e) => {
				if (!marking) return play(time);
				if (ticked.has(i)) ticked.delete(i); else ticked.add(i);
				e.currentTarget.classList.toggle('on', ticked.has(i));
				draw();
			},
		}, el('img', { src: thumbUrl(item.id, i), alt: '' }), el('span', {}, formatDuration(time))));
		const select = el('select', { title: 'Tag shown in the ticked frames' },
			el('option', { value: '' }, 'Choose a tag...'),
			...(category ? [...category.terms].sort(byName) : []).map((t) => el('option', { value: t.id }, t.name)));
		const add = el('button', { className: 'btn small primary', type: 'button' }, 'Mark ticked frames');
		const tools = el('span', { className: 'v-mark-tools', hidden: true }, select, add);
		const toggle = el('button', { className: 'btn small', type: 'button' }, 'Mark frames');

		function draw() {
			add.disabled = !ticked.size || !select.value;
			for (const row of rows) row.replaceChildren();
			for (const m of marks) {
				let near = 0;
				item.thumbs.forEach((t, i) => { if (Math.abs(t - m.time) < Math.abs(item.thumbs[near] - m.time)) near = i; });
				rows[near].append(el('span', { className: 'chip' }, m.name, marking ? el('button', {
					type: 'button', title: 'Remove this mark (the tag stays on the video)', onclick: () => send({ action: 'remove', term_id: m.term_id, time: m.time }),
				}, '×') : null));
			}
		}
		async function send(body) {
			try {
				marks = (await api(MARKS, { ...body, media_id: item.id })).marks;
				draw();
				return true;
			} catch (e) { toast(e.message, true); return false; }
		}
		select.addEventListener('change', draw);
		add.addEventListener('click', () => withLoading(add, async () => {
			if (!await send({ action: 'add', term_id: Number(select.value), times: [...ticked].map((i) => item.thumbs[i]) })) return;
			ticked.clear();
			shots.forEach((s) => s.classList.remove('on'));
			state.dirty = true;
			if (viewItem() && viewItem().id === item.id) renderPanel(item.id); // the tag is now on the video
		}).finally(draw));
		toggle.addEventListener('click', () => {
			marking = !marking;
			toggle.textContent = marking ? 'Done marking' : 'Mark frames';
			tools.hidden = !marking;
			ticked.clear();
			shots.forEach((s, i) => { s.classList.remove('on'); s.title = marking ? 'Tick this frame' : 'Play from ' + formatDuration(item.thumbs[i]); });
			draw();
		});
		api(MARKS + '?media_id=' + item.id).then((d) => { marks = d.marks; draw(); }).catch((e) => toast(e.message, true));

		return el('div', { className: 'v-grid' },
			el('div', { className: 'v-grid-bar' },
				el('button', { className: 'btn small primary', type: 'button', onclick: () => play(0) }, 'Play video'),
				more, toggle, tools, el('span', { className: 'muted small' }, item.thumbs.length + ' previews')),
			el('div', { className: 'v-frames' }, ...shots.map((shot, i) => el('div', {}, shot, rows[i]))));
	}

	function playerVideo(item) {
		const ps = BA.player.get();
		const v = el('video', { src: 'api/file.php?id=' + item.id, controls: true, autoplay: ps.autoplay, playsInline: true });
		v.volume = ps.volume;
		v.muted = ps.muted;
		v.defaultPlaybackRate = ps.speed;
		v.playbackRate = ps.speed;
		// what you change inside the player becomes the new setting for every video (unless "update these" is switched off)
		v.addEventListener('volumechange', () => { if (BA.player.get().remember) BA.player.save({ volume: v.volume, muted: v.muted }); });
		v.addEventListener('ratechange', () => { if (BA.player.get().remember) BA.player.save({ speed: v.playbackRate }); });
		// the browser cannot decode this file: say so, and offer a playable copy (or the player installed on this PC)
		v.addEventListener('error', () => v.replaceWith(unplayable(item)));
		v.addEventListener('ended', () => { if (BA.player.get().autoNext && state.view >= 0 && state.view < state.total - 1) stepViewer(1, true); });
		return v;
	}

	function stopStage() {
		const stage = $('v-stage');
		const v = stage.querySelector('video');
		if (v) { v.pause(); v.removeAttribute('src'); v.load(); }
		stage.classList.remove('loading');
		stage.replaceChildren();
	}

	async function stepViewer(delta, playNow) {
		const next = state.view + delta;
		if (next < 0 || next >= state.total) return;
		if (next >= state.start + state.items.length) await loadMore(); // walked off the end of the window: slide it
		else if (next < state.start) await loadPrev();
		if (!state.items[next - state.start]) return; // (a load was already in flight: press again)
		state.view = next;
		showViewer(playNow);
	}
	function showViewer(playNow) {
		const item = viewItem();
		if (!item) return closeViewer();
		state.lastId = item.id; // whatever the viewer shows last is the "last watched" file
		state.lastAbs = state.view;
		stopStage();
		const missing = () => el('div', { className: 'v-missing' }, 'This file is no longer at its saved location.');
		let media;
		if (item.is_missing) media = missing();
		else if (item.type === 'image') media = el('img', { src: 'api/file.php?id=' + item.id, alt: item.name, onerror: (e) => e.target.replaceWith(missing()) });
		else if (item.thumbs.length && playNow !== true) {
			media = previewGrid(item, (at) => {
				stopStage();
				const v = playerVideo(item);
				v.autoplay = true;
				v.addEventListener('loadedmetadata', () => { v.currentTime = at; }, { once: true });
				$('v-stage').append(v);
			});
		} else media = playerVideo(item);
		$('v-stage').append(media);
		if (!item.is_missing && media.tagName !== 'DIV') { // spinner until the image / first video frame has arrived (big videos take a moment)
			const stage = $('v-stage');
			const loaded = () => stage.classList.remove('loading');
			stage.classList.add('loading');
			media.addEventListener(item.type === 'image' ? 'load' : 'loadeddata', loaded);
			media.addEventListener('error', loaded);
		}
		$('v-prev').disabled = state.view === 0;
		$('v-next').disabled = state.view >= state.total - 1;
		renderPanel(item.id);
	}

	async function renderPanel(id) {
		const panel = $('v-panel');
		panel.replaceChildren(el('p', { className: 'muted spin' }, 'Loading...'));
		let d;
		try {
			d = (await api(LIB + '?id=' + id)).item;
		} catch (e) {
			panel.replaceChildren(el('p', { className: 'error-text' }, e.message));
			return;
		}
		if (!viewItem() || viewItem().id !== id) return; // user already moved on

		const listItem = viewItem();
		let terms = d.terms;

		// ---- tags: adding / removing one redraws only the chips (the rest of the panel, and what you are typing, stays put) ----
		const chipBoxes = new Map(); // category id -> its chips element
		const drawChips = () => {
			for (const cat of state.categories) {
				const box = chipBoxes.get(cat.id);
				if (box) box.replaceChildren(...terms.filter((t) => t.category_id === cat.id).map(chip));
			}
		};
		const refresh = async () => {
			state.dirty = true;
			const [fresh] = await Promise.all([api(LIB + '?id=' + id), loadTaxonomy()]);
			terms = fresh.item.terms;
			if (viewItem() && viewItem().id === id) drawChips();
		};
		const chip = (t) => {
			const info = termById.get(t.id) || {};
			return el('span', { className: 'chip' + (info.photo ? ' has-face' : '') },
				el('a', { className: 'chip-link', href: 'index.php?term=' + t.id, title: 'Show the files with this tag' },
					info.photo ? faceEl(t.id, t.name, info.photo, 26) : null, t.name),
				el('button', {
					type: 'button', title: 'Remove', onclick: async () => {
						try { await api(TAX, { action: 'unassign', media_ids: [id], term_ids: [t.id] }); await refresh(); } catch (e) { toast(e.message, true); }
					},
				}, '×'));
		};
		const sections = state.categories.map((cat) => tagField(cat, id, () => terms, refresh, chipBoxes,
			listItem.type === 'video' && listItem.thumbs.length && cat.name.toLowerCase() === $('viewer').dataset.ai ? (box) => suggestButton(id, box) : null));
		sections.push(keywordField(id, d.keywords));
		drawChips();

		// ---- head: name, heart, facts, location ----
		const heart = el('button', { className: 'v-heart', type: 'button' });
		const paintHeart = () => {
			const on = !!listItem.is_favorite;
			heart.classList.toggle('on', on);
			heart.textContent = on ? '♥' : '♡';
			heart.title = on ? 'Favourite - click to remove' : 'Mark as favourite';
			heart.setAttribute('aria-pressed', on ? 'true' : 'false');
		};
		heart.onclick = async () => {
			const on = !listItem.is_favorite;
			heart.disabled = true;
			try {
				await api(LIB, { action: 'favorite', ids: [id], on });
				listItem.is_favorite = on;
				const i = indexOf(listItem);
				if (i >= 0 && state.els[i]) state.els[i].classList.toggle('fav', on); // the heart on the tile in the grid
				state.dirty = true; // "Favourites only" results may have changed
			} catch (e) { toast(e.message, true); }
			heart.disabled = false;
			paintHeart();
		};
		listItem.is_favorite = d.is_favorite;
		paintHeart();

		const facts = [d.type === 'video' ? 'Video' : 'Image', d.ext.toUpperCase(), d.duration ? formatDuration(d.duration) : null, d.width ? d.width + ' × ' + d.height : null, formatSize(d.size)].filter(Boolean);
		const dates = [d.file_mtime ? 'modified ' + d.file_mtime.slice(0, 10) : null, 'added ' + d.added_at.slice(0, 10)].filter(Boolean).join('  ·  ');

		const head = el('div', { className: 'v-head' },
			el('div', { className: 'v-title' }, el('h3', { className: 'v-name' }, d.name), heart),
			el('div', { className: 'v-facts' }, facts.map((f) => el('span', { className: 'v-fact' }, f))),
			el('div', { className: 'muted small' }, dates),
			el('div', { className: 'v-path' },
				el('code', { title: d.path }, d.path),
				el('div', { className: 'v-path-btns' },
					el('button', { className: 'btn small', type: 'button', onclick: () => copyText(d.path) }, 'Copy'),
					d.is_missing ? null : el('button', {
						className: 'btn small', type: 'button', title: 'Show the file in Explorer',
						onclick: (e) => withLoading(e.currentTarget, async () => { try { await api(LIB, { action: 'reveal', id }); } catch (err) { toast(err.message, true); } }),
					}, 'Open folder'))));

		// ---- foot (stays at the bottom while the tags scroll): play + playlist, then the risky actions behind "More" ----
		const hasFrames = !!(listItem && listItem.thumbs && listItem.thumbs.length);
		const plSelect = el('select', { className: 'v-pl', title: 'Playlist' });
		fillPlaylistSelect(plSelect);
		const plRow = el('div', { className: 'v-playlist' }, plSelect,
			el('button', { className: 'btn small', type: 'button', onclick: (e) => withLoading(e.currentTarget, () => addToPlaylist(plSelect.value, [id])) }, 'Add to playlist'));
		const videoButton = d.type === 'video' && !d.is_missing && gen.stats && gen.stats.ffmpeg
			? el('button', {
				className: 'btn small', type: 'button', disabled: gen.running,
				onclick: async (e) => {
					e.currentTarget.disabled = true;
					e.currentTarget.classList.add('loading'); // spinner (the panel re-renders when it finishes)
					await generateFor([listItem], hasFrames);
					if (viewItem() && viewItem().id === id) renderPanel(id);
				},
			}, hasFrames ? 'Regenerate previews' : 'Generate previews')
			: null;
		const playButtons = d.type === 'video' && !d.is_missing ? players.map((pl) => el('button', {
			className: 'btn small primary', type: 'button', title: 'Play this video now (nothing is saved to your playlists)',
			onclick: (e) => playNow([id], pl, e.currentTarget),
		}, 'Play in ' + pl.name)) : [];

		const foot = el('div', { className: 'v-foot' },
			playButtons.length ? el('div', { className: 'v-actions' }, ...playButtons) : null,
			plRow,
			videoButton ? el('div', { className: 'v-actions' }, videoButton) : null,
			el('details', { className: 'v-more' },
				el('summary', {}, 'More actions'),
				el('div', { className: 'v-actions v-danger' },
					el('button', { className: 'btn small danger', type: 'button', title: 'Takes it out of the library only - the file stays on your computer', onclick: async (e) => { if (await removeFromLibrary([id], e.currentTarget)) closeViewer(); } }, 'Remove from library'),
					el('button', { className: 'btn small danger', type: 'button', title: 'Moves the file to the Recycle Bin', onclick: () => deleteFromDisk([listItem]) }, 'Delete from disk'))));

		panel.replaceChildren(
			head,
			el('div', { className: 'v-body' },
				...sections,
				...(state.categories.length ? [] : [el('p', { className: 'muted small' }, 'Create categories on the Categories page to start labelling.')])),
			foot);

		if (state.focusCat !== null) {
			const box = panel.querySelector('input[data-cat="' + state.focusCat + '"]');
			if (box) box.focus();
			state.focusCat = null;
		}
	}

	async function copyText(text) {
		try { await navigator.clipboard.writeText(text); toast('Path copied.'); }
		catch (e) { toast('Could not copy - select the path and copy it manually.', true); }
	}

	// ---------------------------------------------------------------- add-files picker

	const picker = { path: '', parent: null, entries: [], truncated: false, selected: new Map() }; // selected: path -> isDir
	const LAST_KEY = 'browser-app.lastPath';

	function openPicker() {
		picker.selected.clear();
		$('picker').hidden = false;
		document.body.classList.add('noscroll');
		$('p-terms').replaceChildren(...state.categories.map((c) => el('label', {},
			el('span', {}, c.name),
			el('input', { type: 'text', list: 'dl-' + c.id, placeholder: 'comma separated', dataset: { cat: c.id }, maxLength: 500 }))));
		if (!state.categories.length) $('p-terms').append(el('p', { className: 'muted small' }, 'No categories yet.'));
		let last = '';
		try { last = localStorage.getItem(LAST_KEY) || ''; } catch (e) { /* storage unavailable */ }
		pickerGo(last, true);
		updatePickerSummary();
	}

	function closePicker() {
		$('picker').hidden = true;
		document.body.classList.remove('noscroll');
	}

	let pickerReq = 0;

	async function pickerGo(path, quiet) {
		const mine = ++pickerReq;
		$('p-list').classList.add('busy'); // dims the list + spinner while the folder is read (big / slow folders)
		try {
			const d = await api('api/browse_folders.php?path=' + encodeURIComponent(path));
			Object.assign(picker, { path: d.path, parent: d.parent, entries: d.entries, truncated: d.truncated });
			try { localStorage.setItem(LAST_KEY, d.path); } catch (e) { /* ignore */ }
			renderPicker();
		} catch (e) {
			if (path !== '') { // fall back to the top level, e.g. when the remembered folder is gone
				if (!quiet) toast(e.message, true);
				return await pickerGo('', true);
			}
			toast(e.message, true);
		} finally {
			if (mine === pickerReq) $('p-list').classList.remove('busy'); // not if a newer navigation is still loading
		}
	}

	function renderPicker() {
		const list = $('p-list');
		list.replaceChildren();
		$('p-path').value = picker.path;
		$('p-up').disabled = picker.path === '';
		const atTop = picker.path === '';
		const files = picker.entries.filter((e) => !e.is_dir);

		if (files.length) {
			const all = files.every((f) => picker.selected.has(f.path));
			list.append(el('label', { className: 'prow head check' },
				el('input', {
					type: 'checkbox', checked: all, onchange: (e) => {
						for (const f of files) e.target.checked ? picker.selected.set(f.path, false) : picker.selected.delete(f.path);
						renderPicker(); updatePickerSummary();
					},
				}),
				el('span', {}, 'Select all ' + files.length + ' file' + (files.length === 1 ? '' : 's') + ' in this folder')));
		}

		for (const e of picker.entries) {
			const cb = atTop ? null : el('input', {
				type: 'checkbox', checked: picker.selected.has(e.path),
				onchange: (ev) => { ev.target.checked ? picker.selected.set(e.path, e.is_dir) : picker.selected.delete(e.path); updatePickerSummary(); },
			});
			const icon = e.is_dir ? '📁' : e.type === 'video' ? '🎬' : '🖼️';
			const name = e.is_dir
				? el('a', { href: '#', className: 'pname', onclick: (ev) => { ev.preventDefault(); pickerGo(e.path); } }, e.name)
				: el('span', { className: 'pname' }, e.name);
			list.append(el('div', { className: 'prow ' + (e.is_dir ? 'dir' : 'file') }, cb, el('span', { className: 'picon' }, icon), name, e.is_dir ? null : el('span', { className: 'psize' }, formatSize(e.size))));
		}
		if (!picker.entries.length) list.append(el('p', { className: 'muted pad' }, atTop ? 'No drives found.' : 'No sub-folders or supported media files here.'));
		if (picker.truncated) list.append(el('p', { className: 'muted pad' }, 'Only the first entries are shown - type a more specific path to narrow down.'));
		list.scrollTop = 0;
	}

	function updatePickerSummary() {
		let files = 0, folders = 0;
		picker.selected.forEach((isDir) => (isDir ? folders++ : files++));
		const parts = [];
		if (files) parts.push(files + ' file' + (files === 1 ? '' : 's'));
		if (folders) parts.push(folders + ' folder' + (folders === 1 ? '' : 's'));
		$('p-summary').textContent = parts.length ? parts.join(' + ') + ' selected' : 'Nothing selected';
		$('p-add').disabled = picker.selected.size === 0;
	}

	async function pickerAdd() {
		const files = [], folders = [];
		picker.selected.forEach((isDir, path) => (isDir ? folders : files).push(path));
		const terms = {};
		$('p-terms').querySelectorAll('input[data-cat]').forEach((inp) => {
			const names = inp.value.split(',').map((s) => s.trim()).filter(Boolean);
			if (names.length) terms[inp.dataset.cat] = names;
		});
		const btn = $('p-add');
		btn.disabled = true;
		btn.classList.add('loading');
		btn.textContent = 'Adding...';
		try {
			const r = await api(LIB, { action: 'add', files, folders, recursive: $('p-recursive').checked, terms });
			const bits = [r.added + ' added'];
			if (r.existing) bits.push(r.existing + ' already in the library');
			if (r.skipped.length) bits.push(r.skipped.length + ' skipped (' + r.skipped[0].reason.toLowerCase() + ')');
			if (r.truncated) bits.push('stopped at the per-request limit - add the folder again to continue');
			const ok = r.added + r.existing > 0;
			toast(bits.join(', ') + '.', !ok || r.truncated);
			if (ok) {
				closePicker();
				await Promise.all([loadItems(true), loadTaxonomy(), loadGenStats()]);
			}
		} catch (e) {
			toast(e.message, true);
		} finally {
			btn.classList.remove('loading');
			btn.textContent = 'Add to library';
			updatePickerSummary();
		}
	}

	// ---------------------------------------------------------------- display settings dialog

	function updateSettingsNote() {
		const p = clampInt($('set-page').value, 10, 200, 50);
		const m = parseInt($('set-max').value, 10);
		$('set-note').textContent = m < 2 * p
			? 'The most shown at once must be at least 2 x the per-scroll number, so it will be set to ' + (2 * p) + '.'
			: 'Each scroll adds ' + p + ' files. Once more than ' + m + ' would be on the page, the ones furthest from where you are are dropped (they reload when you scroll back). A tall screen always keeps enough files to fill it.';
	}

	function openSettings() {
		$('set-page').value = settings.pageSize;
		$('set-max').value = settings.maxShown;
		$('set-whole').checked = settings.whole;
		$('cols').value = String(settings.cols);
		updateSettingsNote();
		$('settings').hidden = false;
		$('set-page').focus();
	}

	function closeSettings() {
		$('settings').hidden = true;
		afterRender();
	}

	function saveSettings() {
		settings = normalizeSettings({ pageSize: $('set-page').value, maxShown: $('set-max').value, whole: $('set-whole').checked, cols: parseInt($('cols').value, 10) });
		try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings)); } catch (e) { /* not persisted, still applied */ }
		applyColumns();
		closeSettings();
		toast('Display settings saved: ' + settings.pageSize + ' per scroll, up to ' + settings.maxShown + ' shown.');
		loadItems();
	}

	// ---------------------------------------------------------------- cards per row

	/** Auto = as many as fit (CSS auto-fill). Otherwise exactly N equal columns; only the layout changes, not how many files load. */
	function applyColumns() {
		$('grid').style.gridTemplateColumns = settings.cols ? 'repeat(' + settings.cols + ', minmax(0, 1fr))' : '';
		$('cols').value = String(settings.cols);
	}

	async function applyUrlFilters() {
		const p = new URLSearchParams(location.search);
		for (const v of (p.get('term') || p.get('terms') || '').split(',')) {
			if (Number(v) > 0) state.terms.add(Number(v));
		}
	}

	// ---------------------------------------------------------------- video length filter

	function applyCustomDuration() {
		const lo = $('f-dmin').value, hi = $('f-dmax').value;
		state.dmin = lo === '' ? '' : String(Math.max(0, Number(lo)) * 60); // the boxes are minutes, the server wants seconds
		state.dmax = hi === '' ? '' : String(Math.max(0, Number(hi)) * 60);
		filtersChanged();
	}

	// ---------------------------------------------------------------- the viewer's tag boxes
	//
	// Enter, a comma or leaving the box only lists a name as "waiting"; nothing is saved until you press Save, and only the
	// ticked names are. Waiting names are kept per file (until the page is reloaded), so changing file does not lose them.

	const waitingTags = new Map(); // "file id:category id" -> Map(lower-case name -> {name, on})
	const KEY = 'api/keywords.php';
	const SUGGEST_AFTER = 500; // ms without typing before suggestions are looked up
	const SUGGEST_MAX = 8;

	/** A category's box: names are its tags. */
	function tagField(cat, id, fileTerms, refresh, chipBoxes, extra) {
		const current = () => state.categories.find((c) => c.id === cat.id) || cat; // the tag list is reloaded after a save
		const chips = el('div', { className: 'chips' });
		chipBoxes.set(cat.id, chips);
		return waitingField({
			key: id + ':' + cat.id, title: cat.name, noun: 'tag', chips, dataset: { cat: cat.id }, extra,
			onFile: (lower) => fileTerms().some((t) => t.category_id === cat.id && t.name.toLowerCase() === lower),
			known: (lower) => current().terms.find((t) => t.name.toLowerCase() === lower),
			markNew: true,
			suggest: (q) => {
				const rank = (t) => (t.name.toLowerCase().startsWith(q) ? 0 : 1);
				return current().terms.filter((t) => t.name.toLowerCase().includes(q)).sort((a, b) => rank(a) - rank(b) || byName(a, b));
			},
			save: async (names) => {
				await api(TAX, { action: 'assign_named', media_ids: [id], terms: { [cat.id]: names } });
				await refresh();
			},
		});
	}

	const aiSuggested = new Map(); // file id -> lower-case names the model has proposed (until the page is reloaded)

	/**
	 * Asks the local model about the video's preview frames; what it finds is only listed as waiting. Asking again drops
	 * the unticked ones and looks for tags it has not proposed yet.
	 */
	function suggestButton(id, box) {
		const label = () => (aiSuggested.has(id) ? 'Try again (AI)' : 'Suggest tags (AI)');
		const button = el('button', { className: 'btn small ai-suggest', type: 'button' }, label());
		button.addEventListener('click', () => withLoading(button, async () => {
			const seen = aiSuggested.get(id) || new Set();
			const again = seen.size > 0;
			const rejected = [...seen].filter((name) => !box.onFile(name) && !(box.waiting.get(name) || {}).on);
			for (const name of rejected) box.waiting.delete(name);
			box.draw();
			try {
				// your own classifier first (first click only); Qwen then covers the tags it has not learned
				let skip = [];
				if (!again && $('viewer').dataset.classifier) {
					const c = await api('api/classifier.php', { action: 'suggest', media_id: id });
					skip = c.covered;
					aiSuggested.set(id, seen);
					for (const s of c.names) {
						seen.add(s.name.toLowerCase());
						box.queue(s.name, s.likely, { text: s.sure + '%', tip: 'From your classifier, strongest in the frame at ' + formatDuration(s.time) });
					}
					if (!$('viewer').dataset.qwen) {
						if (!c.names.length) toast('No matching tags found.');
						return;
					}
				}
				for (let tries = 0; tries < 120 && button.isConnected; tries++) {
					const r = await api('api/suggest_tags.php', { media_id: id, rejected: [...seen, ...skip], again });
					if (r.state === 'done') {
						aiSuggested.set(id, seen);
						for (const name of r.names) seen.add(name.toLowerCase());
						// second guesses, and Qwen's picks beside the classifier's, start unticked
						for (const name of r.names) box.queue(name, !again && !$('viewer').dataset.classifier, { text: 'Qwen', tip: 'From Qwen' });
						if (!r.names.length) toast(again ? 'No other matching tags found.' : 'No other tags found by Qwen.');
						return;
					}
					if (!tries) toast('Loading the model - the first time can take a few minutes.');
					await new Promise((resolve) => setTimeout(resolve, 5000));
				}
				if (button.isConnected) toast('The model did not start. See storage/ai.log.', true);
			} catch (e) { toast(e.message, true); }
		}).finally(() => { button.textContent = label(); }));
		const stop = el('button', { className: 'btn small', type: 'button', title: 'Unload the model and free the video memory' }, 'Stop model');
		stop.addEventListener('click', () => withLoading(stop, async () => {
			try { await api('api/ai_model.php', { action: 'stop' }); toast('Model stopped.'); } catch (e) { toast(e.message, true); }
		}));
		return el('div', { className: 'ai-actions' }, button, $('viewer').dataset.qwen ? stop : null);
	}

	/** The file's keywords: the same box, with its names looked up on the server. */
	function keywordField(id, first) {
		let have = first;
		const chips = el('div', { className: 'chips' });
		const reload = async () => {
			have = (await api(LIB + '?id=' + id)).item.keywords;
			draw();
		};
		const draw = () => chips.replaceChildren(...have.map((k) => el('span', { className: 'chip' }, k.name,
			el('button', {
				type: 'button', title: 'Remove', onclick: async () => {
					try { await api(KEY, { action: 'remove', media_id: id, keyword_id: k.id }); await reload(); } catch (e) { toast(e.message, true); }
				},
			}, '×'))));
		draw();
		return waitingField({
			key: id + ':keywords', title: 'Keywords', noun: 'keyword', chips, dataset: { keywords: '1' },
			onFile: (lower) => have.some((k) => k.name.toLowerCase() === lower),
			known: () => null,
			suggest: async (q) => (await api(KEY + '?q=' + encodeURIComponent(q))).keywords,
			save: async (names) => {
				await api(KEY, { action: 'add', media_id: id, names });
				await reload();
			},
		});
	}

	function waitingField(field) {
		const { key, chips, onFile } = field;
		if (!waitingTags.has(key)) waitingTags.set(key, new Map());
		const waiting = waitingTags.get(key);
		const list = el('div', { className: 'chips waiting' });
		const save = el('button', { className: 'btn small primary', type: 'button' });
		const discard = el('button', { className: 'btn small', type: 'button' }, 'Discard');
		const actions = el('div', { className: 'waiting-actions' }, save, discard);
		const menu = el('div', { className: 'suggest', hidden: true });
		const input = el('input', {
			type: 'text', autocomplete: 'off', placeholder: 'Add ' + field.title.toLowerCase() + ' (Enter)', dataset: field.dataset, maxLength: 100,
		});

		function draw() {
			list.replaceChildren(...[...waiting].map(([lower, w]) => {
				const isNew = field.markNew && !field.known(lower);
				const tip = w.on ? 'Will be saved - untick to leave it out' : 'Will not be saved';
				return el('label', { className: 'chip pick' + (w.on ? '' : ' off'), title: w.about ? w.about.tip + '. ' + tip : tip },
					el('input', { type: 'checkbox', checked: w.on, onchange: (e) => { w.on = e.target.checked; draw(); } }),
					w.name, isNew ? el('span', { className: 'muted small' }, 'new') : null,
					w.about ? el('span', { className: 'muted small' }, w.about.text) : null);
			}));
			const n = [...waiting.values()].filter((w) => w.on).length;
			list.hidden = actions.hidden = !waiting.size;
			save.textContent = 'Save ' + n + ' ' + field.noun + (n === 1 ? '' : 's');
			save.disabled = !n;
		}

		function queue(text, on = true, about = null) {
			for (const name of text.split(',').map((s) => s.trim()).filter(Boolean)) {
				const lower = name.toLowerCase();
				if (onFile(lower) || waiting.has(lower)) continue;
				const known = field.known(lower);
				waiting.set(lower, { name: known ? known.name : name, on, about });
			}
			draw();
		}

		const take = () => { // everything in the box goes to the waiting list
			const text = input.value;
			input.value = '';
			hide();
			queue(text);
		};

		// ---- suggestions: from the tags already loaded, only once typing has stopped ----
		let timer = null;
		let at = -1;
		const hide = () => { clearTimeout(timer); menu.hidden = true; menu.replaceChildren(); at = -1; };
		const choose = (name) => { input.value = ''; hide(); queue(name); input.focus(); };
		const suggest = async () => {
			const q = input.value.trim().toLowerCase();
			if (!q || !input.isConnected || document.activeElement !== input) return;
			let all;
			try { all = await field.suggest(q); } catch (e) { return; }
			if (input.value.trim().toLowerCase() !== q || document.activeElement !== input) return; // typed on while it was being looked up
			const found = all.filter((t) => !onFile(t.name.toLowerCase()) && !waiting.has(t.name.toLowerCase())).slice(0, SUGGEST_MAX);
			menu.replaceChildren(...found.map((t) => el('button', {
				type: 'button', tabIndex: -1,
				onmousedown: (e) => e.preventDefault(), // keeps the box focused, so what was typed is not queued as well
				onclick: () => choose(t.name),
			}, t.name, el('span', { className: 'muted small' }, t.count))));
			menu.hidden = !found.length;
			at = -1;
		};
		const move = (by) => {
			const rows = [...menu.children];
			at = (at + by + rows.length) % rows.length;
			rows.forEach((r, i) => r.classList.toggle('on', i === at));
			rows[at].scrollIntoView({ block: 'nearest' });
		};

		input.addEventListener('keydown', (e) => {
			if (!menu.hidden && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); e.stopPropagation(); move(e.key === 'ArrowDown' ? 1 : -1); }
			else if (!menu.hidden && e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); hide(); }
			else if (e.key === 'Enter') {
				e.preventDefault();
				if (!menu.hidden && at >= 0) menu.children[at].click(); else take();
			}
		});
		input.addEventListener('input', (e) => {
			hide();
			if (e.isComposing) return;
			const cut = input.value.lastIndexOf(',');
			if (cut >= 0) { // everything before the last comma is queued, what follows stays in the box
				const done = input.value.slice(0, cut);
				input.value = input.value.slice(cut + 1).trimStart();
				queue(done);
			}
			if (input.value.trim()) timer = setTimeout(suggest, SUGGEST_AFTER);
		});
		input.addEventListener('blur', take);

		save.addEventListener('mousedown', (e) => e.preventDefault()); // or leaving the box would move the button mid-click
		save.addEventListener('click', () => withLoading(save, async () => {
			take();
			const names = [...waiting.values()].filter((w) => w.on).map((w) => w.name);
			if (!names.length) return;
			try {
				await field.save(names);
				waiting.clear();
			} catch (e) { toast(e.message, true); }
			draw();
		}));
		discard.addEventListener('mousedown', (e) => e.preventDefault());
		discard.addEventListener('click', () => { input.value = ''; hide(); waiting.clear(); draw(); });

		draw();
		return el('div', { className: 'v-cat' }, el('h4', {}, field.title), chips, el('div', { className: 'suggest-wrap' }, input, menu), field.extra ? field.extra({ queue, waiting, draw, onFile }) : null, list, actions);
	}

	// ---------------------------------------------------------------- playlists (add files to one)

	let playlists = [];
	let players = []; // VLC / PotPlayer found on this PC

	async function loadPlaylists() {
		try {
			const d = await api('api/playlists.php');
			playlists = d.playlists;
			players = d.players;
		} catch (e) { playlists = []; players = []; }
		fillPlaylistSelect($('bulk-pl'));
		renderBulkPlay();
	}

	/** "Play now": the given files, in this order, straight into a player - via one temp playlist that the next "Play now" overwrites. */
	async function playNow(ids, player, btn) {
		return withLoading(btn, async () => {
			try {
				const r = await api('api/playlists.php', { action: 'play_files', media_ids: ids, player: player.key });
				toast('Opening ' + r.count + ' video' + (r.count === 1 ? '' : 's') + ' in ' + r.player + '...');
			} catch (e) { toast(e.message, true); }
		});
	}

	function renderBulkPlay() {
		const vids = selectedVideos();
		$('bulk-convert').hidden = !vids.length;
		$('bulk-play').replaceChildren(...(vids.length ? players.map((pl) => el('button', {
			className: 'btn small primary', type: 'button', title: 'Play the selected videos now, in the order you ticked them. Nothing is saved to your playlists.',
			onclick: (e) => playNow(vids.map((v) => v.id), pl, e.currentTarget),
		}, 'Play in ' + pl.name + (vids.length > 1 ? ' (' + vids.length + ')' : ''))) : []));
	}

	function fillPlaylistSelect(sel) {
		const prev = sel.value;
		sel.replaceChildren(...playlists.map((p) => el('option', { value: p.id }, p.name + ' (' + p.items + ')')), el('option', { value: 'new' }, '+ New playlist...'));
		if (prev && [...sel.options].some((o) => o.value === prev)) sel.value = prev;
	}

	/** Adds files to the chosen playlist (or asks for a name and creates one). `value` is a playlist id or 'new'. */
	async function addToPlaylist(value, ids) {
		if (!ids.length) return toast('Select some files first.', true);
		try {
			let id = Number(value), name = '';
			if (value === 'new' || !id) {
				name = (prompt('Name for the new playlist:') || '').trim();
				if (!name) return;
				id = (await api('api/playlists.php', { action: 'create', name })).id;
			}
			const r = await api('api/playlists.php', { action: 'add', id, media_ids: ids });
			const pl = (await api('api/playlists.php')).playlists;
			playlists = pl;
			fillPlaylistSelect($('bulk-pl'));
			$('bulk-pl').value = String(id);
			const target = pl.find((p) => p.id === id);
			toast('Added ' + r.added + ' to "' + (target ? target.name : name) + '"' + (r.added < ids.length ? ' (' + (ids.length - r.added) + ' were already in it)' : '') + '.');
		} catch (e) { toast(e.message, true); }
	}

	// ---------------------------------------------------------------- wiring

	function init() {
		$('q').addEventListener('input', debounce((e) => { state.q = e.target.value.trim(); filtersChanged(); }, 250));
		$('type').addEventListener('change', (e) => { state.type = e.target.value; filtersChanged(); });
		$('sort').addEventListener('change', (e) => { state.sort = e.target.value; loadItems(true); });
		$('f-dur').addEventListener('change', (e) => {
			const v = e.target.value;
			$('f-dur-custom').hidden = v !== 'custom';
			if (v === 'custom') { applyCustomDuration(); return; }
			const [lo, hi] = v ? v.split('-') : ['', ''];
			state.dmin = lo; state.dmax = hi;
			filtersChanged();
		});
		$('f-dmin').addEventListener('input', debounce(applyCustomDuration, 400));
		$('f-dmax').addEventListener('input', debounce(applyCustomDuration, 400));
		new ResizeObserver(() => document.documentElement.style.setProperty('--fbar-h', $('sbars').offsetHeight + 'px')).observe($('sbars'));
		$('fb-open').addEventListener('click', openPanel);
		$('fp-search').addEventListener('input', (e) => { panel.text = e.target.value; searchPanel(); });
		$('fp-scope').addEventListener('change', (e) => { panel.scope = e.target.value; applyScope(); });
		$('fb-clear').addEventListener('click', clearAll);
		$('fp-close').addEventListener('click', closePanel);
		$('fp-done').addEventListener('click', closePanel);
		$('fp-clear').addEventListener('click', clearAll);
		$('fpanel').addEventListener('click', (e) => { if (e.target === $('fpanel')) closePanel(); });
			$('bulk-pl-add').addEventListener('click', () => withLoading($('bulk-pl-add'), () => addToPlaylist($('bulk-pl').value, [...state.selected.keys()])));
		$('btn-last').addEventListener('click', goToLast);
		window.addEventListener('scroll', onScroll, { passive: true });
		window.addEventListener('resize', debounce(realign, 150));

		const TEXT_KEY = 'browser-app.cardtext';
		const showText = (on) => {
			$('grid').classList.toggle('no-text', !on);
			$('btn-text').textContent = on ? 'Hide text' : 'Show text';
			try { localStorage.setItem(TEXT_KEY, on ? '1' : '0'); } catch (e) { /* not persisted, still applied */ }
		};
		showText((() => { try { return localStorage.getItem(TEXT_KEY) !== '0'; } catch (e) { return true; } })());
		$('btn-text').addEventListener('click', () => showText($('grid').classList.contains('no-text')));
		$('btn-settings').addEventListener('click', openSettings);
		$('set-close').addEventListener('click', closeSettings);
		$('set-cancel').addEventListener('click', closeSettings);
		$('set-page').addEventListener('input', updateSettingsNote);
		$('set-max').addEventListener('input', updateSettingsNote);
		$('set-reset').addEventListener('click', () => { $('set-page').value = 50; $('set-max').value = 100; $('set-whole').checked = false; $('cols').value = '0'; updateSettingsNote(); });
		$('set-form').addEventListener('submit', (e) => { e.preventDefault(); saveSettings(); });

		$('bulk-all').addEventListener('click', () => { state.items.forEach((_, i) => setSelected(i, true)); updateBulk(); });
		$('bulk-none').addEventListener('click', () => { // clears EVERY selected file, also those whose tiles are off the page
			state.items.forEach((_, i) => setSelected(i, false));
			state.selected.clear();
			state.lastClicked = -1;
			updateBulk();
		});
		$('bulk-cat').addEventListener('change', (e) => $('bulk-term').setAttribute('list', 'dl-' + e.target.value));
		$('bulk-apply').addEventListener('click', () => bulkTag(false));
		$('bulk-unapply').addEventListener('click', () => bulkTag(true));
		$('bulk-term').addEventListener('keydown', (e) => { if (e.key === 'Enter') bulkTag(false); });
		$('bulk-thumbs').addEventListener('click', generateSelected);
		$('bulk-autotag').addEventListener('click', () => openAutoTag('selected', { ids: [...state.selected.keys()], category: Number($('bulk-cat').value) }));
		$('bulk-delete').addEventListener('click', () => removeFromLibrary([...state.selected.keys()], $('bulk-delete')));
		$('bulk-purge').addEventListener('click', () => deleteFromDisk([...state.selected.values()]));

		$('del-cancel').addEventListener('click', closeDeleteDialog);
		$('del-phrase').addEventListener('input', (e) => { $('del-go').disabled = e.target.value.trim() !== 'DELETE'; });
		$('del-phrase').addEventListener('keydown', (e) => { if (e.key === 'Enter' && !$('del-go').disabled) $('del-go').click(); });
		$('del-go').addEventListener('click', () => withLoading($('del-go'), async () => {
			if (!del.onConfirm) return;
			$('del-cancel').disabled = true;
			try { await del.onConfirm(); } finally { $('del-cancel').disabled = false; closeDeleteDialog(); }
		}));

		$('v-close').addEventListener('click', closeViewer);
		$('v-prev').addEventListener('click', () => stepViewer(-1));
		$('v-next').addEventListener('click', () => stepViewer(1));

		$('btn-add').addEventListener('click', openPicker);
		$('bulk-convert').addEventListener('click', () => BA.convertDialog(selectedVideos()));
		$('p-close').addEventListener('click', closePicker);
		$('p-cancel').addEventListener('click', closePicker);
		$('p-up').addEventListener('click', () => pickerGo(picker.parent || ''));
		$('p-roots').addEventListener('click', () => pickerGo(''));
		$('p-form').addEventListener('submit', (e) => { e.preventDefault(); pickerGo($('p-path').value.trim()); });
		$('p-add').addEventListener('click', pickerAdd);

		document.addEventListener('keydown', (e) => {
			const typing = /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName);
			if (!$('fpanel').hidden) { // the filters panel is modal: only it reacts
				if (e.key === 'Escape') closePanel();
				return;
			}
			if (!$('settings').hidden) { // the settings dialog is modal: only it reacts
				if (e.key === 'Escape') closeSettings();
				return;
			}
			if (!$('del').hidden) { // the deletion dialog is on top of everything: only it reacts
				if (e.key === 'Escape' && !$('del-cancel').disabled) closeDeleteDialog();
				return;
			}
			if (!settings.whole && !typing && (e.key === 'Home' || e.key === 'End') && $('viewer').hidden && $('picker').hidden && !e.ctrlKey && !e.altKey && !e.metaKey) {
				e.preventDefault(); // scrollbar only covers the loaded files, so Home / End must load the real first / last files
				if (e.key === 'Home') jumpToStart();
				else jumpToEnd();
				return;
			}
			if (e.key === 'Escape') {
				if (!$('picker').hidden) closePicker();
				else if (!$('viewer').hidden) closeViewer();
				else if (!typing && state.selected.size) $('bulk-none').click(); // Esc leaves select mode
			} else if (!$('viewer').hidden && !typing && e.target.tagName !== 'VIDEO') {
				if (e.key === 'ArrowLeft') stepViewer(-1);
				else if (e.key === 'ArrowRight') stepViewer(1);
			}
		});

		applyColumns();
		loadPlaylists();
		$('tb-run').addEventListener('click', toggleGen);
		loadGenStats();
		// links from the Actors page: index.php?term=ID  or  ?terms=1,2
		applyUrlFilters().finally(() => {
			loadTaxonomy().catch((e) => toast(e.message, true));
			loadItems(true);
		});
	}

	init();
})();
