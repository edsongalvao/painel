/**
 * Comportamento do TinyPanel que não depende de Alpine.js.
 *
 * Compilado e copiado para public/assets/app.js durante o build do release.
 * O Alpine.js cuida dos estados locais (sidebar, modais, drawers, tema) e o
 * HTMX cuida da navegação parcial.
 */

(function () {
	'use strict';

	var STORAGE_KEY = 'tinypanel.theme';

	function currentTheme() {
		try {
			return window.localStorage.getItem(STORAGE_KEY) || 'tinypanel';
		} catch (error) {
			return 'tinypanel';
		}
	}

	function applyTheme(theme) {
		var root = document.documentElement;

		root.setAttribute('data-theme', theme);
		root.classList.toggle('dark', theme !== 'tinypanel-light');

		try {
			window.localStorage.setItem(STORAGE_KEY, theme);
		} catch (error) {
			/* Modo privativo: o tema vale apenas para esta aba. */
		}
	}

	function toggleTheme() {
		applyTheme(currentTheme() === 'tinypanel-light' ? 'tinypanel' : 'tinypanel-light');
	}

	function copyToClipboard(text) {
		if (navigator.clipboard && window.isSecureContext) {
			return navigator.clipboard.writeText(text);
		}

		var area = document.createElement('textarea');

		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.opacity = '0';

		document.body.appendChild(area);
		area.select();

		try {
			document.execCommand('copy');
		} finally {
			document.body.removeChild(area);
		}

		return Promise.resolve();
	}

	document.addEventListener('DOMContentLoaded', function () {
		applyTheme(currentTheme());

		document.addEventListener('click', function (event) {
			var trigger = event.target.closest('[data-copy]');

			if (trigger) {
				var value = trigger.getAttribute('data-copy') || '';
				var label = trigger.getAttribute('data-copy-label') || 'Copiado';

				copyToClipboard(value).then(function () {
					var original = trigger.getAttribute('title') || '';
					trigger.setAttribute('title', label);
					trigger.setAttribute('data-copied', '1');

					window.setTimeout(function () {
						trigger.setAttribute('title', original);
						trigger.removeAttribute('data-copied');
					}, 1200);
				});

				return;
			}

			if (event.target.closest('[data-theme-toggle]')) {
				toggleTheme();
			}
		});
	});
})();
