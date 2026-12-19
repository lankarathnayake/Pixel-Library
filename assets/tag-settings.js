/* Tag settings page: names of the kinds of tag info, tag ratings, Tags-page filters, and the tools that move or clean up tag links. */
(function () {
	'use strict';

	const { api, el, toast, withLoading } = BA;
	const $ = (id) => document.getElementById(id);

	function showRatingText() {
		const name = BA.lower(BA.labels.profile);
		$('r-max-label').textContent = 'Maximum ' + name;
		$('r-hint').textContent = "A tag's rating is 3 stars at most: its own stars plus what its " + name + ' add. Set how many ' + name + ' make one star; they are counted in half stars, rounded down. With 3, a tag with 2 ' + name + ' gets half a star and one with 3 gets a whole star; with 10, 3 ' + name + ' add nothing yet and 5 add half a star.';
	}

	async function initNames() {
		const d = await api('api/taxonomy.php?labels=1');
		BA.setLabels(d.labels);
		const show = () => {
			$('n-bound').value = BA.labels.bound === 'Tag info I' ? '' : BA.labels.bound;
			$('n-profile').value = BA.labels.profile === 'Tag info III' ? '' : BA.labels.profile;
			$('n-corner').value = BA.labels.corner === 'Tag card info II' ? '' : BA.labels.corner;
			$('n-info4').value = BA.labels.info4 === 'Tag card info IV' ? '' : BA.labels.info4;
			$('n-info5').value = BA.labels.info5 === 'Tag info V' ? '' : BA.labels.info5;
			showRatingText();
		};
		show();
		$('n-save').addEventListener('click', async () => {
			try {
				const r = await api('api/taxonomy.php', { action: 'labels', bound: $('n-bound').value, profile: $('n-profile').value, corner: $('n-corner').value, info4: $('n-info4').value, info5: $('n-info5').value });
				BA.setLabels(r.labels);
				show();
				initFilters().catch(() => {});
				$('n-saved').textContent = 'Saved';
			} catch (e) { toast(e.message, true); }
		});
	}

	async function initRating() {
		const box = $('r-max');
		box.value = (await api('api/taxonomy.php')).profile_max;
		box.addEventListener('change', async () => {
			try {
				await api('api/taxonomy.php', { action: 'profile_max', value: box.value });
				$('r-saved').textContent = 'Saved';
			} catch (e) {
				toast(e.message, true);
				box.value = (await api('api/taxonomy.php')).profile_max;
			}
		});
	}

	const filterNames = () => ({ rating: 'Rating', files: 'Files', photo: 'Photo', bound: BA.labels.bound, corner: BA.labels.corner, info4: BA.labels.info4, info5: BA.labels.info5, profile: BA.labels.profile });


	async function initFilters() {
		const d = await api('api/taxonomy.php');
		BA.setLabels(d.labels);
		$('r-filters').replaceChildren(...Object.entries(filterNames()).map(([filter, label]) => {
			const picked = new Set(d.filters[filter]);
			const boxes = d.categories.map((c) => el('label', { className: 'check' },
				el('input', {
					type: 'checkbox', value: c.id, checked: picked.has(c.id),
					onchange: async (e) => {
						if (e.target.checked) picked.add(c.id); else picked.delete(c.id);
						try {
							await api('api/taxonomy.php', { action: 'filter_categories', filter, category_ids: [...picked] });
							toast(label + ' filter saved.');
						} catch (err) { toast(err.message, true); initFilters(); }
					},
				}), ' ' + c.name));
			return el('div', { className: 'filter-row', dataset: { filter } }, el('span', {}, label), el('div', {}, ...boxes));
		}));
	}

	const plural = (n, one) => n.toLocaleString() + ' ' + one + (n === 1 ? '' : 's');
	const TAX = 'api/taxonomy.php';
	const linkKinds = ['bound', 'corner', 'info4', 'info5', 'profile'];

	async function loadLinks() {
		const d = await api(TAX + '?unused_links=1');
		BA.setLabels(d.labels);
		$('t-links-list').replaceChildren(...linkKinds.map((kind) => el('label', { className: 'check' },
			el('input', { type: 'checkbox', value: kind, disabled: d.unused[kind] === 0 }),
			' ' + d.labels[kind] + ': ' + plural(d.unused[kind], 'link') + ' to tags without files')));
	}

	$('t-links-run').addEventListener('click', () => withLoading($('t-links-run'), async () => {
		const kinds = [...document.querySelectorAll('#t-links-list input:checked')].map((i) => i.value);
		if (!kinds.length) return toast('Tick a kind first.', true);
		if (!confirm('Take the links to tags without files off the cards for: ' + kinds.map((k) => BA.labels[k]).join(', ') + '?\n\nThe tags themselves are not deleted.')) return;
		try {
			const r = await api(TAX, { action: 'prune_links', kinds });
			$('t-links-result').textContent = 'Removed ' + Object.entries(r.removed).map(([k, n]) => n.toLocaleString() + ' ' + BA.labels[k]).join(', ') + '.';
			await loadLinks();
		} catch (e) { toast(e.message, true); }
	}));

	async function initMoveAll() {
		const d = await api('api/taxonomy.php');
		BA.setLabels(d.labels);
		const kinds = ['bound', 'corner', 'info4', 'info5', 'profile'];
		const fill = (id, pick) => $(id).replaceChildren(...pick);
		fill('mv-from', kinds.map((k) => el('option', { value: k }, BA.labels[k])));
		fill('mv-to', kinds.map((k) => el('option', { value: k }, BA.labels[k])));
		$('mv-to').value = 'profile';
		$('mv-from').value = 'bound';
		fill('mv-cat', [el('option', { value: '' }, 'All categories'), ...d.categories.map((c) => el('option', { value: String(c.id) }, c.name))]);
		const send = (dry) => api('api/taxonomy.php', { action: 'move_all_links', from: $('mv-from').value, to: $('mv-to').value, category_id: $('mv-cat').value, dry_run: dry });
		const text = (r, verb) => verb + ' ' + plural(r.links, 'link') + ' on ' + plural(r.cards, 'card') + '.';
		$('mv-preview').addEventListener('click', () => withLoading($('mv-preview'), async () => {
			try { $('mv-result').textContent = text(await send(true), 'Would move'); } catch (e) { toast(e.message, true); }
		}));
		$('mv-run').addEventListener('click', () => withLoading($('mv-run'), async () => {
			try {
				const r = await send(true);
				if (!r.links) { $('mv-result').textContent = 'Nothing to move.'; return; }
				if (!confirm(text(r, 'Move') + '\n\nFrom ' + BA.labels[$('mv-from').value] + ' to ' + BA.labels[$('mv-to').value] + '.')) return;
				const done = await send(false);
				$('mv-result').textContent = text(done, 'Moved') + (done.files ? ' Added tags to ' + plural(done.files, 'file') + '.' : '');
				loadLinks().catch(() => {});
			} catch (e) { toast(e.message, true); }
		}));
	}

	function init() {
		initFilters().catch((e) => toast(e.message, true));
		initNames().catch((e) => toast(e.message, true));
		loadLinks().catch((e) => toast(e.message, true));
		initMoveAll().catch((e) => toast(e.message, true));
		initRating().catch((e) => toast(e.message, true));
	}

	init();
})();
