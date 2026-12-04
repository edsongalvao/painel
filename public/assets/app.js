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

	/**
	 * Painel de variáveis de ambiente.
	 *
	 * O servidor entrega a lista mascarada. O valor em claro chega ao navegador
	 * só quando o administrador pede a revelação, e a resposta nunca é
	 * gravada em disco pelo painel: o store grava cifrado.
	 */
	function variablesPanel() {
		var panel = document.querySelector('[data-env-panel]');

		if (!panel) {
			return;
		}

		var mask = '••••••••';

		function token() {
			var meta = document.querySelector('meta[name="csrf-token"]');

			return meta ? (meta.getAttribute('content') || '') : '';
		}

		function post(url, body) {
			var data = new FormData();

			data.append('_token', token());

			Object.keys(body || {}).forEach(function (key) {
				data.append(key, body[key]);
			});

			return fetch(url, {
				method: 'POST',
				body: data,
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' }
			}).then(function (response) {
				return response.json().catch(function () {
					return { status: 'error', message: 'Resposta inesperada do servidor.' };
				});
			});
		}

		function inputFor(name) {
			return panel.querySelector('[data-env-value][data-name="' + name + '"]');
		}

		function reveal(name, value) {
			var input = inputFor(name);

			if (!input) {
				return;
			}

			input.value = value;
			input.setAttribute('data-env-revealed', '1');
		}

		function maskAll() {
			var inputs = panel.querySelectorAll('[data-env-value]');

			for (var index = 0; index < inputs.length; index++) {
				inputs[index].value = mask;
				inputs[index].removeAttribute('data-env-revealed');
			}
		}

		function filter(term) {
			var needle = (term || '').toLowerCase();
			var rows = panel.querySelectorAll('[data-env-row]');

			for (var index = 0; index < rows.length; index++) {
				var name = (rows[index].getAttribute('data-name') || '').toLowerCase();
				rows[index].hidden = needle !== '' && name.indexOf(needle) === -1;
			}
		}

		panel.addEventListener('click', function (event) {
			var revealButton = event.target.closest('[data-env-reveal]');

			if (revealButton) {
				var name = revealButton.getAttribute('data-name') || '';

				post('/api/variables/reveal', { name: name }).then(function (payload) {
					if (payload.status === 'ok') {
						reveal(name, payload.value);
					}
				});

				return;
			}

			var copyButton = event.target.closest('[data-env-copy]');

			if (copyButton) {
				var copyName = copyButton.getAttribute('data-name') || '';

				post('/api/variables/reveal', { name: copyName }).then(function (payload) {
					if (payload.status === 'ok') {
						copyToClipboard(payload.value);
					}
				});

				return;
			}

			if (event.target.closest('[data-env-reveal-all]')) {
				var toggle = event.target.closest('[data-env-reveal-all]');

				if (toggle.getAttribute('data-env-shown') === '1') {
					maskAll();
					toggle.setAttribute('data-env-shown', '0');
					toggle.textContent = 'Mostrar';

					return;
				}

				post('/api/variables/reveal-all', {}).then(function (payload) {
					if (payload.status !== 'ok') {
						return;
					}

					Object.keys(payload.variables || {}).forEach(function (name) {
						reveal(name, payload.variables[name]);
					});

					toggle.setAttribute('data-env-shown', '1');
					toggle.textContent = 'Ocultar';
				});

				return;
			}

			if (event.target.closest('[data-env-copy-all]')) {
				post('/api/variables/reveal-all', {}).then(function (payload) {
					if (payload.status === 'ok') {
						copyToClipboard(payload.env || '');
					}
				});

				return;
			}

			var deleteButton = event.target.closest('[data-env-delete]');

			if (deleteButton) {
				var deleteName = deleteButton.getAttribute('data-name') || '';

				if (!window.confirm('Remover a variável ' + deleteName + '?')) {
					return;
				}

				post('/api/variables/delete', { name: deleteName }).then(function (payload) {
					if (payload.status === 'ok') {
						window.location.reload();
					}
				});

				return;
			}

			if (event.target.closest('[data-env-clear]')) {
				if (!window.confirm('Remover todas as variáveis cifradas?')) {
					return;
				}

				post('/api/variables/clear', {}).then(function (payload) {
					if (payload.status === 'ok') {
						window.location.reload();
					}
				});
			}
		});

		panel.addEventListener('submit', function (event) {
			var saveForm = event.target.closest('[data-env-save-form]');

			if (saveForm) {
				event.preventDefault();

				var name = (saveForm.querySelector('[name="name"]') || {}).value || '';
				var value = (saveForm.querySelector('[name="value"]') || {}).value || '';

				post('/api/variables/save', { name: name, value: value }).then(function (payload) {
					if (payload.status === 'ok') {
						window.location.reload();
					}
				});

				return;
			}

			var pasteForm = event.target.closest('[data-env-paste-form]');

			if (pasteForm) {
				event.preventDefault();

				var content = (pasteForm.querySelector('[name="content"]') || {}).value || '';

				post('/api/variables/paste', { content: content }).then(function (payload) {
					if (payload.status === 'ok') {
						window.location.reload();
					}
				});
			}
		});

		panel.addEventListener('input', function (event) {
			if (event.target.matches('[data-env-search]')) {
				filter(event.target.value);
			}
		});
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
