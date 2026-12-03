document.documentElement.classList.add('dark');

document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('[data-confirm-remove]').forEach((button) => {
    button.addEventListener('click', (event) => {
      if (!window.confirm('Remover container permanentemente?')) {
        event.preventDefault();
      }
    });
    document.querySelector('[data-log-stream]')?.addEventListener('click', () => {
      window.startLogStream();
    });
  });

  document.querySelectorAll('[data-sidebar-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
      document.querySelector('.sidebar')?.classList.toggle('open');
    });

    const overview = document.querySelector('#overview');
    if (overview) {
      const source = new EventSource('/events/metrics');
      source.addEventListener('metric', () => {
        htmx.trigger(overview, 'metrics-refresh');
      });
      source.addEventListener('error', () => {
        window.setTimeout(() => {
          htmx.trigger(overview, 'metrics-retry');
        }, 5000);
      });
    }
  });

  let activeLogSource = null;

  window.startLogStream = function startLogStream() {
    const source = document.querySelector('#log-source')?.value || 'syslog';
    const container = document.querySelector('#log-container')?.value || '';
    const filter = document.querySelector('#log-filter')?.value || '';
    const output = document.querySelector('#log-output');
    if (!output) return;
    if (source === 'docker' && !container.trim()) {
      output.textContent = 'Informe o nome do container para consultar logs Docker.';
      return;
    }
    if (activeLogSource) activeLogSource.close();

    const query = new URLSearchParams({ source, tail: '100', filter });
    if (container.trim()) query.set('container', container.trim());
    output.textContent = 'Conectando ao fluxo de logs...';
    activeLogSource = new EventSource(`/events/logs?${query.toString()}`);
    activeLogSource.addEventListener('log', (event) => {
      const result = JSON.parse(event.data);
      output.textContent = result.lines.join('\n') || 'Nenhuma linha corresponde ao filtro.';
    });
    activeLogSource.addEventListener('log-error', (event) => {
      const result = JSON.parse(event.data);
      output.textContent = `Falha ao carregar logs: ${result.error}`;
    });
    activeLogSource.onerror = () => {
      output.textContent = 'Fluxo de logs desconectado; o navegador tentará reconectar.';
    };
  };

  const terminalHost = document.querySelector('#console-terminal');
  if (terminalHost && window.Terminal && window.FitAddon) {
    const terminal = new window.Terminal({
      cursorBlink: true,
      convertEol: true,
      scrollback: 1000,
      theme: { background: '#090c12', foreground: '#edf2f7', cursor: '#3b82f6' }
    });
    const fitAddon = new window.FitAddon.FitAddon();
    terminal.loadAddon(fitAddon);
    terminal.open(terminalHost);
    fitAddon.fit();

    const connect = document.querySelector('#console-connect');
    const disconnect = document.querySelector('#console-disconnect');
    const authForm = document.querySelector('#console-auth-form');
    const password = document.querySelector('#console-password');
    const status = document.querySelector('#console-status');
    let socket = null;
    let heartbeat = null;
    let authenticated = false;

    const send = (payload) => {
      if (socket && socket.readyState === WebSocket.OPEN) {
        socket.send(JSON.stringify(payload));
      }
    };

    const stop = () => {
      authenticated = false;
      if (heartbeat) window.clearInterval(heartbeat);
      heartbeat = null;
      if (socket && socket.readyState < WebSocket.CLOSING) socket.close();
      socket = null;
      authForm.hidden = true;
      connect.disabled = false;
      disconnect.disabled = true;
      status.textContent = 'Desconectado';
    };

    connect.addEventListener('click', () => {
      if (socket && socket.readyState < WebSocket.CLOSING) return;
      const scheme = window.location.protocol === 'https:' ? 'wss:' : 'ws:';
      socket = new WebSocket(`${scheme}//${window.location.host}/console/ws`);
      connect.disabled = true;
      disconnect.disabled = false;
      status.textContent = 'Conectando...';
      terminal.clear();

      socket.addEventListener('open', () => {
        status.textContent = 'Conectado. Reautentique para iniciar o console.';
        heartbeat = window.setInterval(() => send({ type: 'ping' }), 10000);
      });
      socket.addEventListener('message', (event) => {
        let message;
        try {
          message = JSON.parse(event.data);
        } catch {
          status.textContent = 'Resposta inválida do console.';
          stop();
          return;
        }
        if (message.type === 'auth_required') {
          authForm.hidden = false;
          password.focus();
        } else if (message.type === 'auth_failed') {
          status.textContent = message.message;
          password.value = '';
          password.focus();
        } else if (message.type === 'ready') {
          authenticated = true;
          authForm.hidden = true;
          password.value = '';
          status.textContent = 'Autenticado. A sessão será encerrada após 15 minutos.';
          terminal.focus();
        } else if (message.type === 'output') {
          terminal.write(message.data);
        } else if (message.type === 'prompt') {
          terminal.write('\r\npanel> ');
        } else if (message.type === 'clear') {
          terminal.clear();
        } else if (message.type === 'expired') {
          status.textContent = 'Sessão encerrada ou expirada. Conecte novamente.';
          stop();
        } else if (message.type === 'error') {
          status.textContent = message.message;
        }
      });
      socket.addEventListener('close', () => {
        if (heartbeat) window.clearInterval(heartbeat);
        heartbeat = null;
        authenticated = false;
        socket = null;
        connect.disabled = false;
        disconnect.disabled = true;
        authForm.hidden = true;
        status.textContent = 'Conexão encerrada.';
      });
      socket.addEventListener('error', () => {
        status.textContent = 'Falha ao conectar ao serviço de console.';
      });
    });

    disconnect.addEventListener('click', stop);
    authForm.addEventListener('submit', (event) => {
      event.preventDefault();
      send({ type: 'reauth', password: password.value });
      password.value = '';
      status.textContent = 'Validando senha...';
    });
    terminal.onData((data) => {
      if (authenticated) send({ type: 'input', data });
    });
    window.addEventListener('resize', () => fitAddon.fit());
    document.querySelector('[data-console-logout]')?.addEventListener('submit', stop);
    window.addEventListener('beforeunload', stop);
  }
});
