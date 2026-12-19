/* "Make a playable copy" dialog: asks where to save and how good, then queues the videos (converted one after the other by a background worker). */
(function () {
	'use strict';

	const { api, el, toast, withLoading } = BA;
	const KEY = 'pixel-library.convert';
	const plural = (n, one) => n.toLocaleString() + ' ' + one + (n === 1 ? '' : 's');

	function remembered() {
		try { return Object.assign({ quality: 'fast', where: 'same', dir: '', swap: true }, JSON.parse(localStorage.getItem(KEY) || '{}')); } catch (e) { return { quality: 'fast', where: 'same', dir: '', swap: true }; }
	}

	/** items: library items (id, name) of videos. */
	function convertDialog(items) {
		const videos = items.filter((i) => i.type === undefined || i.type === 'video');
		if (!videos.length) return toast('Select some videos first.', true);
		const mem = remembered();
		const close = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		const where = el('select', {}, el('option', { value: 'same' }, 'Next to the original'), el('option', { value: 'dir' }, 'In this folder:'));
		const dir = el('input', { type: 'text', placeholder: 'E:\\Converted', spellcheck: false, autocomplete: 'off', value: mem.dir });
		const quality = el('select', {},
			el('option', { value: 'fast' }, 'Fast - uses the graphics card'),
			el('option', { value: 'best' }, 'Best quality - uses the CPU, much slower'));
		const swap = el('input', { type: 'checkbox', checked: mem.swap !== false });
		where.value = mem.where;
		quality.value = mem.quality;
		const sync = () => { dir.disabled = where.value !== 'dir'; };
		where.addEventListener('change', sync);
		sync();
		const start = el('button', {
			className: 'btn primary', type: 'button',
			onclick: (e) => withLoading(e.currentTarget, async () => {
				if (where.value === 'dir' && !dir.value.trim()) return toast('Type the folder to save the copies in.', true);
				try {
					localStorage.setItem(KEY, JSON.stringify({ quality: quality.value, where: where.value, dir: dir.value.trim(), swap: swap.checked }));
					const r = await api('api/convert.php', { action: 'queue', media_ids: videos.map((v) => v.id), quality: quality.value, dest_dir: where.value === 'dir' ? dir.value.trim() : '', auto_use: swap.checked });
					close();
					const why = r.skipped.length ? ' (' + r.skipped.length + ' skipped: ' + r.skipped[0].reason + ')' : '';
					watch();
					toast(r.queued ? 'Queued ' + plural(r.queued, 'video') + ' - they are converted one after the other. Follow them under Library tools > Playable copies.' + why : 'Nothing was queued' + why + '.', !r.queued);
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Start');
		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog conv-dialog', role: 'dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, 'Make a playable copy'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
				el('p', { className: 'muted small' }, videos.length === 1 ? videos[0].name : plural(videos.length, 'video')),
				el('p', { className: 'hint' }, 'Makes an MP4 (H.264 + AAC) that every browser can play. The original is never changed. Several videos are converted one after the other, not all at once.'),
				el('div', { className: 'pl-row2' }, el('label', {}, 'Save the copy'), el('div', { className: 'pl-ctl' }, where, dir)),
				el('div', { className: 'pl-row2' }, el('label', {}, 'Quality'), el('div', { className: 'pl-ctl' }, quality)),
				el('label', { className: 'check' }, swap, ' When a copy is finished and checks out, switch the library to it and move the original to the Recycle Bin (you can restore it from there). Untick to decide yourself for each copy.'),
				el('p', { className: 'hint small' }, 'When only the container or the sound is the problem, the picture is copied untouched (no quality loss, very fast). Otherwise it is re-encoded, which can change the file size. Subtitles and extra video tracks are not carried over.'),
				el('div', { className: 'set-foot' }, start, el('button', { className: 'btn', type: 'button', onclick: close }, 'Cancel'))));
		document.addEventListener('keydown', onKey);
		document.body.append(overlay);
	}

	// ---- a small status chip while copies are being made or wait for a decision, and a message when one finishes ----
	let chip = null, timer = null, seen = null;

	async function poll() {
		clearTimeout(timer);
		let d;
		try { d = await (await fetch('api/convert.php')).json(); } catch (e) { return; }
		if (!d.success) return;
		const now = new Map(d.jobs.map((j) => [j.id, j]));
		if (seen) {
			for (const j of d.jobs) {
				const was = seen.get(j.id);
				if (!was || (was !== 'queued' && was !== 'running')) continue;
				if (j.status === 'done') toast(j.resolution === 'used' ? 'Converted: ' + j.name + '. The library now uses the copy and the original is in the Recycle Bin.' + (j.error ? ' Note: ' + j.error : '') : 'Playable copy ready: ' + j.name + '. Choose what to do with it under Library tools > Playable copies.' + (j.error ? ' Note: ' + j.error : ''), !!j.error && j.resolution !== 'used');
				else if (j.status === 'failed') toast('Could not convert ' + j.name + ': ' + (j.error || 'ffmpeg failed.'), true);
			}
		}
		seen = new Map(d.jobs.map((j) => [j.id, j.status]));
		const running = d.jobs.find((j) => j.status === 'running');
		const waiting = d.jobs.filter((j) => j.status === 'queued').length;
		const ready = d.jobs.filter((j) => j.status === 'done' && !j.resolution && j.file_exists).length;
		if (!running && !waiting && !ready) {
			if (chip) chip.hidden = true;
			return;
		}
		if (!chip) {
			chip = el('a', { className: 'conv-chip', href: 'library-tools/#conversions', title: 'Open Library tools > Playable copies' });
			document.body.append(chip);
		}
		chip.hidden = false;
		if (running || waiting) {
			const pct = running ? Math.round(running.progress * 100) : 0;
			chip.replaceChildren(
				el('div', { className: 'conv-line' }, 'Converting ' + (running ? running.name : '...') + (running ? ' - ' + pct + '%' : '') + (waiting ? '  (' + waiting + ' more waiting)' : '')),
				el('div', { className: 'progress active' }, el('i', { style: { width: pct + '%' } })));
			timer = setTimeout(poll, 2000);
		} else {
			chip.replaceChildren(el('div', { className: 'conv-line' }, plural(ready, 'converted copy') .replace('copys', 'copies') + ' waiting for your decision'));
			timer = setTimeout(poll, 20000);
		}
	}

	function watch() { poll(); }

	BA.convertDialog = convertDialog;
	watch();
})();
