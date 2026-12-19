/* Shared helpers for the library and manage pages. Exposes window.BA. */
(function () {
	'use strict';

	const csrf = document.querySelector('meta[name="csrf"]').content;

	// ---- global "something is loading" bar --------------------------------------------------------
	// Shown only if requests are still running after a short delay, so quick ones never flash it.
	let inflight = 0;
	let busyTimer = null;
	function busyStart() {
		if (++inflight === 1) busyTimer = setTimeout(() => document.body.classList.add('busy'), 250);
	}
	function busyEnd() {
		if (inflight > 0 && --inflight === 0) {
			clearTimeout(busyTimer);
			document.body.classList.remove('busy');
		}
	}

	/** JSON request to an api/ endpoint. Pass `body` to POST, omit for GET. Throws Error(message) on failure. */
	async function api(url, body) {
		const opts = body === undefined ? {} : {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
			body: JSON.stringify(body),
		};
		busyStart();
		try {
			let res, data;
			try {
				res = await fetch(url, opts);
				data = await res.json();
			} catch (e) {
				throw new Error(res ? 'Unexpected server response (' + res.status + ').' : 'Could not reach the server.');
			}
			if (!data.success) {
				const err = new Error(data.message || 'Request failed.');
				err.data = data; // extra details the server sent with the error (e.g. which names conflict)
				throw err;
			}
			return data;
		} finally {
			busyEnd();
		}
	}

	/**
	 * Runs fn() while showing a spinner on the button. Ignores clicks while it is already running
	 * (so a double click can't fire the action twice). `btn` may be null.
	 */
	async function withLoading(btn, fn) {
		if (!btn) return fn();
		if (btn.classList.contains('loading')) return undefined;
		btn.classList.add('loading');
		btn.setAttribute('aria-busy', 'true');
		try {
			return await fn();
		} finally {
			btn.classList.remove('loading');
			btn.removeAttribute('aria-busy');
		}
	}

	/** el('div', {className:'x', onclick: fn, dataset:{a:1}}, child, 'text', ...) */
	function el(tag, props, ...kids) {
		const node = document.createElement(tag);
		for (const [k, v] of Object.entries(props || {})) {
			if (v === undefined || v === null || v === false) continue;
			if (k === 'dataset') Object.assign(node.dataset, v);
			else if (k === 'style' && typeof v === 'object') Object.assign(node.style, v);
			else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
			else if (k in node && k !== 'list') node[k] = v;
			else node.setAttribute(k, v === true ? '' : v);
		}
		for (const kid of kids.flat()) {
			if (kid === null || kid === undefined || kid === false) continue;
			node.append(kid instanceof Node ? kid : document.createTextNode(String(kid)));
		}
		return node;
	}

	let toastTimer;
	function toast(message, isError) {
		const t = document.getElementById('toast');
		t.textContent = message;
		t.className = 'toast' + (isError ? ' error' : '');
		t.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(() => { t.hidden = true; }, isError ? 7000 : 3500);
	}

	function formatSize(bytes) {
		if (bytes < 1024) return bytes + ' B';
		const units = ['KB', 'MB', 'GB', 'TB'];
		let v = bytes / 1024, i = 0;
		while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
		return (v >= 100 ? v.toFixed(0) : v.toFixed(1)) + ' ' + units[i];
	}

	/** 75 -> "1:15", 3725 -> "1:02:05" */
	function formatDuration(seconds) {
		const s = Math.max(0, Math.round(seconds));
		const h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
		const pad = (n) => String(n).padStart(2, '0');
		return h ? h + ':' + pad(m) + ':' + pad(sec) : m + ':' + pad(sec);
	}

	function debounce(fn, ms) {
		let t;
		return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
	}

	// ---- actor faces --------------------------------------------------------------------------------
	// Where an actor is shown by name, an actor WITH a photo gets a small round photo beside the name; hovering the photo shows
	// a card with the big photo and the name (and full name). Anything with data-hover-src gets the card.

	const photoUrl = (termId, photo, small) => 'api/profile_photo.php?id=' + termId + '&v=' + encodeURIComponent(photo) + (small ? '&small=128' : ''); // the name changes on every upload

	function faceEl(termId, name, photo, size) {
		return el('img', {
			className: 'face', src: photoUrl(termId, photo), alt: '', loading: 'lazy', draggable: false,
			style: size ? { width: size + 'px', height: size + 'px' } : null,
			dataset: { hoverSrc: photoUrl(termId, photo), hoverName: name, hoverSub: '' },
		});
	}

	let card = null, cardTimer = null;

	function hideCard() {
		clearTimeout(cardTimer);
		if (card) card.hidden = true;
	}

	function showCard(target) {
		if (!card) {
			card = el('div', { className: 'hovercard', hidden: true, 'aria-hidden': 'true' },
				el('img', { alt: '' }), el('div', { className: 'hc-name' }), el('div', { className: 'hc-sub' }));
			document.body.append(card);
		}
		const d = target.dataset;
		card.querySelector('img').src = d.hoverSrc;
		card.querySelector('.hc-name').textContent = d.hoverName;
		const sub = card.querySelector('.hc-sub');
		sub.textContent = d.hoverSub;
		sub.hidden = !d.hoverSub;
		card.hidden = false;
		const r = target.getBoundingClientRect(), w = card.offsetWidth, h = card.offsetHeight;
		const left = Math.min(window.innerWidth - w - 8, Math.max(8, r.left + r.width / 2 - w / 2));
		const below = r.bottom + 8 + h <= window.innerHeight;
		card.style.left = left + 'px';
		card.style.top = Math.max(8, below ? r.bottom + 8 : r.top - h - 8) + 'px';
	}

	document.addEventListener('mouseover', (e) => {
		const t = e.target.closest && e.target.closest('[data-hover-src]');
		if (!t) return;
		clearTimeout(cardTimer);
		cardTimer = setTimeout(() => showCard(t), 120);
	});
	document.addEventListener('mouseout', (e) => {
		if (e.target.closest && e.target.closest('[data-hover-src]')) hideCard();
	});
	window.addEventListener('scroll', hideCard, true);

	document.body.append(el('div', { id: 'busybar', 'aria-hidden': 'true' }, el('i')));

	// ---- video player settings: kept in this browser, shared by the library (which applies them) and the Settings page ----
	const PLAYER_KEY = 'pixel-library.player';
	const PLAYER_DEFAULTS = { volume: 1, muted: false, speed: 1, autoplay: true, autoNext: false, remember: true };

	function normalizePlayer(s) {
		s = s || {};
		const num = (v, lo, hi, d) => { const n = Number(v); return Number.isFinite(n) ? Math.min(hi, Math.max(lo, n)) : d; };
		const bool = (v, d) => (typeof v === 'boolean' ? v : d);
		return {
			volume: Math.round(num(s.volume, 0, 1, PLAYER_DEFAULTS.volume) * 100) / 100,
			muted: bool(s.muted, PLAYER_DEFAULTS.muted),
			speed: Math.round(num(s.speed, 0.25, 4, PLAYER_DEFAULTS.speed) * 100) / 100,
			autoplay: bool(s.autoplay, PLAYER_DEFAULTS.autoplay),
			autoNext: bool(s.autoNext, PLAYER_DEFAULTS.autoNext),
			remember: bool(s.remember, PLAYER_DEFAULTS.remember),
			quick: typeof s.quick === 'string' ? s.quick.slice(0, 30) : '', // what the quick play button on a library card opens: '' = first player found, 'browser', or a player key
		};
	}

	const player = {
		defaults: PLAYER_DEFAULTS,
		get() {
			try { return normalizePlayer(JSON.parse(localStorage.getItem(PLAYER_KEY) || '{}')); } catch (e) { return normalizePlayer({}); }
		},
		/** Merges the given values into the stored settings and returns the result. */
		save(patch) {
			const next = normalizePlayer(Object.assign({}, player.get(), patch));
			try { localStorage.setItem(PLAYER_KEY, JSON.stringify(next)); } catch (e) { /* storage blocked: the settings just do not persist */ }
			return next;
		},
		reset() {
			try { localStorage.removeItem(PLAYER_KEY); } catch (e) { /* ignore */ }
			return normalizePlayer({});
		},
	};

	// ---- bound tags: the bind dialog opened from a tag's gear ----
	/** Pick the terms that come along with `term`. `categories` is the tree from api/taxonomy.php; `onSaved` reloads the page's list. */
	function openBind(categories, term, onSaved, kind) {
		const corner = kind === 'corner';
		const profile = kind === 'profile';
		const info5 = kind === 'info5';
		const info4 = kind === 'info4'; // only profile is display only; bound, corner, info IV and info V tags follow the tag onto files
		const showOnly = profile;
		const here = corner ? 'corner' : info5 ? 'info5' : info4 ? 'info4' : profile ? 'profile' : 'bound';
		const name = labels[here];
		const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
		const plural = (n, one) => n + ' ' + one + (n === 1 ? '' : 's');
		const allTerms = categories.flatMap((c) => c.terms);
		const picked = new Set(term[here] || []);
		const close = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		const list = el('div', { className: 'dialog-scroll bind-list' });
		const search = el('input', { type: 'search', placeholder: 'Search tags...', autocomplete: 'off', oninput: () => draw() });
		const chosen = el('div', { className: 'bind-chosen' });

		/** Moves one tag to another kind right away (saved), and drops it from this list. */
		async function moveTo(t, to) {
			try {
				const r = await api('api/taxonomy.php', { action: 'move_link', id: term.id, tag_id: t.id, from: here, to });
				picked.delete(t.id);
				term[here] = (term[here] || []).filter((x) => x !== t.id);
				term[to] = [...(term[to] || []), t.id];
				summarize();
				draw();
				toast('Moved "' + t.name + '" to ' + labels[to] + '.' + (r.files ? ' Added it to ' + plural(r.files, 'file') + ' that already had "' + term.name + '".' : ''));
				await onSaved();
			} catch (err) { toast(err.message, true); }
		}

		/** The tags added so far, on top, each with a x to take it off again and a list to move it to another kind. */
		function summarize() {
			const added = allTerms.filter((t) => picked.has(t.id)).sort(byName);
			const remove = (t) => () => { picked.delete(t.id); summarize(); draw(); };
			const others = ['bound', 'corner', 'info4', 'info5', 'profile'].filter((k) => k !== here);
			const mover = (t) => {
				if (!(term[here] || []).includes(t.id)) return null; // only a saved tag can be moved; an unsaved one is just unticked
				const sel = el('select', { className: 'bind-move', title: 'Move to another kind', onchange: () => { const to = sel.value; sel.value = ''; if (to) moveTo(t, to); } },
					el('option', { value: '' }, 'Move to...'), ...others.map((k) => el('option', { value: k }, labels[k])));
				return sel;
			};
			chosen.replaceChildren(
				el('div', { className: 'bind-chosen-head' }, added.length ? 'Added (' + added.length + ')' : 'None added yet'),
				...(added.length ? [el('div', { className: 'bind-chips' }, ...added.map((t) => el('span', { className: 'bind-chip', title: t.name },
					el('span', { className: 'bind-chip-name' }, t.name),
					mover(t),
					el('button', { type: 'button', 'aria-label': 'Remove ' + t.name, title: 'Remove', onclick: remove(t) }, '×'))))] : []));
		}

		function draw() {
			const q = search.value.trim().toLowerCase();
			list.replaceChildren(...categories.map((c) => {
				const terms = c.terms.filter((t) => t.id !== term.id && t.name.toLowerCase().includes(q)).sort(byName);
				if (!terms.length) return null;
				return el('div', {}, el('h4', {}, c.name), ...terms.map((t) => el('label', { className: 'merge-opt' },
					el('input', { type: 'checkbox', checked: picked.has(t.id), onchange: (e) => { e.target.checked ? picked.add(t.id) : picked.delete(t.id); summarize(); } }),
					el('span', { className: 'merge-name' }, t.name))));
			}).filter(Boolean));
		}

		const save = el('button', {
			className: 'btn primary', type: 'button',
			onclick: (e) => withLoading(e.currentTarget, async () => {
				try {
					const r = corner
						? await api('api/taxonomy.php', { action: 'term_corner', id: term.id, corner_ids: [...picked] })
						: info5
							? await api('api/taxonomy.php', { action: 'term_info5', id: term.id, info5_ids: [...picked] })
						: info4
							? await api('api/taxonomy.php', { action: 'term_info4', id: term.id, info4_ids: [...picked] })
						: profile
							? await api('api/taxonomy.php', { action: 'term_profile', id: term.id, profile_ids: [...picked] })
							: await api('api/taxonomy.php', { action: 'term_bind', id: term.id, bound_ids: [...picked] });
					close();
					await onSaved();
					toast('Saved.' + (r.files ? ' Added the ' + lower(name) + ' to ' + plural(r.files, 'file') + ' that already had "' + term.name + '".' : ''));
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Save');

		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog merge-dialog bind-dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, name + ' of "' + term.name + '"'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
				el('p', { className: 'hint' }, showOnly
					? 'Ticked tags are shown on the card of "' + term.name + '" (' + 'bottom right' + '). They are only a description: nothing is added to any file.'
					: 'Ticked tags are added automatically whenever "' + term.name + '" is added to a file' + (corner ? ' (and shown at the top left of its card).' : info4 ? ' (and shown at the top right of its card).' : info5 ? ' (and shown as a small row above its name).' : '.')
						+ (term.count ? ' Saving also adds them to the ' + plural(term.count, 'file') + ' that already ' + (term.count === 1 ? 'has' : 'have') + ' it.' : '')
						+ ' Removing "' + term.name + '" from a file removes them too.'),
				chosen, search, list,
				el('div', { className: 'dialog-foot' }, el('button', { className: 'btn', type: 'button', onclick: close }, 'Cancel'), save)));
		document.body.append(overlay);
		document.addEventListener('keydown', onKey);
		draw();
		summarize();
		search.focus();
	}

	const categoryPicture = (id, stored, kind, small) => 'api/category_photo.php?id=' + id + '&kind=' + (kind || 'photo') + '&v=' + encodeURIComponent(stored) + (small ? '&small=128' : ''); // new name on every upload

	/**
	 * A picture with upload / drop / remove, saved straight away. `url` takes the multipart POST with `fields`;
	 * `src()` is the current picture or null; `changed(storedName|null)` runs after a save.
	 */
	function picturePicker({ url, fields, src, letter, hint, changed }) {
		const view = el('div', { className: 'photo', title: 'Drop an image here' });
		const file = el('input', { type: 'file', accept: 'image/jpeg,image/png,image/gif,image/webp', hidden: true });
		const upload = el('button', { className: 'btn small', type: 'button', onclick: () => file.click() }, 'Upload...');
		const remove = el('button', { className: 'btn small', type: 'button', onclick: () => send({ action: 'remove' }, remove) }, 'Remove');
		const show = () => {
			const now = src();
			view.replaceChildren(now ? el('img', { className: 'avatar big', src: now, alt: '' }) : el('span', { className: 'avatar ph big' }, [...letter][0].toUpperCase()));
			remove.disabled = !now;
		};
		const send = (extra, button) => withLoading(button, async () => {
			const fd = new FormData();
			for (const [k, v] of Object.entries({ ...fields, ...extra })) fd.append(k, v);
			try {
				const res = await fetch(url, { method: 'POST', headers: { 'X-CSRF-Token': csrf }, body: fd });
				const data = await res.json().catch(() => ({ message: 'Unexpected server response (' + res.status + ').' }));
				if (!data.success) throw new Error(data.message || 'Upload failed.');
				await changed(extra.photo ? data.photo : null);
				show();
				if (extra.photo) toast('Picture saved.');
			} catch (e) { toast(e.message, true); }
		});
		const take = (f) => {
			if (!f) return;
			if (f.size > 5 * 1024 * 1024) return toast('The picture is too large (max 5 MB).', true);
			send({ photo: f }, upload);
		};
		file.addEventListener('change', () => { take(file.files[0]); file.value = ''; });
		view.addEventListener('dragover', (e) => { e.preventDefault(); view.classList.add('over'); });
		view.addEventListener('dragleave', () => view.classList.remove('over'));
		view.addEventListener('drop', (e) => { e.preventDefault(); view.classList.remove('over'); take(e.dataTransfer.files[0]); });
		show();
		return el('div', { className: 'photo-box' }, view, el('div', { className: 'photo-actions' }, el('div', {}, upload, ' ', remove),
			el('span', { className: 'muted small' }, hint + ' JPG, PNG, WebP or GIF, up to 5 MB, or drop it on the picture.'), file));
	}

	/** The names shown for bound and profile tags (a setting; these are the defaults until the server answers). */
	const labels = { bound: 'Tag info I', profile: 'Tag info III', corner: 'Tag card info II', info4: 'Tag card info IV', info5: 'Tag info V' };
	const setLabels = (l) => { if (l) Object.assign(labels, l); };
	const lower = (s) => s.toLowerCase();
	const labelsReady = api('api/taxonomy.php?labels=1').then((d) => setLabels(d.labels)).catch(() => {});

	window.BA = { labels, setLabels, lower, labelsReady, api, el, toast, picturePicker, categoryPicture, formatSize, formatDuration, debounce, withLoading, faceEl, photoUrl, player, openBind };
})();
