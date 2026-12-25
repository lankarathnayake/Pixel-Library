/* The gear dialog of a tag card: everything that can be done with one tag, through the same API calls. */
(function () {
	'use strict';

	const { api, el, toast, withLoading, photoUrl, openBind, picturePicker, categoryPicture } = BA;
	const PROFILES = 'api/profiles.php';
	const TAX = 'api/taxonomy.php';
	const plural = (n, one) => n.toLocaleString() + ' ' + one + (n === 1 ? '' : 's');
	let request = 0;

	/**
	 * Draws the tag into `box`. `hooks`: changed() reloads the cards, title(text) sets the dialog heading,
	 * close() shuts the dialog.
	 */
	async function open(id, box, hooks) {
		const mine = ++request;
		box.replaceChildren(el('p', { className: 'muted spin' }, 'Loading...'));
		let tag, categories;
		try {
			const [p, t] = await Promise.all([api(PROFILES + '?id=' + id), api(TAX)]);
			tag = p.actor;
			categories = t.categories;
		} catch (e) {
			if (mine === request) box.replaceChildren(el('p', { className: 'error-text' }, e.message));
			return;
		}
		if (mine !== request) return;
		const inTree = () => categories.flatMap((c) => c.terms).find((t) => t.id === id);
		hooks.title('Edit ' + tag.name);

		const run = (button, fn) => withLoading(button, async () => {
			try { await fn(); } catch (e) { toast(e.message, true); }
		});
		const button = (text, onClick, cls) => el('button', { className: 'btn small' + (cls ? ' ' + cls : ''), type: 'button', onclick: (e) => run(e.currentTarget, onClick) }, text);

		// ---- photo (saved straight away) ----
		const placeholder = categories.find((c) => c.id === tag.category_id).placeholder;
		const photoBox = () => picturePicker({
			url: 'api/profile_photo.php',
			fields: { id },
			src: () => (tag.photo ? photoUrl(id, tag.photo) : null),
			letter: tag.name,
			hint: placeholder ? 'Without one, the card shows the category placeholder.' : 'Saved straight away.',
			changed: async (stored) => { tag.photo = stored; await hooks.changed(); },
		});

		// ---- name, notes, custom field values ----
		const name = el('input', { type: 'text', value: tag.name, maxLength: 100, required: true });
		const notes = el('textarea', { rows: 3, maxLength: 5000 }, tag.notes || '');
		const fields = el('div', {});
		const fieldRow = (f) => el('label', { className: 'f-row' + (f.is_long ? ' top' : '') }, el('span', {}, f.name),
			f.is_long ? el('textarea', { rows: 3, maxLength: 2000, dataset: { field: f.id } }, f.value)
				: el('input', { type: 'text', maxLength: 2000, value: f.value, dataset: { field: f.id } }));
		fields.append(...tag.fields.map(fieldRow));

		// ---- own rating, 0.5 to 3 stars, chosen from a list: saved straight away ----
		const stars = el('div', { className: 'rate' });
		const ratingNote = () => {
			const t = inTree();
			if (t.final === null) return 'Not rated';
			return 'Shown as ' + t.final + ' of 3' + (t.profile.length ? ' (its own + ' + BA.lower(BA.labels.profile) + ')' : '');
		};
		const pick = el('select', { className: 'rate-select', 'aria-label': 'Rating' },
			el('option', { value: '' }, 'Not rated'),
			...[0.5, 1, 1.5, 2, 2.5, 3].map((v) => el('option', { value: String(v) }, v + (v === 1 ? ' star' : ' stars'))));
		const note = el('span', { className: 'muted small rate-note' });
		stars.append(pick, note);
		pick.addEventListener('change', () => run(null, async () => {
			await api(TAX, { action: 'term_rating', id, rating: pick.value === '' ? null : Number(pick.value) });
			categories = (await api(TAX)).categories;
			drawStars();
			await hooks.changed();
		}));
		function drawStars() {
			const mine = inTree().rating;
			pick.value = mine === null ? '' : String(mine);
			note.textContent = ratingNote();
		}
		drawStars();

		const sortOrder = el('input', { type: 'number', step: 1, min: -1000000, max: 1000000, value: inTree().sort === null ? '' : inTree().sort, placeholder: 'none' });

		async function save() {
			await api(TAX, { action: 'term_sort', id, sort_order: sortOrder.value });
			const values = {};
			fields.querySelectorAll('[data-field]').forEach((x) => { values[x.dataset.field] = x.value; });
			const r = await api(PROFILES, { action: 'save', id, name: name.value, notes: notes.value, fields: values });
			tag = r.actor;
			hooks.title('Edit ' + tag.name);
			await hooks.changed();
		}

		const saveButton = el('button', { className: 'btn small primary', type: 'submit' }, 'Save');
		const form = el('form', { onsubmit: (e) => { e.preventDefault(); run(saveButton, async () => { await save(); toast('Saved.'); }); } },
			el('label', { className: 'f-row' }, el('span', {}, 'Name'), name),
			el('label', { className: 'f-row top' }, el('span', {}, 'Notes'), notes),
			fields,
			el('div', { className: 'f-row', title: 'Your own rating of this tag. The card shows it plus what its ' + BA.lower(BA.labels.profile) + ' add (the maximum is set in Tag settings), up to 3 stars.' }, el('span', {}, 'Rating'), stars),
			el('label', { className: 'f-row', title: 'The same on every card where this tag is shown as a little picture: lowest number first. Empty = after the tags that have a number.' },
				el('span', {}, 'Sort order'), sortOrder),
			el('div', { className: 'f-row' }, el('span', {}), el('div', { className: 'f-inline' }, saveButton)));

		// ---- a new custom field for the category ----
		const fieldName = el('input', { type: 'text', maxLength: 100, placeholder: 'New field for every "' + tag.category + '" tag' });
		const fieldLong = el('input', { type: 'checkbox' });
		const addField = button('Add field', async () => {
			const label = fieldName.value.trim();
			if (!label) return;
			const r = await api(PROFILES, { action: 'field_add', name: label, is_long: fieldLong.checked, category_id: tag.category_id });
			fields.append(fieldRow({ id: r.id, name: label, is_long: fieldLong.checked, value: '' }));
			fieldName.value = '';
		});
		fieldName.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); addField.click(); } });

		// ---- bound tags ----
		const bindLabel = () => BA.labels.bound + '...' + (inTree().bound.length ? ' (' + inTree().bound.length + ')' : '');
		const bind = button(bindLabel(), async () => {
			categories = (await api(TAX)).categories;
			openBind(categories, inTree(), async () => {
				categories = (await api(TAX)).categories;
				bind.textContent = bindLabel();
				await hooks.changed();
			});
		});

		// ---- corner tags ("Tag card info II"): shown down the top left of the card, added to files like bound tags ----
		const cornerLabel = () => BA.labels.corner + '...' + (inTree().corner.length ? ' (' + inTree().corner.length + ')' : '');
		const cornerBtn = button(cornerLabel(), async () => {
			categories = (await api(TAX)).categories;
			openBind(categories, inTree(), async () => {
				categories = (await api(TAX)).categories;
				cornerBtn.textContent = cornerLabel();
				await hooks.changed();
			}, 'corner');
		});

		// ---- Tag card info IV: shown down the top right of the card, not added to files ----
		const info4Label = () => BA.labels.info4 + '...' + (inTree().info4.length ? ' (' + inTree().info4.length + ')' : '');
		const info4Btn = button(info4Label(), async () => {
			categories = (await api(TAX)).categories;
			openBind(categories, inTree(), async () => {
				categories = (await api(TAX)).categories;
				info4Btn.textContent = info4Label();
				await hooks.changed();
			}, 'info4');
		});

		// ---- Tag info V: not shown on the card, added to files ----
		const info5Label = () => BA.labels.info5 + '...' + (inTree().info5.length ? ' (' + inTree().info5.length + ')' : '');
		const info5Btn = button(info5Label(), async () => {
			categories = (await api(TAX)).categories;
			openBind(categories, inTree(), async () => {
				categories = (await api(TAX)).categories;
				info5Btn.textContent = info5Label();
				await hooks.changed();
			}, 'info5');
		});

		// ---- profile tags: shown on the card, not added to files ----
		const profileLabel = () => BA.labels.profile + '...' + (inTree().profile.length ? ' (' + inTree().profile.length + ')' : '');
		const profileBtn = button(profileLabel(), async () => {
			categories = (await api(TAX)).categories;
			openBind(categories, inTree(), async () => {
				categories = (await api(TAX)).categories;
				profileBtn.textContent = profileLabel();
				await hooks.changed();
			}, 'profile');
		});

		// ---- this tag added to other tags: pick the tags, and which kind of link it becomes on each ----
		const addToBtn = button('Choose tags...', async () => {
			categories = (await api(TAX)).categories;
			openAddTo(categories, tag, id, async () => {
				categories = (await api(TAX)).categories;
				bind.textContent = bindLabel();
				cornerBtn.textContent = cornerLabel();
				info4Btn.textContent = info4Label();
				info5Btn.textContent = info5Label();
				profileBtn.textContent = profileLabel();
				await hooks.changed();
			});
		});

		// ---- move / merge: what has been typed is saved first, so neither loses it ----
		const others = categories.filter((c) => c.id !== tag.category_id);
		const destination = el('select', {}, ...others.map((c) => el('option', { value: c.id }, c.name)));

		async function move(merge) {
			const dest = others.find((c) => c.id === Number(destination.value));
			try {
				const r = await api(TAX, { action: 'term_move', ids: [id], category_id: dest.id, merge_conflicts: merge });
				await hooks.changed();
				if (r.merged) {
					toast('Merged into the "' + tag.name + '" that was already in "' + dest.name + '".');
					return hooks.close();
				}
				toast('Moved to "' + dest.name + '".');
				open(id, box, hooks);
			} catch (e) {
				if (merge || !e.data || !e.data.conflicts) throw e;
				if (confirm('"' + dest.name + '" already has "' + tag.name + '".\n\nMerge this one into it? Their files are combined.')) await move(true);
			}
		}
		const moveButton = button('Move', async () => { await save(); await move(false); });
		moveButton.disabled = !others.length;

		const siblings = categories.find((c) => c.id === tag.category_id).terms.filter((t) => t.id !== id);
		const target = el('select', {}, ...siblings.map((t) => el('option', { value: t.id }, t.name)));
		const mergeButton = button('Merge', async () => {
			const into = siblings.find((t) => t.id === Number(target.value));
			if (!confirm('Merge "' + tag.name + '" into "' + into.name + '"?\n\n"' + tag.name + '" is removed and its files get "' + into.name
				+ '". Photo, notes and custom fields are combined ("' + into.name + '" wins where both have a value). Your files are not touched. This cannot be undone.')) return;
			await save();
			await api(TAX, { action: 'term_merge', target_id: into.id, source_ids: [id] });
			toast('Merged into "' + into.name + '".');
			await hooks.changed();
			open(into.id, box, hooks);
		});
		mergeButton.disabled = !siblings.length;

		const remove = button('Delete tag', async () => {
			if (!confirm('Delete the tag "' + tag.name + '"?\n\nIt is removed from ' + plural(tag.files, 'file') + ', with its photo, notes and field values. The files themselves are not touched. This cannot be undone.')) return;
			await api(PROFILES, { action: 'delete', ids: [id] });
			toast('Deleted "' + tag.name + '".');
			await hooks.changed();
			hooks.close();
		}, 'danger');

		box.replaceChildren(
			el('div', { className: 'f-row top' }, el('span', {}, 'Photo'), photoBox()),
			form,
			el('div', { className: 'f-row' }, el('span', {}, 'Custom field'), el('div', { className: 'f-inline' }, fieldName,
				el('label', { className: 'check small' }, fieldLong, ' multi-line'), addField)),
			el('div', { className: 'f-row' }, el('span', {}, BA.labels.bound), el('div', { className: 'f-inline' }, bind)),
			el('div', { className: 'f-row' }, el('span', {}, BA.labels.corner), el('div', { className: 'f-inline' }, cornerBtn)),
			el('div', { className: 'f-row' }, el('span', {}, BA.labels.info4), el('div', { className: 'f-inline' }, info4Btn)),
			el('div', { className: 'f-row' }, el('span', {}, BA.labels.info5), el('div', { className: 'f-inline' }, info5Btn)),
			el('div', { className: 'f-row' }, el('span', {}, BA.labels.profile), el('div', { className: 'f-inline' }, profileBtn)),
			el('div', { className: 'f-row' }, el('span', {}, 'Add this tag to'), el('div', { className: 'f-inline' }, addToBtn)),
			el('div', { className: 'f-row' }, el('span', {}, 'Move to'), el('div', { className: 'f-inline' }, destination, moveButton)),
			el('div', { className: 'f-row' }, el('span', {}, 'Merge into'), el('div', { className: 'f-inline' }, target, mergeButton)),
			el('div', { className: 'f-row' }, el('span', {}, 'Files'), el('a', { href: 'index.php?term=' + id }, 'Show the ' + plural(tag.files, 'file') + ' in the library')),
			el('div', { className: 'f-row' }, el('span', {}), el('div', { className: 'f-inline' }, remove)));
	}

	/** Adds one tag to the cards of several other tags, as the chosen kind of link (Tag info I, II, IV, V or III). */
	function openAddTo(categories, tag, tagId, onSaved) {
		const byName = (a, b) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' });
		const kinds = ['bound', 'corner', 'info4', 'info5', 'profile'];
		const kind = el('select', {}, ...kinds.map((k) => el('option', { value: k }, BA.labels[k])));
		const picked = new Set();
		const search = el('input', { type: 'search', placeholder: 'Search tags...', autocomplete: 'off', oninput: () => draw() });
		const list = el('div', { className: 'dialog-scroll bind-list' });
		const count = el('span', { className: 'muted small' });
		const close = () => { overlay.remove(); document.removeEventListener('keydown', onKey); };
		const onKey = (e) => { if (e.key === 'Escape') close(); };
		const sync = () => { count.textContent = picked.size ? picked.size + ' chosen' : 'None chosen'; save.disabled = !picked.size; };

		function draw() {
			const q = search.value.trim().toLowerCase();
			list.replaceChildren(...categories.map((c) => {
				const terms = c.terms.filter((t) => t.id !== tagId && t.name.toLowerCase().includes(q)).sort(byName);
				if (!terms.length) return null;
				return el('div', {}, el('h4', {}, c.name), ...terms.map((t) => el('label', { className: 'merge-opt' },
					el('input', { type: 'checkbox', checked: picked.has(t.id), onchange: (e) => { e.target.checked ? picked.add(t.id) : picked.delete(t.id); sync(); } }),
					el('span', { className: 'merge-name' }, t.name))));
			}).filter(Boolean));
		}

		const save = el('button', {
			className: 'btn primary', type: 'button',
			onclick: (e) => withLoading(e.currentTarget, async () => {
				try {
					const r = await api(TAX, { action: 'link_add_many', kind: kind.value, tag_id: tagId, term_ids: [...picked] });
					close();
					await onSaved();
					toast('Added "' + tag.name + '" as ' + BA.labels[kind.value] + ' to ' + plural(r.added, 'tag') + '.'
						+ (r.already ? ' ' + plural(r.already, 'tag') + ' already had it.' : '')
						+ (r.files ? ' It was also added to ' + plural(r.files, 'file') + '.' : ''));
				} catch (err) { toast(err.message, true); }
			}),
		}, 'Add');

		const overlay = el('div', { className: 'modal picker', onclick: (e) => { if (e.target === overlay) close(); } },
			el('div', { className: 'dialog merge-dialog bind-dialog' },
				el('div', { className: 'dialog-head' }, el('h2', {}, 'Add "' + tag.name + '" to other tags'), el('button', { className: 'close-x', type: 'button', 'aria-label': 'Close', onclick: close }, '\u00d7')),
				el('p', { className: 'hint' }, 'Tick the tags that should get "' + tag.name + '" on their card. What they already have is kept. For the kinds that add to files, files that already have a ticked tag get "' + tag.name + '" too.'),
				el('div', { className: 'f-row' }, el('span', {}, 'As'), el('div', { className: 'f-inline' }, kind)),
				search, list,
				el('div', { className: 'dialog-foot' }, count, el('button', { className: 'btn', type: 'button', onclick: close }, 'Cancel'), save)));
		document.body.append(overlay);
		document.addEventListener('keydown', onKey);
		draw();
		sync();
		search.focus();
	}

	BA.tagEditor = open;
})();
