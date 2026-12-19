/* Auto tag: full file-name matches are added by the server; the partial ones are ticked here. */
(function () {
	'use strict';

	const { api, el, toast, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const API = 'api/auto_tag.php';

	const SCOPE = 'pixel-library.autotag'; // what the library page handed over (sessionStorage)

	let added = []; // every link added since "Auto tag" was pressed: what Undo takes back
	let ids = null; // the files to look at; null = the whole library
	let players = [];
	const done = new Map(); // media id -> {name, type, tags}
	const picked = new Set(); // media ids ticked in the Done list

	const plural = (n, word) => n.toLocaleString() + ' ' + word + (n === 1 ? '' : 's');
	const boxes = () => [...$('a-partial').querySelectorAll('input[data-term]')];

	function refresh() {
		const ticked = boxes().filter((b) => b.checked).length;
		$('a-apply').hidden = !boxes().length;
		$('a-apply').disabled = !ticked;
		$('a-apply').textContent = 'Add ticked' + (ticked ? ' (' + ticked + ')' : '');
		$('a-undo').hidden = !added.length;
		$('a-undo').textContent = 'Undo (' + plural(added.length, 'tag') + ')';
		$('a-done-box').hidden = !done.size;
		$('a-done-count').textContent = plural(done.size, 'file');
		$('a-done-undo').disabled = !picked.size;
		$('a-done-undo').textContent = 'Undo selected' + (picked.size ? ' (' + picked.size + ')' : '');
		$('a-pending-box').hidden = !boxes().length;
		$('a-pending-count').textContent = boxes().length.toLocaleString() + ' to check';
	}

	async function play(id, player, btn) {
		return withLoading(btn, async () => {
			try {
				const r = await api('api/playlists.php', { action: 'play_files', media_ids: [id], player: player.key });
				toast('Opening in ' + r.player + '...');
			} catch (e) { toast(e.message, true); }
		});
	}

	function openButtons(f) {
		const link = (href, text) => el('a', { className: 'btn small', href, target: '_blank', rel: 'noopener' }, text);
		if (f.type !== 'video') return [link('api/file.php?id=' + f.id, 'View')];
		if (!players.length) return [link('play/?id=' + f.id, '▶ Play')];
		return players.map((p) => el('button', { className: 'btn small', type: 'button', onclick: (e) => play(f.id, p, e.currentTarget) }, '▶ ' + p.name));
	}

	function fileRow(term, f) {
		return el('label', { className: 'dfile' },
			el('input', { type: 'checkbox', value: f.id, dataset: { term: term.id }, onchange: refresh }),
			el('div', { className: 'dinfo' },
				el('div', { className: 'dname', title: f.name }, f.name),
				el('div', { className: 'muted small' }, 'matched "' + f.why + '"')),
			...openButtons(f));
	}

	function showDone(files) {
		files.forEach((f) => {
			const had = done.get(f.id);
			done.set(f.id, had ? { ...had, tags: [...had.tags, ...f.tags] } : f);
		});
		drawDone();
	}

	function drawDone() {
		$('a-done').replaceChildren(...[...done.values()].map((f) => el('label', { className: 'dfile' },
			el('input', { type: 'checkbox', checked: picked.has(f.id), onchange: (e) => { if (e.target.checked) picked.add(f.id); else picked.delete(f.id); refresh(); } }),
			el('div', { className: 'dinfo' },
				el('div', { className: 'dname', title: f.name }, f.name),
				el('div', { className: 'chip-list' }, ...f.tags.map((t) => el('span', { className: 'chip static' }, t)))),
			...openButtons(f))));
	}

	function clearLists() {
		done.clear();
		picked.clear();
		$('a-done').replaceChildren();
		$('a-partial').replaceChildren();
	}

	function group(term, open) {
		const rows = el('div', {}, ...term.files.map((f) => fileRow(term, f)));
		const all = (on) => { rows.querySelectorAll('input').forEach((b) => { b.checked = on; }); refresh(); };
		return el('details', { className: 'dgroup', open },
			el('summary', { className: 'dhead' }, term.name, el('span', { className: 'muted small' }, '  ' + plural(term.files.length, 'file'))),
			el('div', { className: 'a-pick' },
				el('button', { className: 'btn small', type: 'button', onclick: () => all(true) }, 'Tick all'),
				el('button', { className: 'btn small', type: 'button', onclick: () => all(false) }, 'None')),
			rows);
	}

	async function run() {
		added = [];
		clearLists();
		$('a-summary').textContent = 'Comparing file names...';
		refresh();
		try {
			const r = await api(API, { action: 'run', category: Number($('a-cat').value), ids: ids === null ? undefined : ids });
			added = r.added;
			showDone(r.done);
			const full = r.added.length
				? 'Added ' + plural(r.added.length, 'tag') + ' from full matches: ' + r.tags.map((t) => t.name + ' (' + t.count + ')').join(', ') + '.'
				: 'No new full matches.';
			const pairs = r.partial.reduce((n, t) => n + t.files.length, 0);
			$('a-summary').textContent = full + (pairs ? '  ' + (pairs === 1 ? '1 partial match' : pairs.toLocaleString() + ' partial matches') + ' pending below.' : '  No partial matches.');
			$('a-partial').replaceChildren(...r.partial.map((t) => group(t, pairs <= 200)));
		} catch (e) { $('a-summary').textContent = ''; toast(e.message, true); }
		refresh();
	}

	async function apply() {
		const ticked = boxes().filter((b) => b.checked);
		try {
			const r = await api(API, { action: 'apply', pairs: ticked.map((b) => [Number(b.value), Number(b.dataset.term)]) });
			added = added.concat(r.added);
			showDone(r.done);
			ticked.forEach((b) => {
				const group = b.closest('details');
				b.closest('.dfile').remove();
				if (!group.querySelector('input[data-term]')) group.remove();
			});
			toast('Added ' + plural(r.added.length, 'tag') + '.');
		} catch (e) { toast(e.message, true); }
		refresh();
	}

	async function undo() {
		if (!confirm('Take back the ' + plural(added.length, 'tag') + ' added here?')) return;
		try {
			const r = await api(API, { action: 'undo', pairs: added });
			added = [];
			clearLists();
			$('a-summary').textContent = 'Undone: ' + plural(r.removed, 'tag') + ' taken back.';
		} catch (e) { toast(e.message, true); }
		refresh();
	}

	/** ?scope=selected|filtered: opened from the library for some files only. */
	async function initScope() {
		const kind = new URLSearchParams(location.search).get('scope');
		if (!kind) return;
		$('a-run').disabled = true; // never fall back to the whole library while (or if) the set is unknown
		$('a-scope-all').hidden = false;
		let s = null;
		try { s = JSON.parse(sessionStorage.getItem(SCOPE)); } catch (e) { /* handled below */ }
		if (!s) { $('a-scope-text').textContent = 'none - go back to the library and press Auto tag again'; return; }
		if (s.category && $('a-cat').querySelector('option[value="' + Number(s.category) + '"]')) $('a-cat').value = String(s.category);
		try {
			if (!s.ids) { // a filter: fix the set of files now, so tagging cannot change which files it covers
				s.ids = (await api(API, { action: 'scope', query: s.query })).ids;
				sessionStorage.setItem(SCOPE, JSON.stringify(s));
			}
		} catch (e) { $('a-scope-text').textContent = 'unknown'; toast(e.message, true); return; }
		ids = s.ids;
		$('a-scope-text').textContent = plural(ids.length, kind === 'selected' ? 'selected file' : 'filtered file');
		$('a-run').disabled = !ids.length;
	}

	const asked = Number(new URLSearchParams(location.search).get('category'));
	if ($('a-cat').querySelector('option[value="' + asked + '"]')) $('a-cat').value = String(asked);
	initScope();
	$('a-run').disabled = true; // until the players are known, or the rows would be drawn without their buttons
	api('api/playlists.php').then((d) => { players = d.players; }).catch(() => {})
		.finally(() => { $('a-run').disabled = ids !== null ? !ids.length : new URLSearchParams(location.search).has('scope'); });
	function pickAll(on) {
		picked.clear();
		if (on) done.forEach((_, id) => picked.add(id));
		drawDone();
		refresh();
	}

	async function undoSelected() {
		const pairs = added.filter(([mediaId]) => picked.has(mediaId));
		if (!confirm('Take back ' + plural(pairs.length, 'tag') + ' from ' + plural(picked.size, 'file') + '?')) return;
		try {
			const r = await api(API, { action: 'undo', pairs });
			added = added.filter(([mediaId]) => !picked.has(mediaId));
			const files = picked.size;
			picked.forEach((id) => done.delete(id));
			picked.clear();
			drawDone();
			$('a-summary').textContent = 'Undone: ' + plural(r.removed, 'tag') + ' taken back from ' + plural(files, 'file') + '.';
		} catch (e) { toast(e.message, true); }
		refresh();
	}

	$('a-done-all').addEventListener('click', () => pickAll(true));
	$('a-done-none').addEventListener('click', () => pickAll(false));
	$('a-done-undo').addEventListener('click', () => withLoading($('a-done-undo'), undoSelected));
	$('a-run').addEventListener('click', () => withLoading($('a-run'), run));
	$('a-apply').addEventListener('click', () => withLoading($('a-apply'), apply));
	$('a-undo').addEventListener('click', () => withLoading($('a-undo'), undo));
})();
