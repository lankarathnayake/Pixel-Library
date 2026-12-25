/* Settings page: where the local model for tag suggestions is, and stopping it. */
(function () {
	'use strict';

	const { api, toast, withLoading } = BA;
	const $ = (id) => document.getElementById(id);
	const API = 'api/ai_model.php';
	const KEYS = ['server', 'model', 'mmproj'];

	function show(d, fill) {
		if (fill) for (const k of KEYS) $('ai-' + k).value = d.paths[k];
		$('ai-state').textContent = !d.enabled ? 'Not set up.' : d.running ? 'The model is loaded.' : 'The model is not running.';
		$('ai-stop').disabled = !d.running;
	}

	$('ai-form').addEventListener('submit', (e) => {
		e.preventDefault();
		withLoading($('ai-save'), async () => {
			try {
				show(await api(API, { action: 'save', ...Object.fromEntries(KEYS.map((k) => [k, $('ai-' + k).value])) }), true);
				toast('Saved.');
			} catch (err) { toast(err.message, true); }
		});
	});
	$('ai-stop').addEventListener('click', () => withLoading($('ai-stop'), async () => {
		try { await api(API, { action: 'stop' }); toast('Model stopped.'); } catch (e) { toast(e.message, true); }
	}).finally(async () => show(await api(API))));

	api(API).then((d) => show(d, true)).catch((e) => toast(e.message, true));
})();
