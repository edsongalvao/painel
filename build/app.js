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

	/**
	 * Aplica o retrato recebido do stream aos cards marcados na página.
	 */
	function applyTelemetry(raw) {
		var payload;

		try {
			payload = JSON.parse(raw);
		} catch (error) {
			return;
		}

		var cards = payload.cards || [];

		for (var index = 0; index < cards.length; index++) {
			var card = cards[index];
			var root = document.querySelector('[data-metric-card="' + card.metric + '"]');

			if (!root) {
				continue;
			}

			var value = root.querySelector('[data-metric-value]');

			if (value && typeof card.value === 'string') {
				value.textContent = card.value;
			}

			var hint = root.querySelector('[data-metric-hint]');

			if (hint && typeof card.hint === 'string') {
				hint.textContent = card.hint;
			}

			var progress = root.querySelector('[data-metric-progress]');

			if (progress && typeof card.progress === 'number') {
				progress.value = card.progress;
				progress.setAttribute('aria-valuenow', String(card.progress));
			}
		}
	}

	/**
	 * Estado do stream exibido no topo da tela.
	 */
	function setLive(live) {
		var indicator = document.querySelector('[data-live-indicator]');

		if (!indicator) {
			return;
		}

		indicator.classList.toggle('is-live', live);
		indicator.classList.toggle('is-offline', !live);
		indicator.textContent = live ? 'Ao vivo' : 'Reconectando';
	}

	/**
	 * Stream de métricas por SSE.
	 *
	 * O servidor entrega os eventos por um tempo limitado; quando a conexão
	 * fecha, o cliente reabre com recuo exponencial até 30 segundos.
	 */
	function connectTelemetry() {
		var source = null;
		var timer = null;
		var attempt = 0;

		function close() {
			if (source) {
				source.close();
				source = null;
			}

			if (timer) {
				window.clearTimeout(timer);
				timer = null;
			}
		}

		function schedule() {
			var delay = Math.min(30000, 1000 * Math.pow(2, attempt));

			attempt += 1;
			timer = window.setTimeout(open, delay);
		}

		function open() {
			source = new EventSource('/api/metrics/stream');

			source.addEventListener('open', function () {
				attempt = 0;
				setLive(true);
			});

			source.addEventListener('metrics', function (event) {
				applyTelemetry(event.data);
			});

			source.addEventListener('error', function () {
				setLive(false);
				close();
				schedule();
			});
		}

		open();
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

		if (document.querySelector('[data-metric-card]')) {
			connectTelemetry();
		}
	});
})();
