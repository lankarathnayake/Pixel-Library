/* The player page (play/): one video, using the player settings from the Settings page. */
(function () {
	'use strict';

	const { el } = BA;
	const stage = document.getElementById('play-stage');
	const ps = BA.player.get();
	const v = el('video', { src: 'api/file.php?id=' + stage.dataset.id, controls: true, autoplay: ps.autoplay, playsInline: true });
	v.volume = ps.volume;
	v.muted = ps.muted;
	v.defaultPlaybackRate = ps.speed;
	v.playbackRate = ps.speed;
	v.addEventListener('volumechange', () => { if (BA.player.get().remember) BA.player.save({ volume: v.volume, muted: v.muted }); });
	v.addEventListener('ratechange', () => { if (BA.player.get().remember) BA.player.save({ speed: v.playbackRate }); });
	v.addEventListener('error', () => v.replaceWith(el('p', { className: 'play-error' },
		"This video can't be played in the browser: its format is not supported, or the file is no longer at its saved location. Open it in your video player instead, or make a playable copy from the library (select it, then Playable copies...).")));
	stage.append(v);
})();
