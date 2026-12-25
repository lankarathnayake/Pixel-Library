/* Button labels become icons. The label stays as the tooltip and screen-reader name; labels not listed keep their text. */
(function () {
	'use strict';

	const ICONS = {
		plus: 'M12 5v14M5 12h14',
		x: 'M6 6l12 12M18 6L6 18',
		check: 'M4 12l5 5L20 6',
		checks: 'M2 12l5 5L17 7M13 17l1 0L22 9',
		save: 'M5 3h11l3 3v15H5zM8 3v5h7V3M8 21v-7h8v7',
		trash: 'M4 7h16M9 7V4h6v3M6 7l1 14h10l1-14M10 11v6M14 11v6',
		eject: 'M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0M8 12h8',
		pencil: 'M4 20l4-1L20 7l-3-3L5 16zM14 7l3 3',
		stop: 'M6 6h12v12H6z',
		search: 'M4 11a7 7 0 1 0 14 0a7 7 0 1 0-14 0M16 16l5 5',
		refresh: 'M20 11a8 8 0 0 0-14-5L4 8M4 3v5h5M4 13a8 8 0 0 0 14 5l2-2M20 21v-5h-5',
		undo: 'M9 14L4 9l5-5M4 9h10a6 6 0 0 1 0 12h-3',
		download: 'M12 4v11M7 10l5 5 5-5M5 20h14',
		upload: 'M12 16V5M7 10l5-5 5 5M5 20h14',
		copy: 'M9 9h11v12H9zM5 15H4V3h11v1',
		play: 'M7 5l12 7-12 7z',
		move: 'M3 12h14M12 6l6 6-6 6M21 4v16',
		merge: 'M6 4v4a6 6 0 0 0 6 6 6 6 0 0 0 6-6V4M12 14v7',
		link: 'M10 14a4 4 0 0 0 6 0l3-3a4 4 0 0 0-6-6l-1 1M14 10a4 4 0 0 0-6 0l-3 3a4 4 0 0 0 6 6l1-1',
		tickAll: 'M4 4h16v16H4zM8 12l3 3 5-6',
		untick: 'M4 4h16v16H4z',
		excludeAll: 'M4 4h16v16H4zM8 12h8',
		excludeNone: 'M4 4h16v16H4zM8 12h8M3 21L21 3',
		filterOff: 'M3 5h12l-5 6v7l-3-2v-5zM16 14l5 5M21 14l-5 5',
		tagPlus: 'M3 3h8l9 9-8 8-9-9zM7.5 7.5h0M15 3h6M18 0v6',
		tagMinus: 'M3 3h8l9 9-8 8-9-9zM7.5 7.5h0M15 3h6',
		listPlus: 'M3 6h12M3 12h8M3 18h8M18 12v8M14 16h8',
		fields: 'M3 5h18v5H3zM3 14h18v5H3z',
		wand: 'M4 20L15 9M17 3v4M15 5h4M20 11v3M9 4v3',
		more: 'M6 7l6 6 6-6M6 13l6 6 6-6',
		film: 'M3 5h18v14H3zM7 5v14M17 5v14M3 12h4M17 12h4',
		folder: 'M3 6h6l2 2h10v11H3z',
		clock: 'M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0M12 7v5l3 2',
		sliders: 'M4 7h16M4 17h16M9 4v6M15 14v6',
		gear: 'M9 12a3 3 0 1 0 6 0a3 3 0 1 0-6 0M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M19 5l-2 2M7 17l-2 2',
		home: 'M3 11l9-8 9 8M5 10v11h5v-6h4v6h5V10',
		grid: 'M3 3h8v8H3zM13 3h8v8h-8zM3 13h8v8H3zM13 13h8v8h-8z',
		copies: 'M4 4h11v11H4zM9 9h11v11H9z',
		up: 'M12 19V5M5 12l7-7 7 7',
		drive: 'M3 13h18v7H3zM3 13l3-9h12l3 9M7 16.5h0',
		open: 'M14 4h6v6M20 4l-9 9M18 14v6H4V6h6',
		arrow: 'M4 12h16M13 5l7 7-7 7',
		text: 'M5 6V4h14v2M12 4v16M9 20h6',
		textOff: 'M5 6V4h14v2M12 4v16M9 20h6M3 21L21 3',
	};

	// first match wins
	const RULES = [
		[/^configuration$/i, 'gear'], [/^(← )?library$/i, 'grid'], [/^(← )?home$/i, 'home'], [/^categories$/i, 'grid'], [/^find duplicates$/i, 'copies'],
		[/^add to playlist$/i, 'listPlus'], [/^add ticked$/i, 'checks'], [/^(add( (files|category|tag|field|list|to library))?|create)$/i, 'plus'],
		[/^(cancel|×)$/i, 'x'], [/^save( to playlists folder)?$/i, 'save'], [/^apply$/i, 'tagPlus'], [/^(done|remember)$/i, 'check'],
		[/^remove( ticked)? from( the)? library$/i, 'eject'], [/^remove$/i, 'tagMinus'],
		[/^delete( (selected|category|tag|playlist|from disk|ticked from disk))?$/i, 'trash'],
		[/^rename$/i, 'pencil'], [/^stop$/i, 'stop'], [/^scan for identical files$/i, 'search'],
		[/^(rescan.*|check for missing files|retry)$/i, 'refresh'], [/^reset.*$/i, 'undo'], [/^undo( selected)?$/i, 'undo'],
		[/^download.*$/i, 'download'], [/^upload( photo)?$/i, 'upload'], [/^copy( link)?$/i, 'copy'],
		[/^move$/i, 'move'], [/^merge$/i, 'merge'], [/^bind tags$/i, 'link'],
		[/^(select all( shown)?|tick all)$/i, 'tickAll'], [/^(clear|none)$/i, 'untick'], [/^clear filters$/i, 'filterOff'], [/^exclude all$/i, 'excludeAll'], [/^exclude none$/i, 'excludeNone'],
		[/^auto tag( these)?$/i, 'wand'], [/^custom fields$/i, 'fields'], [/^(load more|show more groups)$/i, 'more'],
		[/^(re)?generate previews$/i, 'film'], [/^folders \/ rescan$/i, 'folder'], [/^go to last watched$/i, 'clock'], [/^display$/i, 'sliders'],
		[/^↑ up$/i, 'up'], [/^drives$/i, 'drive'], [/^open$/i, 'open'], [/^go$/i, 'arrow'], [/^hide text$/i, 'textOff'], [/^show text$/i, 'text'],
	];
	const NS = 'http://www.w3.org/2000/svg';
	const SELECTOR = 'button.btn, a.btn';

	function svg(name) {
		const s = document.createElementNS(NS, 'svg');
		s.setAttribute('viewBox', '0 0 24 24');
		s.setAttribute('class', 'ic');
		s.setAttribute('aria-hidden', 'true');
		const p = document.createElementNS(NS, 'path');
		p.setAttribute('d', ICONS[name]);
		s.append(p);
		return s;
	}

	function span(cls, text) {
		const n = document.createElement('span');
		n.className = cls;
		n.textContent = text;
		return n;
	}

	function iconify(b) {
		if (b.querySelector(':scope > svg.ic') || b.children.length) return;
		let label = b.textContent.trim().replace(/^\+ /, '');
		if (!label) return;
		const counted = label.match(/^(.*?)\s*\((\d[\d,]*)[^)]*\)(?:\.\.\.|…)?$/); // "Undo (2 tags)" keeps the 2
		const count = counted ? counted[2] : '';
		if (counted) label = counted[1];
		label = label.replace(/(\.\.\.|…)$/, '').trim();
		const player = label.match(/^(?:▶|Play in) ?(.+)$/); // two players need their names to be told apart
		const rule = player ? [null, 'play'] : RULES.find(([re]) => re.test(label));
		if (!rule) return;

		if (!b.title || b.title !== b.dataset.tip) b.dataset.hint = b.title || '';
		const name = (player ? (player[1] === 'Play' ? 'Play' : 'Play in ' + player[1]) : label) + (count ? ' (' + count + ')' : '');
		const tip = name + (b.dataset.hint ? ' - ' + b.dataset.hint : '');
		b.title = tip;
		b.dataset.tip = tip;
		b.setAttribute('aria-label', name);
		b.replaceChildren(svg(rule[1]), ...(player && player[1] !== 'Play' ? [span('ic-t', player[1])] : []), ...(count ? [span('ic-t', count)] : []));
	}

	function sweep(node) {
		if (node.nodeType !== 1) return;
		if (node.matches(SELECTOR)) iconify(node);
		node.querySelectorAll(SELECTOR).forEach(iconify);
	}

	new MutationObserver((changes) => {
		for (const c of changes) {
			const host = (c.target.nodeType === 1 ? c.target : c.target.parentElement)?.closest(SELECTOR);
			if (host) iconify(host);
			c.addedNodes.forEach(sweep);
		}
	}).observe(document.body, { childList: true, subtree: true, characterData: true });
	sweep(document.body);
})();
