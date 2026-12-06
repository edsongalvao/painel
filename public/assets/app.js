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

	/**
	 * O aviso da página.
	 *
	 * Ele fica no nível da página, e não dentro de um painel específico: a
	 * renovação de certificado e a remoção de domínio acontecem na tabela de
	 * domínios, e um erro escrito dentro do wizard — que está fechado — não
	 * apareceria para quem pediu a operação.
	 */
	function pageNotice(message, kind) {
		var box = document.querySelector('[data-page-notice]');

		if (!box) {
			return;
		}

		var text = message || '';

		box.textContent = text;
		box.hidden = !text;

		if (!text) {
			box.className = '';

			return;
		}

		box.className = kind === 'danger'
			? 'tp-alert tp-alert-danger'
			: kind === 'warning'
				? 'tp-alert tp-alert-warning'
				: 'tp-alert';
	}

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

	/**
	 * Wizard de deploy.
	 *
	 * O navegador nunca monta o YAML nem envia valores: ele manda os campos do
	 * formulário e o servidor responde com o plano. A prévia mostra o
	 * compose.yaml com os nomes das variáveis — o valor não existe fora do
	 * store cifrado.
	 */
	function deployWizard() {
		var wizard = document.querySelector('[data-deploy-wizard]');

		if (!wizard) {
			return;
		}

		var total = 4;
		var step = 1;
		var slugTouched = false;
		var busy = false;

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

		function escapeHtml(value) {
			return String(value === null || value === undefined ? '' : value)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#39;');
		}

		function slugify(value) {
			return String(value || '')
				.toLowerCase()
				.normalize('NFD')
				.replace(/[\u0300-\u036f]/g, '')
				.replace(/[^a-z0-9]+/g, '-')
				.replace(/-+/g, '-')
				.replace(/^-+|-+$/g, '')
				.slice(0, 63);
		}

		function field(name) {
			var input = wizard.querySelector('[name="' + name + '"]');

			return input ? (input.value || '') : '';
		}

		function checkedValue(name) {
			var inputs = wizard.querySelectorAll('[name="' + name + '"]');

			for (var index = 0; index < inputs.length; index++) {
				if (inputs[index].checked) {
					return inputs[index].value;
				}
			}

			return '';
		}

		function selectedVariables() {
			var names = [];
			var boxes = wizard.querySelectorAll('[data-wizard-variable]');

			for (var index = 0; index < boxes.length; index++) {
				if (boxes[index].checked) {
					names.push(boxes[index].value);
				}
			}

			return names;
		}

		function payload() {
			return {
				name: field('name'),
				slug: field('slug'),
				preset: checkedValue('preset'),
				domain: field('domain'),
				public_port: field('public_port'),
				memory: field('memory'),
				variables: selectedVariables().join(',')
			};
		}

		function showError(message) {
			var box = wizard.querySelector('[data-wizard-error]');

			if (!box) {
				return;
			}

			box.textContent = message || '';
			box.hidden = !message;
			box.className = message
				? 'mt-5 tp-alert tp-alert-danger'
				: 'mt-5';
		}

		function renderWarnings(warnings) {
			var box = wizard.querySelector('[data-wizard-warning]');

			if (!box) {
				return;
			}

			if (!warnings || warnings.length === 0) {
				box.innerHTML = '';
				box.hidden = true;

				return;
			}

			var html = '';

			for (var index = 0; index < warnings.length; index++) {
				html += '<div class="tp-alert tp-alert-warning">' + escapeHtml(warnings[index]) + '</div>';
			}

			box.innerHTML = html;
			box.hidden = false;
		}

		function renderPlan(plan, warnings) {
			var summary = wizard.querySelector('[data-wizard-summary]');
			var compose = wizard.querySelector('[data-wizard-compose]');

			if (summary) {
				var rows = [
					['Nome', plan.name],
					['Identificador', plan.slug],
					['Preset', plan.preset.label],
					['Imagem', plan.preset.image],
					['Porta pública', plan.public_port ? String(plan.public_port) : 'Somente rede interna'],
					['Memória', plan.memory],
					['Variáveis', plan.variables && plan.variables.length ? plan.variables.join(', ') : 'Nenhuma']
				];
				var html = '';

				for (var index = 0; index < rows.length; index++) {
					html += '<div class="tp-detail-row"><span class="tp-detail-label">'
						+ escapeHtml(rows[index][0]) + '</span><span class="tp-code">'
						+ escapeHtml(rows[index][1]) + '</span></div>';
				}

				summary.innerHTML = html;
			}

			if (compose) {
				compose.textContent = plan.compose || '';
			}

			renderWarnings(warnings);
		}

		function refreshPlan() {
			return post('/api/deploy/plan', payload()).then(function (result) {
				if (result.status !== 'ok') {
					showError(result.message || 'Não foi possível montar o plano.');

					return null;
				}

				showError('');
				renderPlan(result.plan, result.warnings || []);

				return result.plan;
			});
		}

		function show(target) {
			step = target;

			var panels = wizard.querySelectorAll('[data-wizard-step]');

			for (var index = 0; index < panels.length; index++) {
				panels[index].hidden = Number(panels[index].getAttribute('data-wizard-step')) !== step;
			}

			var rail = wizard.querySelectorAll('[data-wizard-rail]');

			for (var item = 0; item < rail.length; item++) {
				var id = Number(rail[item].getAttribute('data-wizard-rail'));

				rail[item].classList.toggle('is-active', id === step);
				rail[item].classList.toggle('is-done', id < step);
			}

			var progress = wizard.querySelector('[data-wizard-progress]');

			if (progress) {
				progress.textContent = 'Etapa ' + step + ' de ' + total;
			}

			var back = wizard.querySelector('[data-wizard-back]');
			var next = wizard.querySelector('[data-wizard-next]');
			var apply = wizard.querySelector('[data-wizard-apply]');

			if (back) {
				back.disabled = step === 1;
			}

			if (next) {
				next.hidden = step === total;
			}

			if (apply) {
				apply.hidden = step !== total;
			}
		}

		function validate(stepNumber) {
			if (stepNumber === 1) {
				var name = field('name').trim();

				if (name.length < 2) {
					showError('Dê um nome com pelo menos dois caracteres à aplicação.');

					return false;
				}

				if (!checkedValue('preset')) {
					showError('Escolha um preset para a aplicação.');

					return false;
				}
			}

			if (stepNumber === 2) {
				var port = field('public_port').trim();

				if (port !== '') {
					if (!/^[0-9]{1,5}$/.test(port)) {
						showError('A porta pública deve ser um número.');

						return false;
					}

					if (Number(port) < 1 || Number(port) > 65535) {
						showError('A porta pública está fora do intervalo permitido.');

						return false;
					}

					if (port === '80' || port === '443') {
						showError('As portas 80 e 443 são reservadas ao proxy do painel.');

						return false;
					}
				}
			}

			showError('');

			return true;
		}

		function setBusy(value) {
			busy = value;

			var buttons = wizard.querySelectorAll('[data-wizard-next], [data-wizard-apply], [data-wizard-back]');

			for (var index = 0; index < buttons.length; index++) {
				buttons[index].disabled = value;
			}
		}

		var nameInput = wizard.querySelector('[data-wizard-name]');
		var slugInput = wizard.querySelector('[data-wizard-slug]');

		if (nameInput) {
			nameInput.addEventListener('input', function () {
				if (!slugTouched) {
					slugInput.value = slugify(nameInput.value);
				}
			});
		}

		if (slugInput) {
			slugInput.addEventListener('input', function () {
				slugTouched = slugInput.value.trim() !== '';
			});
		}

		var presetInputs = wizard.querySelectorAll('[data-wizard-preset]');

		for (var presetIndex = 0; presetIndex < presetInputs.length; presetIndex++) {
			presetInputs[presetIndex].addEventListener('change', function (event) {
				var cards = wizard.querySelectorAll('[data-preset-card]');

				for (var index = 0; index < cards.length; index++) {
					cards[index].classList.toggle('is-selected', cards[index] === event.target.closest('[data-preset-card]'));
				}
			});
		}

		var backButton = wizard.querySelector('[data-wizard-back]');
		var nextButton = wizard.querySelector('[data-wizard-next]');
		var applyButton = wizard.querySelector('[data-wizard-apply]');

		if (backButton) {
			backButton.addEventListener('click', function () {
				if (step > 1) {
					show(step - 1);
				}
			});
		}

		if (nextButton) {
			nextButton.addEventListener('click', function () {
				if (busy || !validate(step)) {
					return;
				}

				if (step < total) {
					show(step + 1);
				}

				refreshPlan();
			});
		}

		if (applyButton) {
			applyButton.addEventListener('click', function () {
				if (busy) {
					return;
				}

				setBusy(true);
				showError('');

				post('/api/deploy/apply', payload()).then(function (result) {
					setBusy(false);

					if (result.status === 'ok') {
						window.location.href = '/apps';

						return;
					}

					showError(result.message || 'Falha ao publicar a aplicação.');
				});
			});
		}

		show(1);
	}

	/**
	 * Wizard de publicação de domínio.
	 *
	 * O navegador manda os campos do formulário e o servidor responde com o
	 * plano, os avisos e o estado do DNS. A configuração do proxy nunca é
	 * montada aqui: quem escreve o Caddyfile é o painel.
	 */
	function proxyWizard() {
		var panel = document.querySelector('[data-proxy-panel]');

		if (!panel) {
			return;
		}

		var wizard = panel.querySelector('[data-proxy-wizard]');

		if (!wizard) {
			return;
		}

		var total = 4;
		var step = 1;
		var busy = false;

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
				}).then(function (payload) {
					payload.httpStatus = response.status;

					return payload;
				});
			});
		}

		// A leitura de um recurso do painel.
		//
		// A promessa é rejeitada quando a rede falha: a renovação de
		// certificado reinicia o proxy gerenciado, e o reinício derruba a
		// conexão de quem está acessando o painel pelo domínio publicado. A
		// consulta é repetida até a rede voltar.
		function get(url) {
			return fetch(url, {
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'XMLHttpRequest' }
			}).then(function (response) {
				return response.json().catch(function () {
					return { status: 'error', message: 'Resposta inesperada do servidor.' };
				}).then(function (payload) {
					payload.httpStatus = response.status;

					return payload;
				});
			});
		}

		// A reautenticação.
		//
		// O servidor recusa a publicação de um domínio até que a senha do
		// administrador seja reconfirmada. Quando isso acontece, o painel
		// pede a senha e repete a operação depois da confirmação.
		var pending = null;

		function reauthBox() {
			return document.querySelector('[data-proxy-reauth]');
		}

		function showReauth(visible) {
			var box = reauthBox();

			if (!box) {
				return;
			}

			box.hidden = !visible;

			if (visible) {
				var input = document.querySelector('[data-proxy-reauth-password]');

				if (input) {
					input.focus();
				}

				box.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			}
		}

		function showReauthError(message) {
			var box = document.querySelector('[data-proxy-reauth-error]');

			if (!box) {
				return;
			}

			box.textContent = message || '';
			box.hidden = !message;
			box.className = message ? 'mt-3 tp-alert tp-alert-danger' : 'mt-3';
		}

		function withReauth(url, body, onSuccess, onError) {
			return post(url, body).then(function (result) {
				if (!result.reauth_required) {
					if (result.status === 'ok' || result.status === 'accepted') {
						onSuccess(result);
					} else if (onError) {
						onError(result);
					} else {
						showError(result.message || 'Não foi possível concluir a operação.');
					}

					return result;
				}

				pending = function () {
					return withReauth(url, body, onSuccess, onError);
				};

				showReauthError('');
				showReauth(true);

				return result;
			});
		}

		function escapeHtml(value) {
			return String(value === null || value === undefined ? '' : value)
				.replace(/&/g, '&amp;')
				.replace(/</g, '&lt;')
				.replace(/>/g, '&gt;')
				.replace(/"/g, '&quot;')
				.replace(/'/g, '&#39;');
		}

		function field(name) {
			var input = wizard.querySelector('[name="' + name + '"]');

			return input ? (input.value || '') : '';
		}

		function checkedValue(name) {
			var inputs = wizard.querySelectorAll('[name="' + name + '"]');

			for (var index = 0; index < inputs.length; index++) {
				if (inputs[index].checked) {
					return inputs[index].value;
				}
			}

			return '';
		}

		function payload() {
			return {
				domain: field('domain'),
				target: checkedValue('target'),
				app: field('app'),
				upstream_host: field('upstream_host'),
				upstream_port: field('upstream_port'),
				ssl_mode: checkedValue('ssl_mode')
			};
		}

		function showError(message) {
			var box = wizard.querySelector('[data-proxy-error]');

			if (!box) {
				return;
			}

			box.textContent = message || '';
			box.hidden = !message;
			box.className = message
				? 'mt-5 tp-alert tp-alert-danger'
				: 'mt-5';
		}

		function renderWarnings(warnings) {
			var box = wizard.querySelector('[data-proxy-warning]');

			if (!box) {
				return;
			}

			if (!warnings || warnings.length === 0) {
				box.innerHTML = '';
				box.hidden = true;

				return;
			}

			var html = '';

			for (var index = 0; index < warnings.length; index++) {
				html += '<div class="tp-alert tp-alert-warning">' + escapeHtml(warnings[index]) + '</div>';
			}

			box.innerHTML = html;
			box.hidden = false;
		}

		function renderDns(dns) {
			var box = wizard.querySelector('[data-proxy-dns]');

			if (!box || !dns) {
				return;
			}

			var message;

			if (!dns.resolves) {
				message = 'O domínio ainda não resolve. O certificado será emitido depois da propagação do DNS.';
			} else if (!dns.points_to_public_ip) {
				message = 'O domínio resolve para ' + (dns.addresses || []).join(', ')
					+ ', e não para o IP público desta VPS'
					+ (dns.public_ip ? ' (' + dns.public_ip + ')' : '')
					+ '.';
			} else {
				message = 'O domínio aponta para o IP público desta VPS'
					+ (dns.public_ip ? ' (' + dns.public_ip + ')' : '')
					+ '.';
			}

			box.innerHTML = '<div class="tp-alert">' + escapeHtml(message) + '</div>';
		}

		function renderPlan(plan, warnings) {
			var summary = wizard.querySelector('[data-proxy-summary]');

			if (!summary) {
				return;
			}

			var sslLabels = {
				auto: 'Automático (ACME)',
				internal: 'Certificado interno',
				none: 'Sem TLS'
			};

			var targetLabels = {
				app: 'Aplicação',
				panel: 'Painel',
				manual: 'Endereço manual'
			};

			var rows = [
				['Domínio', plan.domain],
				['Destino', targetLabels[plan.target] || plan.target],
				['Endereço', plan.upstream],
				['TLS', sslLabels[plan.ssl_mode] || plan.ssl_mode],
				['Endereço público', plan.url]
			];

			var html = '';

			for (var index = 0; index < rows.length; index++) {
				html += '<div class="tp-detail-row"><span class="tp-detail-label">'
					+ escapeHtml(rows[index][0]) + '</span><span class="tp-code">'
					+ escapeHtml(rows[index][1]) + '</span></div>';
			}

			summary.innerHTML = html;

			renderWarnings(warnings);
		}

		function refreshPlan() {
			return post('/api/proxy/plan', payload()).then(function (result) {
				if (result.status !== 'ok') {
					showError(result.message || 'Não foi possível montar o plano.');

					return null;
				}

				showError('');
				renderPlan(result.plan, result.warnings || []);
				renderDns(result.dns);

				return result.plan;
			});
		}

		function show(target) {
			step = target;

			var panels = wizard.querySelectorAll('[data-proxy-step]');

			for (var index = 0; index < panels.length; index++) {
				panels[index].hidden = Number(panels[index].getAttribute('data-proxy-step')) !== step;
			}

			var rail = wizard.querySelectorAll('[data-proxy-rail]');

			for (var item = 0; item < rail.length; item++) {
				var id = Number(rail[item].getAttribute('data-proxy-rail'));

				rail[item].classList.toggle('is-active', id === step);
				rail[item].classList.toggle('is-done', id < step);
			}

			var progress = wizard.querySelector('[data-proxy-progress]');

			if (progress) {
				progress.textContent = 'Etapa ' + step + ' de ' + total;
			}

			var back = wizard.querySelector('[data-proxy-back]');
			var next = wizard.querySelector('[data-proxy-next]');
			var apply = wizard.querySelector('[data-proxy-apply]');

			if (back) {
				back.disabled = step === 1;
			}

			if (next) {
				next.hidden = step === total;
			}

			if (apply) {
				apply.hidden = step !== total;
			}
		}

		function validate(stepNumber) {
			if (stepNumber === 1) {
				var domain = field('domain').trim();

				if (domain === '') {
					showError('Informe o domínio que o proxy vai publicar.');

					return false;
				}
			}

			if (stepNumber === 2) {
				var target = checkedValue('target');

				if (target === 'app' && field('app') === '') {
					showError('Escolha a aplicação que o domínio vai publicar.');

					return false;
				}

				if (target === 'manual') {
					if (field('upstream_host').trim() === '') {
						showError('Informe o endereço de destino.');

						return false;
					}

					var port = field('upstream_port').trim();

					if (!/^[0-9]{1,5}$/.test(port)) {
						showError('A porta de destino deve ser um número.');

						return false;
					}

					if (Number(port) < 1 || Number(port) > 65535) {
						showError('A porta de destino está fora do intervalo permitido.');

						return false;
					}

					if (port === '80' || port === '443') {
						showError('As portas 80 e 443 são reservadas ao proxy.');

						return false;
					}
				}
			}

			showError('');

			return true;
		}

		function setBusy(value) {
			busy = value;

			var buttons = wizard.querySelectorAll('[data-proxy-next], [data-proxy-apply], [data-proxy-back]');

			for (var index = 0; index < buttons.length; index++) {
				buttons[index].disabled = value;
			}
		}

		function syncTarget() {
			var target = checkedValue('target');
			var fields = wizard.querySelectorAll('[data-proxy-field]');

			for (var index = 0; index < fields.length; index++) {
				var field = fields[index].getAttribute('data-proxy-field');

				fields[index].hidden = field === 'app' ? target !== 'app' : target !== 'manual';
			}
		}

		var targetInputs = wizard.querySelectorAll('[data-proxy-target]');

		for (var targetIndex = 0; targetIndex < targetInputs.length; targetIndex++) {
			targetInputs[targetIndex].addEventListener('change', syncTarget);
		}

		// Os botões que abrem o wizard podem estar em mais de um lugar da
		// tela: no painel do proxy e no cartão do domínio do painel. Cada um
		// pode pedir um destino inicial.
		var openButtons = document.querySelectorAll('[data-proxy-open]');

		for (var openIndex = 0; openIndex < openButtons.length; openIndex++) {
			openButtons[openIndex].addEventListener('click', function (event) {
				var wanted = event.currentTarget.getAttribute('data-proxy-target') || '';

				if (wanted !== '') {
					var radios = wizard.querySelectorAll('[data-proxy-target]');

					for (var radioIndex = 0; radioIndex < radios.length; radioIndex++) {
						if (radios[radioIndex].value === wanted) {
							radios[radioIndex].checked = true;
						}
					}

					syncTarget();
				}

				wizard.hidden = false;
				show(1);
				wizard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
			});
		}

		// A remoção pode partir do cartão do domínio do painel, que fica fora
		// do painel do proxy: o escopo do clique é a própria página.
		document.addEventListener('click', function (event) {
			var removeButton = event.target.closest('[data-proxy-remove]');

			if (!removeButton) {
				return;
			}

			var domain = removeButton.getAttribute('data-proxy-remove') || '';

			if (!window.confirm('Remover o domínio ' + domain + ' do proxy? O certificado é preservado.')) {
				return;
			}

			withReauth('/api/proxy/remove', { domain: domain }, function () {
				window.location.reload();
			}, function (result) {
				pageNotice(
					result.message || 'Não foi possível remover o domínio ' + domain + '.',
					'danger'
				);
			});
		});

		// A renovação manual do certificado.
		//
		// A renovação acontece em segundo plano, no host: o proxy gerenciado
		// é reiniciado para que o emissor emita um certificado novo. O
		// reinício derruba a conexão de quem está acessando o painel pelo
		// domínio publicado, e é por isso que o pedido termina na hora e o
		// resultado é acompanhado por polling.
		var RENEWAL_POLL_INTERVAL = 3000;
		var RENEWAL_POLL_LIMIT = 60;

		function pollRenewal(domain, attempt) {
			var current = attempt || 0;

			if (current >= RENEWAL_POLL_LIMIT) {
				pageNotice(
					'A renovação de ' + domain + ' ainda não terminou. Confira a tabela de domínios em alguns instantes.',
					'warning'
				);

				return;
			}

			window.setTimeout(function () {
				get('/api/proxy/renewal?domain=' + encodeURIComponent(domain)).then(function (result) {
					var renewal = result && result.renewal ? result.renewal : null;

					if (!renewal || renewal.status === 'running') {
						pollRenewal(domain, current + 1);

						return;
					}

					if (renewal.status === 'done') {
						pageNotice('Certificado de ' + domain + ' renovado.');

						window.location.reload();

						return;
					}

					pageNotice(
						renewal.message || ('Não foi possível renovar o certificado de ' + domain + '.'),
						'danger'
					);
				}).catch(function () {
					// A rede caiu junto com o proxy: a consulta é repetida.
					pollRenewal(domain, current + 1);
				});
			}, RENEWAL_POLL_INTERVAL);
		}

		document.addEventListener('click', function (event) {
			var renewButton = event.target.closest('[data-proxy-renew]');

			if (!renewButton) {
				return;
			}

			var domain = renewButton.getAttribute('data-proxy-renew') || '';

			if (!window.confirm('Renovar o certificado de ' + domain + '? O proxy gerenciado é reiniciado durante a operação.')) {
				return;
			}

			renewButton.disabled = true;
			pageNotice('Renovando o certificado de ' + domain + '…');

			withReauth(
				'/api/proxy/renew',
				{ domain: domain },
				function () {
					pollRenewal(domain, 0);
				},
				function (result) {
					renewButton.disabled = false;

					pageNotice(
						result.message || 'Não foi possível renovar o certificado de ' + domain + '.',
						'danger'
					);
				}
			).catch(function () {
				renewButton.disabled = false;

				pageNotice('Não foi possível falar com o painel para renovar o certificado.', 'danger');
			});
		});

		var backButton = wizard.querySelector('[data-proxy-back]');
		var nextButton = wizard.querySelector('[data-proxy-next]');
		var applyButton = wizard.querySelector('[data-proxy-apply]');

		if (backButton) {
			backButton.addEventListener('click', function () {
				if (step > 1) {
					show(step - 1);
				}
			});
		}

		if (nextButton) {
			nextButton.addEventListener('click', function () {
				if (busy || !validate(step)) {
					return;
				}

				if (step < total) {
					show(step + 1);
				}

				refreshPlan();
			});
		}

		if (applyButton) {
			applyButton.addEventListener('click', function () {
				if (busy) {
					return;
				}

				setBusy(true);
				showError('');

				withReauth('/api/proxy/publish', payload(), function () {
					window.location.reload();
				}).then(function () {
					setBusy(false);
				});
			});
		}

		var reauthConfirm = document.querySelector('[data-proxy-reauth-confirm]');
		var reauthCancel = document.querySelector('[data-proxy-reauth-cancel]');
		var reauthInput = document.querySelector('[data-proxy-reauth-password]');

		if (reauthConfirm) {
			reauthConfirm.addEventListener('click', function () {
				var password = reauthInput ? (reauthInput.value || '') : '';

				if (password === '') {
					showReauthError('Informe a senha do administrador.');

					return;
				}

				showReauthError('');

				post('/reauth', { password: password }).then(function (result) {
					if (result.status !== 'ok') {
						showReauthError(result.message || 'Senha inválida.');

						return;
					}

					showReauth(false);

					if (reauthInput) {
						reauthInput.value = '';
					}

					if (pending) {
						var action = pending;

						pending = null;

						action();
					}
				});
			});
		}

		if (reauthCancel) {
			reauthCancel.addEventListener('click', function () {
				pending = null;

				showReauth(false);
				showError('Operação cancelada: a senha não foi confirmada.');
			});
		}

		show(1);
		syncTarget();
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

		deployWizard();
		proxyWizard();
	});
})();
