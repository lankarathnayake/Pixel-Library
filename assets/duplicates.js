/* Find duplicates: scan, review groups, tick the copies you do not want, get rid of them. */
(function () {
	'use strict';

	const { api, el, toast, formatSize, formatDuration, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const API = 'api/duplicates.php';
	const PAGE = 20;

	const state = { mode: 'identical', groups: [], total: 0, wasted: 0, status: null, scanning: false, stop: false, req: 0 };

	// ---------------------------------------------------------------- loading

	async function loadStatus() {
		state.status = await api(API + '?status=1');
		renderSummary();
	}

	async function loadGroups(reset) {
		const req = ++state.req;
		try {
			const d = await api(API + '?mode=' + state.mode + '&offset=' + (reset ? 0 : state.groups.length) + '&limit=' + PAGE);
			if (req !== state.req) return;
			state.groups = reset ? d.groups : state.groups.concat(d.groups);
			state.total = d.total;
			state.wasted = d.wasted;
			renderGroups();
			renderSummary();
		} catch (e) { if (req === state.req) toast(e.message, true); }
	}

	function renderSummary() {
		const s = state.status;
		const bits = [];
		if (state.mode === 'identical') {
			if (s) {
				bits.push(s.candidates.toLocaleString() + ' file' + (s.candidates === 1 ? '' : 's') + ' share a size with another file');
				if (s.unhashed) bits.push(s.unhashed.toLocaleString() + ' still to check - press "Scan"');
			}
			bits.push(state.total.toLocaleString() + ' group' + (state.total === 1 ? '' : 's') + ' of identical files' + (state.wasted ? ' - ' + formatSize(state.wasted) + ' could be freed' : ''));
		} else {
			bits.push(state.total.toLocaleString() + ' group' + (state.total === 1 ? '' : 's') + ' of videos with the same length and resolution (only a hint)');
		}
		$('d-summary').textContent = bits.join('  ·  ');
		$('d-scan').hidden = state.mode !== 'identical' || state.scanning;
		$('d-stop').hidden = !state.scanning;
		$('d-more').hidden = state.groups.length >= state.total;
		$('d-auto').hidden = state.mode !== 'identical' || !state.groups.length;
	}

	// ---------------------------------------------------------------- scan

	async function scan() {
		state.scanning = true; state.stop = false;
		$('d-progress').hidden = false;
		renderSummary();
		const start = state.status ? state.status.unhashed : 0;
		try {
			while (!state.stop) {
				const r = await api(API, { action: 'scan', seconds: 3 });
				state.status = r;
				$('d-bar').style.width = (start ? Math.round(((start - r.unhashed) / start) * 100) : 100) + '%';
				renderSummary();
				if (r.scan.hashed === 0 || r.unhashed === 0) break;
			}
			toast(state.stop ? 'Scan stopped.' : 'Scan finished.');
		} catch (e) { toast(e.message, true); }
		state.scanning = false;
		$('d-progress').hidden = true;
		await loadStatus();
		await loadGroups(true);
	}

	// ---------------------------------------------------------------- groups

	function thumbEl(f) {
		if (f.type === 'image') return el('img', { className: 'dthumb', src: 'api/thumb.php?id=' + f.id, alt: '', loading: 'lazy' });
		if (f.cover !== null) return el('img', { className: 'dthumb', src: 'api/thumb.php?id=' + f.id + '&n=' + f.cover, alt: '', loading: 'lazy' });
		return el('div', { className: 'dthumb ph' }, '▶');
	}

	function fileRow(g, f) {
		const meta = [formatSize(f.size), f.duration ? formatDuration(f.duration) : null, f.width ? f.width + ' x ' + f.height : null,
			f.file_mtime ? 'modified ' + f.file_mtime.slice(0, 10) : null, f.tags ? f.tags + ' tag' + (f.tags === 1 ? '' : 's') : null,
			f.playlists ? 'in ' + f.playlists + ' playlist' + (f.playlists === 1 ? '' : 's') : null].filter(Boolean).join('  ·  ');
		const ticked = g.ticked.has(f.id);
		return el('label', { className: 'dfile' + (ticked ? '' : ' keep') },
			el('input', { type: 'checkbox', value: f.id, checked: ticked, onchange: (e) => tick(g, f.id, e.target) }),
			thumbEl(f),
			el('div', { className: 'dinfo' },
				el('div', { className: 'dname' }, f.name, f.id === g.keep ? el('span', { className: 'badge-keep' }, 'suggested to keep') : null),
				el('div', { className: 'dpath', title: f.path }, f.folder),
				el('div', { className: 'muted small' }, meta)),
			f.type === 'video' ? el('a', { className: 'btn small', href: 'play/?id=' + f.id, target: '_blank', rel: 'noopener', title: 'Play in a new tab' }, '▶ Play') : null);
	}

	function tick(g, id, box) {
		if (box.checked) g.ticked.add(id); else g.ticked.delete(id);
		box.closest('.dfile').classList.toggle('keep', !box.checked);
	}

	/** Everything but the suggested file: what starts ticked. */
	const suggested = (g) => new Set(g.files.map((f) => f.id).filter((id) => id !== g.keep));

	function groupEl(g) {
		if (!g.ticked) g.ticked = suggested(g); // kept on the group, so "Show more" does not reset what you ticked
		g.node = el('section', { className: 'dgroup' },
			el('div', { className: 'dhead' }, g.files.length + ' files' + (g.wasted ? '  ·  ' + formatSize(g.wasted) + ' wasted' : ''),
				el('span', { className: 'muted small' }, ' Tick the files to GET RID OF:')),
			...g.files.map((f) => fileRow(g, f)),
			el('div', { className: 'dactions' },
				el('button', { className: 'btn small', type: 'button', title: 'Take the ticked files out of the library. They stay on your computer.', onclick: (e) => withLoading(e.currentTarget, () => resolve(g, 'remove')) }, 'Remove ticked from the library'),
				el('button', { className: 'btn small danger', type: 'button', title: 'Moves the ticked files to the Recycle Bin', onclick: (e) => withLoading(e.currentTarget, () => resolve(g, 'delete')) }, 'Delete ticked from disk')));
		return g.node;
	}

	function renderGroups() {
		const box = $('d-groups');
		box.replaceChildren(...state.groups.map(groupEl));
		if (!state.groups.length) {
			box.append(el('div', { className: 'empty' }, el('p', {}, state.mode === 'identical'
				? (state.status && state.status.unhashed ? 'Press "Scan for identical files" to check them.' : 'No identical files found.')
				: 'No videos with the same length and resolution.')));
		}
	}

	async function resolve(g, action, silent) {
		const list = g.files.map((f) => f.id).filter((id) => g.ticked.has(id));
		const kept = g.files.map((f) => f.id).filter((id) => !g.ticked.has(id));
		if (!list.length) { toast('Tick at least one file first.', true); return false; }
		if (!kept.length) { toast('Leave at least one file unticked - that one is kept.', true); return false; }
		const keep = kept.includes(g.keep) ? g.keep : kept[0]; // tags and playlist places go to this one
		if (!silent) {
			const names = g.files.filter((f) => list.includes(f.id)).map((f) => '  - ' + f.name).join('\n');
			const msg = action === 'delete'
				? 'Move ' + list.length + ' file' + (list.length === 1 ? '' : 's') + ' to the Recycle Bin?\n\n' + names + '\n\nYou can restore ' + (list.length === 1 ? 'it' : 'them') + ' from the Recycle Bin. The unticked ' + (kept.length === 1 ? 'file stays.' : 'files stay.')
				: 'Remove ' + list.length + ' file' + (list.length === 1 ? '' : 's') + ' from the library (the files stay on your computer)?\n\n' + names;
			if (!confirm(msg)) return false;
		}
		try {
			const r = await api(API, { action: 'resolve', keep, others: list, mode: action, confirm: action === 'delete' ? 'DELETE' : undefined, merge_tags: $('d-merge').checked });
			const failed = action === 'delete' ? r.result.failed.length : 0;
			if (!silent) toast(action === 'delete'
				? 'Moved ' + r.result.deleted + ' file' + (r.result.deleted === 1 ? '' : 's') + ' to the Recycle Bin' + (r.result.bytes ? ' (' + formatSize(r.result.bytes) + ')' : '') + (failed ? '. ' + failed + ' could NOT be moved: ' + r.result.failed[0].reason : '.')
				: 'Removed ' + r.handled + ' from the library.', failed > 0);
			const stayed = new Set([...r.skipped, ...(action === 'delete' ? r.result.failed.map((x) => x.id) : [])]);
			const gone = new Set(list.filter((id) => !stayed.has(id)));
			if (gone.size) {
				g.files = g.files.filter((f) => !gone.has(f.id));
				if (g.files.length < 2) { // nothing left to compare
					state.groups = state.groups.filter((x) => x !== g);
					state.total = Math.max(0, state.total - 1);
					g.node.remove();
				} else { // several were kept: show what is left, still unticked
					gone.forEach((id) => g.ticked.delete(id));
					g.keep = keep;
					g.wasted = g.wasted ? g.files.reduce((n, f) => n + f.size, 0) - g.files.find((f) => f.id === keep).size : 0;
					const old = g.node;
					old.replaceWith(groupEl(g));
				}
				loadStatus().catch(() => {});
				renderSummary();
			}
			return true;
		} catch (e) { toast(e.message, true); return false; }
	}

	async function autoResolve() {
		const groups = state.groups.slice();
		const files = groups.reduce((n, g) => n + g.files.length - 1, 0);
		const typed = prompt('This keeps the SUGGESTED file of each of the ' + groups.length + ' groups shown and moves the other ' + files + ' files to the Recycle Bin (you can restore them from there).\n\nType DELETE to do it:');
		if (typed === null) return;
		if (typed.trim() !== 'DELETE') return toast('Nothing was deleted (you have to type DELETE).', true);
		let done = 0, failed = 0;
		for (const g of groups) {
			g.ticked = suggested(g); // the suggestion, whatever was ticked
			(await resolve(g, 'delete', true)) ? done++ : failed++;
		}
		toast('Cleaned ' + done + ' group' + (done === 1 ? '' : 's') + (failed ? ', ' + failed + ' had problems' : '') + '.', failed > 0);
		await loadStatus();
		await loadGroups(true);
	}

	// ---------------------------------------------------------------- wiring

	async function init() {
		$('d-mode').addEventListener('change', (e) => { state.mode = e.target.value; state.groups = []; renderGroups(); loadGroups(true); });
		$('d-scan').addEventListener('click', scan);
		$('d-stop').addEventListener('click', () => { state.stop = true; });
		$('d-more').addEventListener('click', () => withLoading($('d-more'), () => loadGroups(false)));
		$('d-auto').addEventListener('click', autoResolve);
		try {
			await loadStatus();
			await loadGroups(true);
		} catch (e) { toast(e.message, true); }
	}

	init();
})();
