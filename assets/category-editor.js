/* The gear dialog of a category card (Home): its pictures, name, custom fields, new tags and delete. Id 0 is the "ALL" card. */
(function () {
	'use strict';

	const { api, el, toast, withLoading, picturePicker, categoryPicture } = BA;
	const PROFILES = 'api/profiles.php';
	const TAX = 'api/taxonomy.php';
	const plural = (n, one) => n.toLocaleString() + ' ' + one + (n === 1 ? '' : 's');
	let request = 0;

	/** Draws the category into `box`; `hooks` as for BA.tagEditor. */
	async function open(id, box, hooks) {
		const mine = ++request;
		box.replaceChildren(el('p', { className: 'muted spin' }, 'Loading...'));
		let data, meta;
		try {
			[data, meta] = await Promise.all([api(TAX), api(PROFILES + '?meta=1')]);
		} catch (e) {
			if (mine === request) box.replaceChildren(el('p', { className: 'error-text' }, e.message));
			return;
		}
		if (mine !== request) return;
		const category = id ? data.categories.find((c) => c.id === id) : { id: 0, name: 'ALL', photo: data.all_photo };
		if (!category) return hooks.close();
		hooks.title('Edit ' + category.name);

		const run = (button, fn) => withLoading(button, async () => {
			try { await fn(); } catch (e) { toast(e.message, true); }
		});
		const button = (text, onClick, cls) => el('button', { className: 'btn small' + (cls ? ' ' + cls : ''), type: 'button', onclick: (e) => run(e.currentTarget, onClick) }, text);
		const row = (label, ...content) => el('div', { className: 'f-row' }, el('span', {}, label), el('div', { className: 'f-inline' }, ...content));
		const picture = (key, label, hint) => el('div', { className: 'f-row top' }, el('span', {}, label), picturePicker({
			url: 'api/category_photo.php',
			fields: { id, kind: key },
			src: () => (category[key] ? categoryPicture(id, category[key], key) : null),
			letter: category.name,
			hint,
			changed: async (stored) => { category[key] = stored; await hooks.changed(); },
		}));

		if (!id) return box.replaceChildren(picture('photo', 'Card picture', 'Shown on the ALL card.'));

		// ---- name ----
		const name = el('input', { type: 'text', value: category.name, maxLength: 100, required: true });
		const rename = el('button', { className: 'btn small primary', type: 'submit' }, 'Rename');
		const renameForm = el('form', {
			onsubmit: (e) => {
				e.preventDefault();
				run(rename, async () => {
					await api(TAX, { action: 'category_rename', id, name: name.value });
					toast('Renamed.');
					await hooks.changed();
					open(id, box, hooks);
				});
			},
		}, row('Name', name, rename));

		// ---- custom fields ----
		let fields = meta.fields;
		const list = el('div', {});
		async function reloadFields() {
			fields = (await api(PROFILES + '?meta=1')).fields;
			drawFields();
		}
		function drawFields() {
			const mineToo = fields.filter((f) => f.category_id === null || f.category_id === id);
			list.replaceChildren(...(mineToo.length ? mineToo.map((f) => el('div', { className: 'm-row' },
				el('span', { className: 'm-name' }, f.name),
				el('span', { className: 'muted small' }, (f.is_long ? 'multi-line' : 'single line') + (f.category_id === null ? ', all categories' : '')),
				f.category_id === null ? button('Only here', async () => {
					if (!confirm('Show "' + f.name + '" only in "' + category.name + '"?\n\nWhat was typed into it for other categories is kept, but no longer shown.')) return;
					await api(PROFILES, { action: 'field_assign', id: f.id, category_id: id });
					await reloadFields();
				}) : null,
				button('Rename', async () => {
					const next = prompt('Rename "' + f.name + '" to:', f.name);
					if (next === null || !next.trim() || next.trim() === f.name) return;
					await api(PROFILES, { action: 'field_rename', id: f.id, name: next });
					await reloadFields();
				}),
				button('Delete', async () => {
					if (!confirm('Delete the field "' + f.name + '"?\n\nEverything typed into it is deleted.')) return;
					await api(PROFILES, { action: 'field_delete', id: f.id });
					await reloadFields();
				}, 'danger'))) : [el('span', { className: 'muted small' }, 'None yet.')]));
		}
		drawFields();

		const fieldName = el('input', { type: 'text', maxLength: 100, placeholder: 'New field name' });
		const fieldLong = el('input', { type: 'checkbox' });
		const addField = button('Add field', async () => {
			if (!fieldName.value.trim()) return;
			await api(PROFILES, { action: 'field_add', name: fieldName.value, is_long: fieldLong.checked, category_id: id });
			fieldName.value = '';
			await reloadFields();
		});
		fieldName.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); addField.click(); } });

		// ---- tags ----
		let tags = category.terms.length;
		const count = el('a', { href: 'tags/?cat=' + id }, 'Show the ' + plural(tags, 'tag'));
		const newTags = el('input', { type: 'text', maxLength: 2000, placeholder: 'New tag (several: separate with commas)' });
		const addTags = button('Add', async () => {
			const names = newTags.value.split(',').map((s) => s.trim()).filter(Boolean);
			if (!names.length) return;
			const r = await api(PROFILES, { action: 'create', category_id: id, names });
			newTags.value = '';
			tags += r.created.length;
			count.textContent = 'Show the ' + plural(tags, 'tag');
			toast('Added ' + plural(r.created.length, 'tag') + (r.existing.length ? '; ' + r.existing.length + ' already existed' : '') + '.');
			await hooks.changed();
		});
		newTags.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); addTags.click(); } });

		const remove = button('Delete category', async () => {
			if (!confirm('Delete the category "' + category.name + '"' + (tags ? ' and its ' + plural(tags, 'tag') : '')
				+ '?\n\nAll of those labels (with their photos, notes and custom fields) are removed from your files. The files themselves are not touched. This cannot be undone.')) return;
			await api(TAX, { action: 'category_delete', id });
			toast('Deleted "' + category.name + '".');
			await hooks.changed();
			hooks.close();
		}, 'danger');

		box.replaceChildren(
			picture('photo', 'Card picture', 'Shown on the category card.'),
			picture('placeholder', 'Tag placeholder', 'Shown for tags in this category that have no photo.'),
			renameForm,
			el('div', { className: 'f-row top' }, el('span', {}, 'Custom fields'), el('div', {}, list, el('div', { className: 'f-inline' }, fieldName,
				el('label', { className: 'check small' }, fieldLong, ' multi-line'), addField))),
			row('Add tags', newTags, addTags),
			row('Tags', count, el('a', { href: 'auto-tag/?category=' + id }, 'Auto tag from file names'), el('a', { href: 'tags/?cat=' + id }, 'Open the tags')),
			row('', remove));
	}

	BA.categoryEditor = open;
})();
