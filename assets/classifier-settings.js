/* Settings page: training the tag classifier and how well each tag did. */
(function () {
	'use strict';

	const { api, el, toast, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const API = 'api/classifier.php';
	const percent = (n) => Math.round(n * 100) + '%';
	let timer = null;

	function show(d) {
		const s = d.status || {};
		const running = s.state === 'running';
		$('c-train').disabled = !d.available || running;
		$('c-train').textContent = d.trained ? 'Retrain' : 'Train';
		let text = !d.available ? 'Not set up: see CLASSIFIER_PYTHON in config.local.example.php.'
			: d.trained ? 'Last trained ' + new Date(d.trained * 1000).toLocaleString() + ' on ' + d.videos.toLocaleString() + ' videos.' : 'Not trained yet.';
		if (running) text = s.stage + (s.total ? ' ' + s.done + ' of ' + s.total : '') + '...';
		if (s.state === 'failed') text = 'Training failed: ' + s.stage;
		$('c-state').textContent = text;
		$('c-tags').replaceChildren(...(d.tags.length ? [el('table', { className: 'c-table' },
			el('tr', {}, ...['Tag', 'Videos', 'Marked', 'Correct', 'Found', 'Chance'].map((h) => el('th', {}, h))),
			...d.tags.map((t) => el('tr', {}, ...[t.name, t.videos, t.marked, percent(t.correct), percent(t.found), percent(t.chance)].map((v) => el('td', {}, String(v))))))] : []));
		clearTimeout(timer);
		if (running) timer = setTimeout(load, 3000);
	}
	const load = () => api(API).then(show).catch((e) => toast(e.message, true));

	$('c-train').addEventListener('click', () => withLoading($('c-train'), async () => {
		try { await api(API, { action: 'train' }); } catch (e) { toast(e.message, true); }
	}).finally(load));
	load();
})();
