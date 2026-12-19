/* Settings page: file fingerprints and "Move library location". */
(function () {
	'use strict';

	const { api, el, toast, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const API = 'api/relocate.php';
	const num = (n) => n.toLocaleString();
	const files = (n) => num(n) + (n === 1 ? ' file' : ' files');

	let signing = false;

	function showSigned(d) {
		$('m-signed').textContent = num(d.signed) + ' of ' + num(d.total) + ' files have a fingerprint';
		$('m-sign').disabled = !signing && d.signed >= d.total;
	}

	async function load() {
		const d = await api(API);
		showSigned(d);
		$('m-folders').replaceChildren(...d.folders.map((f) => el('option', { value: f.path }, files(f.files) + (f.missing ? ', ' + num(f.missing) + ' missing' : ''))));
	}

	/** Runs in short requests, so it can be stopped at any point and what is done is kept. */
	async function sign() {
		if (signing) { signing = false; return; }
		signing = true;
		$('m-sign').textContent = 'Stop';
		let after = 0;
		let failed = 0;
		try {
			while (signing) {
				const r = await api(API, { action: 'sign', after, seconds: 3 });
				after = r.after;
				failed += r.failed;
				showSigned(r);
				if (r.stopped) { toast('Stopped: many files in a row could not be read. Is the drive still connected?', true); break; }
				if (r.finished) { toast(failed ? 'Done. ' + files(failed) + ' could not be read.' : 'All files have a fingerprint.'); break; }
			}
		} catch (e) { toast(e.message, true); }
		signing = false;
		$('m-sign').textContent = 'Create fingerprints';
		load().catch((e) => toast(e.message, true));
	}

	const examples = (title, list, total) => (total ? el('div', {}, el('p', { className: 'small' }, title),
		el('ul', { className: 'small muted' }, ...list.map((p) => el('li', {}, p)), total > list.length ? el('li', {}, '... and ' + num(total - list.length) + ' more') : null)) : null);

	function showPreview(p) {
		const box = $('m-result');
		if (!p.files) {
			return box.replaceChildren(el('p', { className: 'muted small' }, 'No files in the library are inside ' + p.from + '.'));
		}
		const picks = p.choices.map((c) => ({
			id: c.id,
			select: el('select', {}, el('option', { value: '' }, 'Leave as it is'), ...c.options.map((o) => el('option', { value: o }, o))),
			old: c.old,
		}));
		const apply = el('button', { className: 'btn primary', type: 'button' }, 'Move ' + files(p.files - p.clashes));
		apply.addEventListener('click', () => {
			if (!confirm('Point the library at ' + p.to + '?' + (p.missing ? '\n\n' + files(p.missing) + ' will be shown as missing.' : ''))) return;
			withLoading(apply, async () => {
				try {
					const choices = Object.fromEntries(picks.filter((x) => x.select.value).map((x) => [x.id, x.select.value]));
					const r = await api(API, { action: 'apply', from: p.from, to: p.to, choices, confirm: 'MOVE' });
					box.replaceChildren(el('p', {}, 'Moved ' + files(r.moved) + (r.left ? '; ' + files(r.left) + ' left as they were' : '') + '.'),
						r.backup ? el('p', { className: 'muted small' }, 'The database as it was before: ' + r.backup) : null);
					await load();
				} catch (e) { toast(e.message, true); }
			});
		});
		box.replaceChildren(...[
			el('p', {}, el('strong', {}, files(p.files)), ' in ' + p.from + ' → ' + p.to),
			el('ul', { className: 'small' },
				el('li', {}, num(p.by_path) + ' found at the new place'),
				p.by_fingerprint ? el('li', {}, num(p.by_fingerprint) + ' found elsewhere in the new folder by fingerprint') : null,
				p.choices.length ? el('li', {}, num(p.choices.length) + ' with several identical copies (choose below)') : null,
				p.missing ? el('li', {}, num(p.missing) + ' not found (they get the new path and show as missing)') : null,
				p.clashes ? el('li', {}, num(p.clashes) + ' already in the library at the new path (left as they are)') : null),
			examples('Not found, for example:', p.missing_examples, p.missing),
			examples('Already in the library, for example:', p.clash_examples, p.clashes),
			...picks.map((x) => el('label', { className: 'small' }, x.old, x.select)),
			el('div', { className: 'set-foot' }, apply)].filter(Boolean));
	}

	$('m-sign').addEventListener('click', sign);
	$('m-form').addEventListener('submit', (e) => {
		e.preventDefault();
		$('m-result').replaceChildren(el('p', { className: 'muted spin' }, 'Checking...'));
		api(API, { action: 'preview', from: $('m-from').value, to: $('m-to').value }).then(showPreview)
			.catch((err) => { $('m-result').replaceChildren(); toast(err.message, true); });
	});
	for (const id of ['m-from', 'm-to']) $(id).addEventListener('input', () => $('m-result').replaceChildren()); // a preview belongs to what was typed
	load().catch((e) => toast(e.message, true));
})();
