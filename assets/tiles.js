/* Tile pages: home/ (one card per category) and tags/ (one card per tag, optionally of one category).
   A category opens its tags; a tag opens the library with that tag ticked. */
(function () {
	'use strict';

	const { api, el, toast, debounce, photoUrl, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const grid = $('b-grid');
	const view = grid.dataset.view;
	const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
	const plural = (n, one, many) => n.toLocaleString() + ' ' + (n === 1 ? one : many || one + 's');

	let categories = [];
	let termIndex = new Map(); // tag id -> { term, cat }
	let profileMax = 10; // how many profile tags make one star (system setting)
	const PL = 'api/playlists.php';
	let filterCats = {}; // tags page filter => categories it shows in (empty = all)
	let allPhoto = null; // picture of Home's "ALL" card
	let catId = 0; // tags page only: 0 = every category

	/** A steady colour per name, for cards without a photo. */
	function hue(name) {
		let h = 0;
		for (const ch of name) h = (h * 31 + ch.codePointAt(0)) % 360;
		return h;
	}

	function art(name, src) {
		if (src) return el('div', { className: 'b-art' }, el('img', { src, alt: '', loading: 'lazy', draggable: false }));
		return el('div', { className: 'b-art', style: { background: 'hsl(' + hue(name) + ', 35%, 26%)' } }, el('span', {}, [...name][0].toUpperCase()));
	}

	function card(href, name, src, ...lines) {
		return el('a', { className: 'b-card', href, title: name }, art(name, src),
			el('div', { className: 'b-text' },
				el('div', { className: 'b-name' }, name),
				lines.map((l) => l && el('div', { className: 'b-sub small' }, l))));
	}

	const pictureUrl = (c) => BA.categoryPicture(c.id, c.photo);

	// ---------------------------------------------------------------- the gear on each card, and the add button

	async function fetchAll() {
		const d = await api('api/taxonomy.php');
		categories = d.categories;
		allPhoto = d.all_photo;
		profileMax = d.profile_max;
		filterCats = d.filters;
		BA.setLabels(d.labels);
		applyLabels();
		termIndex = new Map(categories.flatMap((c) => c.terms.map((t) => [t.id, { term: t, cat: c }])));
	}

	/** The names chosen in Tag settings for bound and profile tags, on the Tags page's own controls. */
	function applyLabels() {
		const L = BA.labels, low = BA.lower;
		const set = (id, fn) => { const n = $(id); if (n) fn(n); };
		set('f-bound', (n) => { n.dataset.label = L.bound; n.title = 'Only tags that have all the ticked ' + low(L.bound); });
		set('f-corner', (n) => { n.dataset.label = L.corner; n.title = 'Only tags that have all the ticked ' + low(L.corner); });
		set('f-info5', (n) => { n.dataset.label = L.info5; n.title = 'Only tags that have all the ticked ' + low(L.info5); });
		set('f-info4', (n) => { n.dataset.label = L.info4; n.title = 'Only tags that have all the ticked ' + low(L.info4); });
		set('f-profile', (n) => { n.dataset.label = L.profile; n.title = 'Only tags that have all the ticked ' + low(L.profile); });
		set('set-bound-label', (n) => { n.textContent = L.bound + ' pictures per card'; });
		set('set-profile-label', (n) => { n.textContent = L.profile + ' pictures per card'; });
		set('set-corner-label', (n) => { n.textContent = L.corner + ' pictures per card'; });
		set('set-info4-label', (n) => { n.textContent = L.info4 + ' pictures per card'; });
	}

	function openEditor(id) {
		if (id === null && view === 'tags') { // a new tag goes into the category being shown
			$('e-cat').replaceChildren(...categories.map((c) => el('option', { value: c.id }, c.name)));
			if (catId) $('e-cat').value = String(catId);
		}
		$('edit').hidden = false;
		$('e-add').hidden = id !== null;
		if (id === null) {
			const noun = view === 'categories' ? 'category' : 'tag';
			$('e-title').textContent = 'Add ' + noun;
			$('e-list').replaceChildren();
			return $('e-new').focus();
		}
		(view === 'tags' ? BA.tagEditor : BA.categoryEditor)(id, $('e-list'), {
			changed: async () => { await fetchAll(); refreshFilters(); draw(true); },
			title: (text) => { $('e-title').textContent = text; },
			close: closeEditor,
		});
	}

	function closeEditor() {
		$('edit').hidden = true;
		if (view === 'tags') afterRender();
	}

	function setupEditor() {
		$('b-add').addEventListener('click', () => openEditor(null));
		if (view === 'tags') {
			$('i-close').addEventListener('click', closeInfo);
			$('info').addEventListener('click', (e) => { if (e.target === $('info')) closeInfo(); });
			document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && !$('info').hidden) closeInfo(); });
		}
		$('e-close').addEventListener('click', closeEditor);
		$('edit').addEventListener('click', (e) => { if (e.target === $('edit')) closeEditor(); });
		document.addEventListener('keydown', (e) => {
			if (e.key === 'Escape' && document.querySelectorAll('.modal:not([hidden])').length < 2) closeEditor(); // not while the bind dialog is on top
		});
		$('e-add').addEventListener('submit', async (e) => {
			e.preventDefault();
			const name = $('e-new').value.trim();
			if (!name) return;
			const category = view === 'categories';
			try {
				await api('api/taxonomy.php', category ? { action: 'category_add', name } : { action: 'term_add', category_id: Number($('e-cat').value), name });
				$('e-new').value = '';
				toast((category ? 'Category "' : 'Tag "') + name + '" added.');
				await fetchAll();
				draw(true);
			} catch (err) { toast(err.message, true); }
		});
	}

	/** The card is a link, so its gear (and info button) sit beside it (a button may not be inside a link). */
	function listIcon() {
		const ns = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		const path = document.createElementNS(ns, 'path');
		path.setAttribute('d', 'M3 6h12M3 12h8M3 18h8M14 12l7 4-7 4z');
		svg.append(path);
		return svg;
	}

	/** Play a tag's (or category's) videos now, or save them as a playlist. */
	async function openPlaylist(kind, id, name) {
		let ids, data;
		try {
			ids = (await api(PL, { action: 'videos_of', kind, id })).ids;
			data = await api(PL);
		} catch (e) { return toast(e.message, true); }
		if (!ids.length) return toast('No videos have ' + (kind === 'term' ? 'the tag "' : 'a tag of "') + name + '".', true);

		const overlay = el('div', { className: 'modal picker' });
		const close = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		const same = data.playlists.find((p) => p.name.toLowerCase() === name.toLowerCase());
		const target = el('select', { 'aria-label': 'Playlist' },
			same ? null : el('option', { value: 'new' }, 'New playlist "' + name + '"'),
			...data.playlists.map((p) => el('option', { value: p.id }, p.name + ' (' + p.items + ')')));
		if (same) target.value = String(same.id);
		const play = data.players.map((player) => el('button', {
			className: 'btn primary', type: 'button',
			onclick: (e) => withLoading(e.currentTarget, async () => {
				try {
					const r = await api(PL, { action: 'play_files', media_ids: ids, player: player.key });
					toast('Opening ' + plural(r.count, 'video') + ' in ' + r.player + '...');
					close();
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Play in ' + player.name));
		const save = el('button', {
			className: 'btn', type: 'button',
			onclick: (e) => withLoading(e.currentTarget, async () => {
				try {
					const pid = target.value === 'new' ? (await api(PL, { action: 'create', name })).id : Number(target.value);
					const r = await api(PL, { action: 'add', id: pid, media_ids: ids });
					toast('Added ' + plural(r.added, 'video') + (r.added < ids.length ? ' (' + (ids.length - r.added) + ' were already in it)' : '') + '.');
					close();
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Save');
		overlay.append(el('div', { className: 'dialog pl-dialog', role: 'dialog' },
			el('div', { className: 'dialog-head' }, el('h2', {}, name), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
			el('div', { className: 'pl-body' },
				el('p', { className: 'muted small' }, plural(ids.length, 'video')),
				el('h4', {}, 'Play now'),
				el('div', { className: 'set-foot' }, play.length ? play : el('span', { className: 'muted small' }, 'No player (VLC / PotPlayer) was found on this computer.')),
				el('h4', {}, 'Save as playlist'),
				el('div', { className: 'set-foot' }, target, save))));
		overlay.addEventListener('click', (e) => { if (e.target === overlay) close(); });
		document.addEventListener('keydown', onKey);
		document.body.append(overlay);
	}

	const playlistButton = (kind, id, name) => el('button', {
		className: 'card-gear card-pl', type: 'button', title: 'Playlist: ' + name, 'aria-label': 'Playlist: ' + name, onclick: () => openPlaylist(kind, id, name),
	}, listIcon());

	function withGear(id, name, link) {
		const cell = el('div', { className: 'b-cell' }, link,
			el('button', { className: 'card-gear', type: 'button', title: 'Edit ' + name, 'aria-label': 'Edit ' + name, onclick: () => openEditor(id) }, '⚙'));
		if (view === 'tags') cell.append(el('button', { className: 'card-gear card-info', type: 'button', title: 'About ' + name, 'aria-label': 'About ' + name, onclick: () => openInfo(id) }, 'i'));
		if (view === 'tags') cell.append(el('button', { className: 'card-gear card-del', type: 'button', title: 'Delete ' + name, 'aria-label': 'Delete ' + name, onclick: () => deleteTag(id) }, trashIcon()));
		if (id !== 0) cell.append(playlistButton(view === 'tags' ? 'term' : 'category', id, name)); // not on Home's ALL card
		return cell;
	}

	function trashIcon() {
		const ns = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 24 24');
		svg.setAttribute('aria-hidden', 'true');
		const path = document.createElementNS(ns, 'path');
		path.setAttribute('d', 'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14M10 11v6M14 11v6');
		svg.append(path);
		return svg;
	}

	async function deleteTag(id) {
		const term = termIndex.get(id).term;
		if (!confirm('Delete the tag "' + term.name + '"?\n\nIt is removed from ' + plural(term.count, 'file') + ', with its photo, notes and field values. The files themselves are not touched. This cannot be undone.')) return;
		try {
			await api('api/profiles.php', { action: 'delete', ids: [id] });
			toast('Deleted "' + term.name + '".');
			await fetchAll();
			refreshFilters();
			draw(true);
		} catch (e) { toast(e.message, true); }
	}

	// ---------------------------------------------------------------- tag info: picture, bound and profile cards, custom fields

	/** A small card for a bound / profile tag: its picture and name; it opens the library with that tag ticked. */
	function miniCard(t) {
		const entry = termIndex.get(t.id);
		const src = tagPicture(t, entry.cat, true);
		return el('a', { className: 'info-card', href: 'index.php?term=' + t.id, title: t.name },
			src ? el('img', { src, alt: '', loading: 'lazy', draggable: false })
				: el('span', { className: 'info-mini', style: { background: 'hsl(' + hue(t.name) + ', 35%, 32%)' } }, [...t.name][0].toUpperCase()),
			el('span', { className: 'nm' }, t.name));
	}

	async function openInfo(id) {
		const entry = termIndex.get(id);
		if (!entry) return;
		const { term, cat } = entry;
		$('i-title').replaceChildren(term.name, starsEl(term, 'info-title-stars'), el('span', { className: 'info-count' }, plural(term.count, 'file')));
		$('i-body').replaceChildren(el('p', { className: 'muted spin' }, 'Loading...'));
		$('info').hidden = false;
		let actor;
		try {
			actor = (await api('api/profiles.php?id=' + id)).actor;
		} catch (e) {
			$('info').hidden = true;
			return toast(e.message, true);
		}
		const big = tagPicture(term, cat);
		const filled = actor.fields.filter((f) => f.value && f.value.trim());
		const meta = [term.last ? ['Last file added', shortDate(term.last)] : null, actor.notes ? ['Notes', actor.notes] : null, ...filled.map((f) => [f.name, f.value])].filter(Boolean);
		const group = (title, ids) => {
			const list = ids.map((i) => termIndex.get(i)).filter(Boolean).sort(bySortOrder).map((x) => miniCard(x.term));
			return el('section', {}, el('h4', {}, title), ...(list.length ? list : [el('p', { className: 'muted small' }, 'None')]));
		};
		$('i-body').replaceChildren(
			el('div', { className: 'info-main' },
				el('div', { className: 'info-picbox' }, big ? el('img', { className: 'info-pic', src: big, alt: term.name })
					: el('div', { className: 'info-letter', style: { background: 'hsl(' + hue(term.name) + ', 35%, 26%)' } }, [...term.name][0].toUpperCase())),
				el('dl', { className: 'info-meta' }, ...meta.flatMap(([k, v]) => [el('dt', {}, k), el('dd', {}, v)]))),
			el('div', { className: 'info-side' }, group(BA.labels.bound, term.bound), group(BA.labels.corner, term.corner), group(BA.labels.info4, term.info4), group(BA.labels.profile, term.profile)));
	}

	function closeInfo() { $('info').hidden = true; afterRender(); }

	function categoryCard(c) {
		const top = [...c.terms].sort((a, b) => b.count - a.count || byName(a, b)).slice(0, 3).map((t) => t.name);
		return withGear(c.id, c.name, card('tags/?cat=' + c.id, c.name, c.photo ? pictureUrl(c) : null, plural(c.terms.length, 'tag'), top.join(', ')));
	}

	/** Home's first card: every tag of every category. */
	function allCard() {
		const n = categories.reduce((sum, c) => sum + c.terms.length, 0);
		return withGear(0, 'ALL', card('tags/', 'ALL', allPhoto ? pictureUrl({ id: 0, photo: allPhoto }) : null, plural(n, 'tag')));
	}

	/** Three stars, filled to the final rating , or null when the tag is not rated. */
	function starsEl(term, extraClass) {
		if (term.final === null || term.final === undefined) return null;
		const n = term.profile.length;
		const tip = term.final + ' of 3 stars - its own ' + (term.rating || 0) + (n ? ' + ' + n + ' from ' + BA.lower(BA.labels.profile) + ' (' + profileMax + ' make a star, counted in half stars)' : '');
		const node = el('span', { className: 'stars' + (extraClass ? ' ' + extraClass : ''), title: tip, role: 'img', 'aria-label': tip }, '★★★');
		node.style.setProperty('--fill', (term.final / 3 * 100) + '%'); // a custom property, which el()'s style object cannot set
		return node;
	}

	/** A tag's own photo, else its category's placeholder, else null (the card then shows a coloured letter). */
	function tagPicture(t, cat, small) {
		if (t.photo) return photoUrl(t.id, t.photo, small);
		return cat.placeholder ? BA.categoryPicture(cat.id, cat.placeholder, 'placeholder', small) : null;
	}


	/** The universal order of the little pictures: lowest number first, tags without a number after those that have one, then by name. */
	function bySortOrder(a, b) {
		const x = a.term.sort, y = b.term.sort;
		if (x === null !== (y === null)) return x === null ? 1 : -1;
		return (x !== null && x !== y ? x - y : 0) || byName(a.term, b.term);
	}

	/** A round picture that grows on hover and shows the name as text beneath it (the browser tooltip is too slow and small). */
	function chip(face, name) {
		return el('div', { className: 'bt-w', 'aria-label': name, title: name }, face, el('span', { className: 'bt-label' }, name));
	}

	/** Small round pictures of tags linked to this one, half outside the card's edge: its Tag card info II (left top), Tag info I (left, right after it) or Tag info III (bottom right, bottom up). */
	function boundStrip(t, ids, limit, extraClass) {
		const found = ids.map((id) => termIndex.get(id)).filter(Boolean).sort(bySortOrder);
		if (!found.length || !limit) return null;
		const rest = found.slice(limit); // what does not fit is counted in a "+N" chip
		const chips = found.slice(0, limit).map(({ term, cat }) => {
			const src = tagPicture(term, cat, true); // a small copy: the chips are only about 26px wide (about 118px when hovered)
			const face = src
				? el('img', { className: 'bt', src, alt: term.name, loading: 'lazy', draggable: false })
				: el('span', { className: 'bt', style: { background: 'hsl(' + hue(term.name) + ', 35%, 32%)' } }, [...term.name][0].toUpperCase());
			return chip(face, term.name);
		});
		if (rest.length) chips.push(chip(el('span', { className: 'bt more' }, '+' + rest.length), rest.map((f) => f.term.name).join(', ')));
		return el('div', { className: 'b-bound' + (extraClass ? ' ' + extraClass : '') }, chips);
	}

	/** '2026-12-15 10:30:00' -> '15 Dec 2026'. */
	function shortDate(s) {
		const d = new Date(s.replace(' ', 'T'));
		return isNaN(d) ? s : d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' });
	}

	function tagCard(t) {
		const link = card('index.php?term=' + t.id, t.name, tagPicture(t, categories.find((c) => c.id === t.categoryId)),
			plural(t.count, 'file'), !catId ? t.category : null, t.last ? 'Last file ' + shortDate(t.last) : null);
		const stars = starsEl(t);
		if (stars) link.querySelector('.b-text').prepend(stars); // above the name
		const info5 = boundStrip(t, t.info5, 6, 'b-info5'); // Tag info V: a small row above the stars and name
		if (info5) link.querySelector('.b-text').prepend(info5);
		const cell = withGear(t.id, t.name, link);
		// beside the card, not inside it: the card clips what sticks out
		const bound = boundStrip(t, t.bound, settings.boundLimit);
		const corner = boundStrip(t, t.corner, settings.cornerLimit, 'b-corner');
		const left = [corner, bound].filter(Boolean); // down the left edge: Tag card info II, then Tag info I right after it
		if (left.length) cell.append(el('div', { className: 'b-left' }, left));
		const info4 = boundStrip(t, t.info4, settings.info4Limit, 'b-info4'); // top right
		if (info4) cell.append(info4);
		const profile = boundStrip(t, t.profile, settings.profileLimit, 'b-profile'); // the same, down the right edge starting at the bottom
		if (profile) cell.append(profile);
		return cell;
	}

	/** Everything this page lists, and the part of it that matches the search box. */
	function shownItems() {
		const q = $('b-q').value.trim().toLowerCase();
		const all = view === 'categories'
			? categories
			: categories.filter((c) => !catId || c.id === catId).flatMap((c) => c.terms.map((t) => Object.assign({ category: c.name, categoryId: c.id }, t))).sort(byName);
		return { all, shown: all.filter((x) => x.name.toLowerCase().includes(q) && (view !== 'tags' || passesFilters(x))) };
	}

	// ---------------------------------------------------------------- tags page filters

	const SELECTS = ['rating', 'files', 'photo'];
	const MULTI = ['bound', 'corner', 'info4', 'info5', 'profile'];
	const picked = { bound: new Set(), corner: new Set(), info4: new Set(), info5: new Set(), profile: new Set() };
	const filterValue = (name) => (picked[name] ? [...picked[name]].join(',') : $('f-' + name).value);
	const filtering = () => [...SELECTS, ...MULTI].some(filterValue);

	function passesFilters(t) {
		const rating = filterValue('rating');
		if (rating === 'none' ? t.final !== null : rating && !(t.final >= Number(rating))) return false;
		const files = filterValue('files');
		if (files && (t.count > 0) !== (files === 'yes')) return false;
		const photo = filterValue('photo');
		if (photo && Boolean(t.photo) !== (photo === 'yes')) return false;
		return MULTI.every((kind) => [...picked[kind]].every((id) => t[kind].includes(id)));
	}

	/** Shows the filters assigned to the chosen category; one that gets hidden is cleared, so it can't narrow unseen. */
	function showFilters() {
		for (const name of [...SELECTS, ...MULTI]) {
			const only = filterCats[name] || [];
			const show = !only.length || only.includes(catId);
			$('f-' + name).hidden = !show;
			if (show) continue;
			if (picked[name]) { picked[name].clear(); fillMulti(name); } else $('f-' + name).value = '';
		}
	}

	/** A dropdown of tick boxes, offering only the tags that something actually has bound / as a profile tag. */
	function fillMulti(kind) {
		const box = $('f-' + kind);
		const used = new Set(categories.flatMap((c) => c.terms.flatMap((t) => t[kind])));
		for (const id of picked[kind]) if (!used.has(id)) picked[kind].delete(id);
		const list = [...used].map((id) => termIndex.get(id)).filter(Boolean).sort((a, b) => byName(a.term, b.term));
		const summary = el('summary', {});
		const label = () => {
			summary.textContent = box.dataset.label + (picked[kind].size ? ' (' + picked[kind].size + ')' : '');
			summary.classList.toggle('on', picked[kind].size > 0);
		};
		const rows = list.map(({ term, cat }) => el('label', { className: 'check' },
			el('input', {
				type: 'checkbox', value: term.id, checked: picked[kind].has(term.id),
				onchange: (e) => {
					if (e.target.checked) picked[kind].add(term.id); else picked[kind].delete(term.id);
					label();
					saveFilters();
					draw();
				},
			}),
			el('span', {}, term.name), el('span', { className: 'muted small' }, cat.name)));
		const search = el('input', {
			type: 'search', placeholder: 'Search...', autocomplete: 'off',
			oninput: (e) => rows.forEach((row) => { row.hidden = !row.textContent.toLowerCase().includes(e.target.value.trim().toLowerCase()); }),
		});
		label();
		box.replaceChildren(summary, el('div', { className: 'multi-panel' },
			list.length ? [search, ...rows] : el('p', { className: 'muted small' }, 'None in use yet')));
	}

	/** The category and filters are kept in the address, so a reload or "back" shows the same list. */
	function saveFilters() {
		const params = new URLSearchParams();
		if (catId) params.set('cat', catId);
		[...SELECTS, ...MULTI].forEach((name) => filterValue(name) && params.set(name, filterValue(name)));
		const query = params.toString();
		history.replaceState(null, '', 'tags/' + (query ? '?' + query : ''));
		$('f-clear').hidden = !filtering();
	}

	/** After an edit the list of linked tags may have changed. */
	function refreshFilters() {
		if (view !== 'tags') return;
		MULTI.forEach(fillMulti);
		showFilters();
		saveFilters();
	}

	function setupFilters() {
		const params = new URLSearchParams(location.search);
		for (const name of SELECTS) {
			const box = $('f-' + name);
			box.value = params.get(name) || '';
			if (box.selectedIndex < 0) box.value = '';
			box.addEventListener('change', () => { saveFilters(); draw(); });
		}
		for (const kind of MULTI) {
			picked[kind] = new Set((params.get(kind) || '').split(',').map(Number).filter(Boolean));
			fillMulti(kind);
		}
		document.addEventListener('click', (e) => MULTI.forEach((kind) => {
			if (!$('f-' + kind).contains(e.target)) $('f-' + kind).open = false;
		}));
		$('f-clear').addEventListener('click', () => {
			SELECTS.forEach((name) => { $('f-' + name).value = ''; });
			MULTI.forEach((kind) => { picked[kind].clear(); fillMulti(kind); });
			saveFilters();
			draw();
		});
		showFilters();
		saveFilters();
	}

	function emptyNote(any) {
		return el('div', { className: 'empty' }, el('p', {}, any ? 'Nothing matches.' : 'Nothing here yet - add some with + Add tag.'));
	}

	/** `keep`: after an edit, stay where you were instead of going back to the first cards. */
	function draw(keep) {
		if (view === 'tags') return drawTags(keep === true);
		const { all, shown } = shownItems();
		grid.replaceChildren(allCard(), ...shown.map(categoryCard)); // ALL is always first, whatever is typed in the search box
		$('b-status').textContent = plural(shown.length, 'category', 'categories');
		if (!shown.length) grid.append(emptyNote(all.length));
	}

	// ---------------------------------------------------------------- tags: a sliding window over the list, like the library's videos
	//
	// At most `maxShown` cards are in the page. `win.els` are the cards of win.items[win.start ...]; the window starts
	// on a row boundary, so dropping or adding whole rows never reshuffles the cards that stay.

	const SETTINGS_KEY = 'browser-app.tags-display';
	const MARGIN = 500; // px: load more when the edge of the window is this close to the viewport
	const win = { items: [], els: [], start: 0, cols: 1, gap: 0, pitch: 0, lastY: 0, ticking: false };
	const topSp = el('div', { className: 'win-spacer', hidden: true });
	const botSp = el('div', { className: 'win-spacer', hidden: true });

	function clampInt(v, lo, hi, dflt) {
		const n = parseInt(v, 10);
		return Number.isNaN(n) ? dflt : Math.min(hi, Math.max(lo, n));
	}

	function normalizeSettings(s) {
		const pageSize = clampInt(s && s.pageSize, 10, 200, 50);
		return { pageSize, maxShown: clampInt(s && s.maxShown, pageSize * 2, 1000, pageSize * 2), whole: !!(s && s.whole), cols: clampInt(s && s.cols, 1, 10, 5), boundLimit: clampInt(s && s.boundLimit, 0, 10, 4), profileLimit: clampInt(s && s.profileLimit, 0, 10, 8), cornerLimit: clampInt(s && s.cornerLimit, 0, 10, 5), info4Limit: clampInt(s && s.info4Limit, 0, 10, 5) };
	}

	function readSettings() {
		try { return normalizeSettings(JSON.parse(localStorage.getItem(SETTINGS_KEY))); } catch (e) { return normalizeSettings({}); }
	}

	let settings = readSettings();

	/** Exactly this many cards per row (the grid is otherwise as many as fit). */
	function applyColumns() {
		grid.style.gridTemplateColumns = 'repeat(' + settings.cols + ', minmax(0, 1fr))';
	}

	const topbarHeight = () => document.querySelector('.topbar').getBoundingClientRect().height;

	function columns() {
		const t = getComputedStyle(grid).gridTemplateColumns;
		return Math.max(1, t && t !== 'none' ? t.trim().split(/\s+/).length : 1);
	}

	function measure() {
		win.cols = columns();
		win.gap = parseFloat(getComputedStyle(grid).rowGap) || 0;
		const els = win.els;
		if (els.length > win.cols) win.pitch = els[win.cols].getBoundingClientRect().top - els[0].getBoundingClientRect().top;
		else if (els.length) win.pitch = els[0].getBoundingClientRect().height + win.gap;
	}

	function setSpacer(sp, rows) {
		const on = settings.whole && rows > 0 && win.pitch > 0;
		sp.hidden = !on;
		sp.style.height = on ? (rows * win.pitch - win.gap) + 'px' : '';
	}

	function applySpacers() {
		setSpacer(topSp, Math.round(win.start / win.cols));
		setSpacer(botSp, Math.ceil((win.items.length - win.start - win.els.length) / win.cols));
	}

	function windowMax() {
		const screen = win.pitch ? (Math.ceil(window.innerHeight / win.pitch) + 4) * win.cols : 0;
		return Math.max(settings.maxShown, 2 * settings.pageSize, screen);
	}

	function cells(from, to) {
		return win.items.slice(from, to).map((t) => {
			const cell = tagCard(t);
			cell.dataset.id = t.id;
			return cell;
		});
	}

	/** A card on screen and where it is, so it can be kept still while cards are added or dropped around it. */
	function captureAnchor() {
		const top = topbarHeight();
		for (const e of win.els) {
			const r = e.getBoundingClientRect();
			if (r.bottom > top + 1) return { id: e.dataset.id, top: r.top };
		}
		return null;
	}

	function restoreAnchor(a) {
		if (!a) return;
		const e = win.els.find((x) => x.dataset.id === a.id);
		if (!e) return;
		const d = e.getBoundingClientRect().top - a.top;
		if (Math.abs(d) > 0.5) window.scrollBy(0, d);
		win.lastY = window.scrollY;
	}

	function renderStatus() {
		const n = win.items.length;
		let t = plural(n, 'tag');
		if (win.els.length < n) t += '  ·  showing ' + (win.start + 1).toLocaleString() + '–' + (win.start + win.els.length).toLocaleString();
		$('b-status').textContent = t;
	}

	function build(start, count) {
		win.start = start;
		win.els = cells(start, start + count);
		if (win.pitch > 0) applySpacers(); // sized first, so the page is never briefly too short for the scroll position
		grid.replaceChildren(topSp, ...win.els, botSp);
		measure();
		applySpacers();
		renderStatus();
	}

	function drawTags(keep) {
		const { all, shown } = shownItems();
		win.items = shown;
		if (!shown.length) {
			win.els = [];
			win.start = 0;
			grid.replaceChildren(emptyNote(all.length));
			return renderStatus();
		}
		if (keep && win.els.length) {
			const anchor = captureAnchor();
			const count = Math.max(win.els.length, settings.pageSize);
			const last = Math.max(0, shown.length - count);
			build(Math.floor(Math.min(win.start, last) / win.cols) * win.cols, count);
			restoreAnchor(anchor);
		} else {
			build(0, settings.pageSize);
			window.scrollTo(0, 0);
			win.lastY = 0;
		}
		afterRender();
	}

	/** Drops cards from one end when over the limit; a card on screen is never dropped. */
	function dropExcess(side) {
		const excess = win.els.length - windowMax();
		if (excess <= 0) return;
		const cols = win.cols;
		if (side === 'top') {
			const top = topbarHeight();
			let above = 0;
			while (above < win.els.length && win.els[above].getBoundingClientRect().bottom < top) above++;
			const k = Math.min(Math.ceil(excess / cols) * cols, win.els.length - cols, Math.floor(above / cols) * cols);
			if (k <= 0) return;
			win.els.splice(0, k).forEach((e) => e.remove());
			win.start += k;
		} else {
			let below = 0;
			for (let i = win.els.length - 1; i >= 0 && win.els[i].getBoundingClientRect().top > window.innerHeight; i--) below++;
			const k = Math.min(excess, win.els.length - cols, below);
			if (k <= 0) return;
			win.els.splice(-k).forEach((e) => e.remove());
		}
	}

	function loadMore() {
		const end = win.start + win.els.length;
		if (end >= win.items.length) return;
		if (columns() !== win.cols) return realign();
		const anchor = captureAnchor();
		const fresh = cells(end, end + settings.pageSize);
		win.els.push(...fresh);
		botSp.before(...fresh);
		dropExcess('top');
		applySpacers();
		restoreAnchor(anchor);
		renderStatus();
		afterRender();
	}

	function loadPrev() {
		if (win.start <= 0) return;
		if (columns() !== win.cols) return realign();
		const m = Math.min(win.start, Math.ceil(settings.pageSize / win.cols) * win.cols); // whole rows
		const anchor = captureAnchor();
		const fresh = cells(win.start - m, win.start);
		win.els.unshift(...fresh);
		topSp.after(...fresh);
		win.start -= m;
		applySpacers();
		restoreAnchor(anchor);
		dropExcess('bottom');
		applySpacers();
		renderStatus();
		afterRender();
	}

	/** A fresh window around list position `target`. */
	function rewindow(target, anchor) {
		win.cols = columns();
		const max = windowMax();
		build(Math.max(0, Math.floor((target - Math.floor(max / 2)) / win.cols) * win.cols), max);
		restoreAnchor(anchor);
	}

	function realign() {
		if (!win.els.length) return;
		const anchor = captureAnchor();
		if (columns() === win.cols) {
			measure();
			applySpacers();
			return restoreAnchor(anchor);
		}
		rewindow(anchor ? win.items.findIndex((t) => String(t.id) === anchor.id) : win.start, anchor);
	}

	const dialogOpen = () => !!document.querySelector('.modal:not([hidden])');

	/** `dir`: scroll direction. Only that side loads, which stops the window ping-ponging at its edges. */
	function checkWindow(dir) {
		if (!win.els.length || win.pitch <= 0 || dialogOpen()) return;
		const vh = window.innerHeight, top = topbarHeight();
		const first = win.els[0].getBoundingClientRect();
		const last = win.els[win.els.length - 1].getBoundingClientRect();
		if (settings.whole && (last.bottom < top || first.top > vh)) { // over a spacer
			const gridTop = grid.getBoundingClientRect().top + window.scrollY;
			const row = Math.floor((window.scrollY + vh / 2 - gridTop) / win.pitch);
			return rewindow(Math.min(win.items.length - 1, Math.max(0, row * win.cols)));
		}
		if (dir >= 0 && win.start + win.els.length < win.items.length && last.bottom < vh + MARGIN) loadMore();
		else if (dir < 0 && win.start > 0 && first.top > top - MARGIN) loadPrev();
		else if (!settings.whole && win.start > 0 && window.scrollY < 5) loadPrev(); // no further scroll event can come at the very top
	}

	function afterRender() {
		requestAnimationFrame(() => checkWindow(0));
	}

	function onScroll() {
		if (win.ticking) return;
		win.ticking = true;
		requestAnimationFrame(() => {
			win.ticking = false;
			const y = window.scrollY;
			const dir = y - win.lastY;
			win.lastY = y;
			checkWindow(dir);
		});
	}

	function updateSettingsNote() {
		const p = clampInt($('set-page').value, 10, 200, 50);
		const m = parseInt($('set-max').value, 10);
		$('set-note').textContent = m < 2 * p
			? 'The most shown at once must be at least 2 x the per-scroll number, so it will be set to ' + (2 * p) + '.'
			: 'Each scroll adds ' + p + ' tags. Once more than ' + m + ' would be on the page, the ones furthest from where you are are dropped (they reload when you scroll back).';
	}

	function closeSettings() {
		$('settings').hidden = true;
		afterRender();
	}

	function setupWindow() {
		const fill = (s) => {
			$('set-page').value = s.pageSize;
			$('set-max').value = s.maxShown;
			$('set-whole').checked = s.whole;
			$('set-cols').value = s.cols;
			$('set-bound-limit').value = s.boundLimit;
			$('set-profile-limit').value = s.profileLimit;
			$('set-corner-limit').value = s.cornerLimit;
			$('set-info4-limit').value = s.info4Limit;
			updateSettingsNote();
		};
		$('b-display').addEventListener('click', () => {
			fill(settings);
			$('settings').hidden = false;
			$('set-page').focus();
		});
		$('set-reset').addEventListener('click', () => fill(normalizeSettings({})));
		$('set-page').addEventListener('input', updateSettingsNote);
		$('set-max').addEventListener('input', updateSettingsNote);
		$('set-close').addEventListener('click', closeSettings);
		$('set-cancel').addEventListener('click', closeSettings);
		$('settings').addEventListener('click', (e) => { if (e.target === $('settings')) closeSettings(); });
		$('set-form').addEventListener('submit', (e) => {
			e.preventDefault();
			settings = normalizeSettings({ pageSize: $('set-page').value, maxShown: $('set-max').value, whole: $('set-whole').checked, cols: $('set-cols').value, boundLimit: $('set-bound-limit').value, profileLimit: $('set-profile-limit').value, cornerLimit: $('set-corner-limit').value, info4Limit: $('set-info4-limit').value });
			try { localStorage.setItem(SETTINGS_KEY, JSON.stringify(settings)); } catch (err) { /* not persisted, still applied */ }
			closeSettings();
			toast('Display settings saved: ' + settings.pageSize + ' per scroll, up to ' + settings.maxShown + ' shown.');
			applyColumns();
			drawTags(false);
		});
		applyColumns();
		window.addEventListener('scroll', onScroll, { passive: true });
		window.addEventListener('resize', debounce(realign, 200));
		document.addEventListener('keydown', (e) => {
			if (e.key === 'Escape' && !$('settings').hidden) return closeSettings();
			// Home / End go to the real first / last tags, not just the ends of what is loaded.
			if (settings.whole || (e.key !== 'Home' && e.key !== 'End') || dialogOpen() || !win.els.length) return;
			if (e.target.closest('input, select, textarea')) return;
			e.preventDefault();
			rewindow(e.key === 'Home' ? 0 : win.items.length - 1);
			window.scrollTo(0, e.key === 'Home' ? 0 : document.documentElement.scrollHeight);
			win.lastY = window.scrollY;
		});
	}

	async function init() {
		try {
			await fetchAll();
		} catch (e) { return toast(e.message, true); }
		if (view === 'tags') {
			setupWindow();
			const wanted = Number(new URLSearchParams(location.search).get('cat'));
			catId = categories.some((c) => c.id === wanted) ? wanted : 0;
			$('b-cat').append(el('option', { value: 0 }, 'All categories'), ...categories.map((c) => el('option', { value: c.id }, c.name)));
			$('b-cat').value = String(catId);
			$('b-cat').addEventListener('change', (e) => {
				catId = Number(e.target.value);
				showFilters();
				saveFilters();
				draw();
			});
			setupFilters();
		}
		setupEditor();
		$('b-q').addEventListener('input', debounce(() => draw(), 150));
		draw();
	}

	init();
})();
