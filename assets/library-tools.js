/* Library tools page: remembered folders and rescan, and the missing-file check. */
(function () {
	'use strict';

	const { api, el, toast, withLoading, formatSize } = BA;
	const $ = (id) => document.getElementById(id);
	const FOLDERS = 'api/folders.php';
	const fmtWhen = (s) => (s ? s.replace('T', ' ').slice(0, 16) : 'never');
	const plural = (n, one) => n.toLocaleString() + ' ' + one + (n === 1 ? '' : 's');

	async function renderFolders() {
		let d;
		try { d = await api(FOLDERS); } catch (e) { toast(e.message, true); return; }
		$('fo-list').replaceChildren(...(d.folders.length ? d.folders.map((f) => el('div', { className: 'fo-row' },
			el('div', { className: 'fo-main' },
				el('div', { className: 'fo-path', title: f.path }, f.path),
				el('div', { className: 'muted small' },
					plural(f.files, 'file') + ' in the library  ·  scanned ' + fmtWhen(f.last_scan)
					+ (f.last_found ? '  ·  found ' + f.last_found + ' new last time' : '') + (f.exists ? '' : '  ·  FOLDER NOT FOUND'))),
			el('label', { className: 'check small', title: 'Look inside sub-folders too' },
				el('input', { type: 'checkbox', checked: f.recursive, onchange: async (e) => { try { await api(FOLDERS, { action: 'recursive', id: f.id, recursive: e.target.checked }); } catch (err) { toast(err.message, true); } } }), 'sub-folders'),
			el('button', { className: 'btn small', type: 'button', onclick: (e) => withLoading(e.currentTarget, () => rescanOne(f)) }, 'Rescan'),
			el('button', { className: 'btn small danger', type: 'button', title: 'Stop remembering this folder (its files stay in the library)', onclick: async () => {
				try { await api(FOLDERS, { action: 'forget', id: f.id }); renderFolders(); } catch (err) { toast(err.message, true); }
			} }, 'Forget'))) : [el('p', { className: 'muted small' }, 'No folders remembered yet. Add files with "+ Add files" in the library, or type a path below, or pick one of the suggestions.')]));
		$('fo-sugg-list').replaceChildren(...(d.suggestions.length ? d.suggestions.map((s) => el('div', { className: 'fo-row' },
			el('div', { className: 'fo-main' }, el('div', { className: 'fo-path', title: s.path }, s.path), el('div', { className: 'muted small' }, plural(s.files, 'file') + ' in the library')),
			el('button', { className: 'btn small', type: 'button', onclick: (e) => withLoading(e.currentTarget, async () => { await registerFolder(s.path, false); }) }, 'Remember'))) : [el('p', { className: 'muted small' }, 'Nothing to suggest.')]));
	}

	async function registerFolder(path, recursive) {
		try {
			await api(FOLDERS, { action: 'register', path, recursive });
			toast('Folder remembered.');
			await renderFolders();
		} catch (e) { toast(e.message, true); }
	}

	const scanMessage = (r) => (r.error ? r.path + ': ' + r.error
		: (r.found ? 'Found ' + plural(r.found, 'new file') : 'No new files') + ' in ' + r.path + (r.truncated ? ' (stopped at the limit - rescan to continue)' : '') + '.');

	async function rescanOne(f) {
		try {
			const r = await api(FOLDERS, { action: 'scan', id: f.id });
			toast(scanMessage(r), !!r.error);
			await renderFolders();
		} catch (e) { toast(e.message, true); }
	}

	async function rescanAll() {
		try {
			const r = await api(FOLDERS, { action: 'scan_all' });
			const bad = r.results.filter((x) => x.error).length;
			toast((r.found ? 'Found ' + plural(r.found, 'new file') : 'No new files') + ' in ' + plural(r.results.length, 'folder') + (bad ? ' (' + bad + ' not found)' : '') + '.', bad > 0);
			await renderFolders();
		} catch (e) { toast(e.message, true); }
	}

	$('fo-form').addEventListener('submit', (e) => {
		e.preventDefault();
		const path = $('fo-path').value.trim();
		if (path) registerFolder(path, $('fo-rec').checked).then(() => { $('fo-path').value = ''; });
	});
	$('fo-scan-all').addEventListener('click', () => withLoading($('fo-scan-all'), rescanAll));
	$('t-check').addEventListener('click', () => withLoading($('t-check'), async () => {
		try {
			const r = await api('api/library.php', { action: 'check' });
			$('t-check-result').textContent = 'Checked ' + plural(r.checked, 'file') + ': ' + r.missing.toLocaleString() + ' missing' + (r.newly_missing ? ' (' + r.newly_missing + ' newly)' : '') + (r.restored ? ', ' + r.restored + ' found again' : '') + '.';
		} catch (e) { toast(e.message, true); }
	}));
	const LIB = 'api/library.php';
	const gen = { running: false, stop: false, stats: null };

	function renderGen() {
		const s = gen.stats, run = $('tb-run'), retry = $('tb-retry');
		if (!s) { $('tb-text').textContent = 'Could not read the preview status.'; return; }
		$('tb-bar').style.width = (s.total ? Math.round((s.done / s.total) * 100) : 0) + '%';
		$('tb-progress').hidden = !s.ffmpeg;
		if (!s.ffmpeg) {
			$('tb-text').textContent = "ffmpeg was not found, so video previews can't be made. Run tools\\get-ffmpeg.ps1 (or start.bat and answer Yes), or set FFMPEG_PATH in config.local.php, then reload.";
			run.hidden = retry.hidden = true;
			return;
		}
		$('tb-progress').classList.toggle('active', gen.running && !gen.stop);
		$('tb-text').textContent = s.total ? s.done.toLocaleString() + ' of ' + s.total.toLocaleString() + ' videos have previews' + (s.failed ? ' (' + s.failed + ' failed)' : '') + (gen.running ? ' - working...' : '') : 'No videos in the library yet.';
		run.hidden = !gen.running && s.pending + s.running === 0;
		run.textContent = gen.running ? (gen.stop ? 'Stopping...' : 'Stop') : 'Generate previews (' + (s.pending + s.running).toLocaleString() + ')';
		run.disabled = gen.running && gen.stop;
		run.classList.toggle('primary', !gen.running);
		retry.hidden = gen.running || s.failed === 0;
		retry.textContent = 'Retry ' + s.failed + ' failed';
	}

	async function loadGen() {
		try { gen.stats = await api(LIB + '?thumbs=status'); } catch (e) { gen.stats = null; }
		renderGen();
	}

	async function toggleGen() {
		if (gen.running) { gen.stop = true; renderGen(); return; }
		gen.running = true; gen.stop = false; renderGen();
		try {
			while (!gen.stop) {
				const r = await api(LIB, { action: 'thumbs_run', seconds: 3 });
				gen.stats = r; renderGen();
				if (r.run.processed === 0) break;
			}
		} catch (e) { toast(e.message, true); } finally { gen.running = false; gen.stop = false; await loadGen(); }
	}

	$('tb-run').addEventListener('click', toggleGen);
	$('tb-retry').addEventListener('click', async () => {
		try { await api(LIB, { action: 'thumbs_retry' }); await loadGen(); toggleGen(); } catch (e) { toast(e.message, true); }
	});
	loadGen();
	renderFolders();

	// ---------------------------------------------------------------- playable copies (conversions)
	const CONV = 'api/convert.php';
	const HOW = { copy: 'new container only, picture and sound untouched', audio: 'sound converted, picture untouched', video: 're-encoded' };
	let cjTimer = null;

	function sizeNote(j) {
		if (j.out_size === null) return formatSize(j.original_size);
		const pct = j.original_size ? Math.round((j.out_size / j.original_size - 1) * 100) : 0;
		return formatSize(j.original_size) + ' -> ' + formatSize(j.out_size) + (pct ? ' (' + (pct > 0 ? '+' : '') + pct + '%)' : '');
	}

	async function resolveJob(j, how, deleteOriginal) {
		try {
			const r = await api(CONV, { action: 'resolve', id: j.id, how, delete_original: deleteOriginal });
			toast(how === 'use' ? 'The library now uses the copy' + (r.deleted_original ? ' and the original was moved to the Recycle Bin.' : '. The original file is still on disk.')
				: how === 'add' ? 'Added the copy as a separate file.' : 'The copy was moved to the Recycle Bin.');
			await renderJobs();
		} catch (e) { toast(e.message, true); }
	}

	function useDialog(j) {
		const del = el('input', { type: 'checkbox' });
		const close = () => overlay.remove();
		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog conv-dialog', role: 'dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, 'Use the new file'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
				el('p', { className: 'hint' }, '"' + j.name + '" in the library will point to the new MP4. Its tags, favourite, playlists and preview pictures stay, and the new file gets a fresh fingerprint.'),
				el('label', { className: 'check' }, del, ' Also move the original file to the Recycle Bin (you can restore it from there)'),
				el('div', { className: 'set-foot' },
					el('button', { className: 'btn primary', type: 'button', onclick: (e) => withLoading(e.currentTarget, async () => {
						if (del.checked && !confirm('Move the original file to the Recycle Bin?\n\n' + j.original_path)) return;
						close();
						await resolveJob(j, 'use', del.checked);
					}) }, 'Use the new file'),
					el('button', { className: 'btn', type: 'button', onclick: close }, 'Cancel'))));
		document.body.append(overlay);
	}

	const fmtDur = (s) => (s ? BA.formatDuration(s) : '-');
	const fmtRate = (b) => (b ? (b / 1e6).toFixed(1) + ' Mbit/s' : '-');

	/** Original and copy side by side: size, format, resolution, duration, bitrate, and what changed. */
	function compareTable(o, c, saved) {
		if (!c) return el('span', {}, 'The copy is not on the disk.');
		const pct = (a, b) => (a && b ? (b / a - 1) * 100 : null);
		const change = (p) => (p === null || Math.abs(p) < 0.5 ? '' : (p > 0 ? '+' : '') + Math.round(p) + '%');
		const fmt = (x) => (x ? (x.ext || '').toUpperCase() : 'gone');
		const codecs = (x) => (x ? [x.video, x.audio].filter(Boolean).join(' + ').toUpperCase() || '-' : '-');
		const res = (x) => (x && x.width ? x.width + ' x ' + x.height + (x.fps ? ' @ ' + x.fps + ' fps' : '') : '-');
		const row = (label, a, b, delta) => el('tr', {}, el('th', {}, label), el('td', {}, a), el('td', {}, b), el('td', { className: 'copy-delta' }, delta || ''));
		const note = o ? (saved ? el('p', { className: 'muted small' }, 'The original is in the Recycle Bin. Its details are kept for one day, then dropped.') : null) : el('p', { className: 'muted small' }, 'The original file is no longer on the disk, so there is nothing to compare with.');
		return el('div', {}, el('table', { className: 'copy-table' },
			el('thead', {}, el('tr', {}, el('th', {}), el('th', {}, 'Original'), el('th', {}, 'Copy'), el('th', {}, 'Change'))),
			el('tbody', {},
				row('Size', o ? formatSize(o.size) : '-', formatSize(c.size), o ? change(pct(o.size, c.size)) : ''),
				row('Format', fmt(o), fmt(c)),
				row('Video / audio', codecs(o), codecs(c)),
				row('Resolution', res(o), res(c)),
				row('Duration', o ? fmtDur(o.duration) : '-', fmtDur(c.duration)),
				row('Bitrate', o ? fmtRate(o.bitrate) : '-', fmtRate(c.bitrate), o ? change(pct(o.bitrate, c.bitrate)) : ''))), note);
	}

	/** Plays the finished copy right here in the browser, with the player settings from Settings. */
	function playCopy(j) {
		const ps = BA.player.get();
		const v = el('video', { src: 'api/file.php?copy=' + j.id, controls: true, autoplay: true, playsInline: true });
		v.volume = ps.volume;
		v.muted = ps.muted;
		v.defaultPlaybackRate = ps.speed;
		v.playbackRate = ps.speed;
		const facts = el('div', { className: 'copy-facts muted small' }, 'Reading the details...');
		const close = () => { v.pause(); v.removeAttribute('src'); v.load(); overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		v.addEventListener('error', () => v.replaceWith(el('p', { className: 'v-missing' }, 'The copy could not be played (is it still on the disk?).')));
		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog copy-player', role: 'dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, j.name + ' (copy)'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
				v, facts));
		document.addEventListener('keydown', onKey);
		document.body.append(overlay);
		api(CONV + '?compare=' + j.id).then((d) => facts.replaceChildren(compareTable(d.original, d.copy, d.original_saved))).catch(() => facts.replaceChildren('Details are not available.'));
	}

	function jobRow(j) {
		const running = j.status === 'running', queued = j.status === 'queued';
		const waiting = j.status === 'done' && !j.resolution;
		const state = queued ? 'Waiting its turn' : running ? 'Converting ' + Math.round(j.progress * 100) + '%' : j.status === 'failed' ? 'Failed: ' + (j.error || '') : j.status === 'cancelled' ? 'Cancelled'
			: j.resolution === 'used' ? 'Done - the library uses the copy' + (j.auto_use && !j.error ? ' and the original is in the Recycle Bin' : '') : j.resolution === 'added' ? 'Done - added as a separate file' : j.resolution === 'discarded' ? 'Done - the copy was moved to the Recycle Bin' : 'Done - waiting for your decision';
		const acts = [];
		if ((j.status === 'failed' || j.status === 'cancelled') && j.dest_path && j.file_exists) {
			acts.push(el('button', { className: 'btn small danger', type: 'button', title: 'Move the file the conversion left behind to the Recycle Bin', onclick: (e) => withLoading(e.currentTarget, async () => { try { await api(CONV, { action: 'remove_leftover', id: j.id }); toast('The leftover file was moved to the Recycle Bin.'); renderJobs(); } catch (err) { toast(err.message, true); } }) }, 'Move the leftover file to the Recycle Bin'));
		}
		if (j.status === 'failed' || j.status === 'cancelled') {
			acts.push(el('button', { className: 'btn small', type: 'button', title: 'Take this entry off the list', onclick: async () => { try { await api(CONV, { action: 'dismiss', id: j.id }); renderJobs(); } catch (e) { toast(e.message, true); } } }, 'Remove from list'));
		}
		if (queued || running) acts.push(el('button', { className: 'btn small danger', type: 'button', onclick: async () => { try { await api(CONV, { action: 'cancel', id: j.id }); renderJobs(); } catch (e) { toast(e.message, true); } } }, 'Cancel'));
		if (j.status === 'done' && j.file_exists && j.resolution !== 'discarded') {
			acts.push(el('button', { className: 'btn small', type: 'button', title: 'Play the copy here in the browser', onclick: () => playCopy(j) }, 'Play the copy'));
		}
		if (waiting && j.file_exists) {
			acts.push(el('button', { className: 'btn small primary', type: 'button', title: 'The library entry points to the new file', onclick: () => useDialog(j) }, 'Use the new file'));
			acts.push(el('button', { className: 'btn small', type: 'button', title: 'Keep the original entry and add the copy next to it', onclick: (e) => withLoading(e.currentTarget, () => resolveJob(j, 'add', false)) }, 'Add as a separate file'));
			acts.push(el('button', { className: 'btn small danger', type: 'button', title: 'Move the copy to the Recycle Bin, keep only the original', onclick: (e) => withLoading(e.currentTarget, () => resolveJob(j, 'discard', false)) }, 'Delete the copy'));
		}
		if (waiting && !j.file_exists) {
			acts.push(el('span', { className: 'muted small' }, 'The copy is no longer on the disk.'));
			acts.push(el('button', { className: 'btn small', type: 'button', title: 'Take this entry off the list', onclick: async () => { try { await api(CONV, { action: 'dismiss', id: j.id }); renderJobs(); } catch (e) { toast(e.message, true); } } }, 'Remove from list'));
		}
		return el('div', { className: 'cj-row' },
			el('div', { className: 'cj-top' }, el('div', { className: 'cj-name', title: j.original_path }, j.name), el('div', { className: 'muted small' }, sizeNote(j))),
			running || queued ? el('div', { className: 'progress' + (running ? ' active' : '') }, el('i', { style: { width: Math.round(j.progress * 100) + '%' } })) : null,
			el('div', { className: 'muted small' }, state + (j.how ? '  ·  ' + HOW[j.how] : '') + (j.quality === 'best' && j.how === 'video' ? '  ·  best quality' : '')),
			j.dest_path && j.status === 'done' && j.resolution !== 'discarded' ? el('div', { className: 'muted small', title: j.dest_path }, 'Copy: ' + j.dest_path) : null,
			j.status === 'done' && j.error ? el('div', { className: 'cj-warn small' }, 'Note: ' + j.error) : null,
			j.status === 'failed' && j.dest_path && j.file_exists ? el('div', { className: 'cj-warn small', title: j.dest_path }, 'Left behind: ' + j.dest_path) : null,
			acts.length ? el('div', { className: 'cj-acts' }, ...acts) : null);
	}

	async function renderJobs() {
		let d;
		try { d = await api(CONV); } catch (e) { return; }
		$('cj-problems').replaceChildren(...(d.problems && d.problems.length ? [el('div', { className: 'cj-problems' },
			el('strong', {}, 'Problems the list could not show'),
			...d.problems.map((p) => el('div', { className: 'small' }, p)),
			el('button', { className: 'btn small', type: 'button', onclick: async () => { try { await api(CONV, { action: 'clear_problems' }); renderJobs(); } catch (e) { toast(e.message, true); } } }, 'Dismiss'))] : []));
		$('cj-list').replaceChildren(...(d.jobs.length ? d.jobs.map(jobRow) : [el('p', { className: 'muted small' }, 'No copies yet.')]));
		clearTimeout(cjTimer);
		if (d.active) cjTimer = setTimeout(renderJobs, 2000);
	}
	$('cj-clear').addEventListener('click', async () => { try { const r = await api(CONV, { action: 'clear' }); toast(r.cleared ? 'Cleared ' + plural(r.cleared, 'entry').replace('entrys', 'entries') + '.' : 'Nothing to clear.'); renderJobs(); } catch (e) { toast(e.message, true); } });
	renderJobs();
})();
