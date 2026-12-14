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

	const photoUrl = (termId, photo) => 'photo.php?id=' + termId + '&v=' + encodeURIComponent(photo); // the name changes on every upload

	function faceEl(termId, name, photo, fullName, size) {
		return el('img', {
			className: 'face', src: photoUrl(termId, photo), alt: '', loading: 'lazy', draggable: false,
			style: size ? { width: size + 'px', height: size + 'px' } : null,
			dataset: { hoverSrc: photoUrl(termId, photo), hoverName: name, hoverSub: fullName || '' },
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

	// ---- bound tags: the dialog used by the Tag Manager ----
	/** Pick the terms that come along with `term`. `categories` is the tree from api/taxonomy.php; `onSaved` reloads the page's list. */
	function openBind(categories, term, onSaved) {
		const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
		const plural = (n, one) => n + ' ' + one + (n === 1 ? '' : 's');
		const allTerms = categories.flatMap((c) => c.terms);
		const picked = new Set(term.bound);
		const close = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		const list = el('div', { className: 'dialog-scroll bind-list' });
		const search = el('input', { type: 'search', placeholder: 'Search tags...', autocomplete: 'off', oninput: () => draw() });
		const chosen = el('p', { className: 'small merge-summary' });

		function summarize() {
			const names = allTerms.filter((t) => picked.has(t.id)).map((t) => t.name);
			chosen.textContent = names.length ? 'Adding "' + term.name + '" also adds: ' + names.join(', ') : 'Nothing bound to "' + term.name + '".';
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
					const r = await api('api/taxonomy.php', { action: 'term_bind', id: term.id, bound_ids: [...picked] });
					close();
					await onSaved();
					toast('Saved.' + (r.files ? ' Added the bound tags to ' + plural(r.files, 'file') + ' that already had "' + term.name + '".' : ''));
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Save');

		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog merge-dialog bind-dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, 'Tags bound to "' + term.name + '"'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '×')),
				el('p', { className: 'hint' }, 'Ticked tags are added automatically whenever "' + term.name + '" is added to a file.'
					+ (term.count ? ' Saving also adds them to the ' + plural(term.count, 'file') + ' that already ' + (term.count === 1 ? 'has' : 'have') + ' it.' : '')
					+ ' Removing "' + term.name + '" from a file removes them too.'),
				search, list, chosen,
				el('div', { className: 'dialog-foot' }, el('button', { className: 'btn', type: 'button', onclick: close }, 'Cancel'), save)));
		document.body.append(overlay);
		document.addEventListener('keydown', onKey);
		draw();
		summarize();
		search.focus();
	}

	window.BA = { api, el, toast, formatSize, formatDuration, debounce, withLoading, faceEl, photoUrl, player, openBind };
})();
