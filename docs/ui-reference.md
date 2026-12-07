# Referência de Layout e Design System

**Versão:** 1.0  
**Data:** 2026-12-04  
**Origem:** modelos visuais em `prints/` (23 telas do produto Discloud) consolidados com o protótipo `docs/template.html`  
**Aplicação:** Fase 3 (Interface) e Fase 4 (Telemetria) de [plan.md](./plan.md); itens correspondentes em [todo.md](./todo.md)

Este documento é a fonte de verdade do layout do painel. Ele é autossuficiente: descreve tokens, anatomia do shell e padrões de tela sem depender da presença das imagens de referência no repositório.

---

## 1. Princípios

1. **Dark-first.** O painel abre no escuro; o tema claro é alternativa, não padrão.
2. **Uma coluna de trabalho.** A sidebar é o eixo de navegação; o conteúdo fica numa coluna centralizada com largura máxima de ~1264 px.
3. **Densidade operacional.** information密度 alta, sem hero section, sem marketing copy. Título curto + subtítulo de uma linha + ação primária à direita.
4. **Estado sempre visível.** Status, progresso e vazio são desenhados como parte do layout, não como exceção.
5. **Sem SPA.** Navegação e atualização por HTMX + Alpine.js; gráficos e logs por SSE.

---

## 2. Tokens

### 2.1. Cor

| Token | Claro | Escuro | Uso |
| :--- | :--- | :--- | :--- |
| `surface` | `#F8FAFC` | `#0A0D12` | Fundo da aplicação |
| `surface.card` | `#FFFFFF` | `#111620` | Cards, painéis, cabeçalhos |
| `surface.elevated` | `#FFFFFF` | `#171E2C` | Drawers, modais, popovers |
| `border` | `#E2E8F0` | `#1F293A` | Bordas de 1 px |
| `brand.500` | `#3B82F6` | `#3B82F6` | Ação primária, links, seleção |
| `brand.600` | `#2563EB` | `#2563EB` | Hover de primário |
| `text.primary` | `#0F172A` | `#F1F5F9` | Texto de conteúdo |
| `text.muted` | `#64748B` | `#94A3B8` | Subtítulos, labels, placeholders |
| `success` | `#22C55E` | `#34D399` | Online, Em uso, saudável |
| `warning` | `#F59E0B` | `#FBBF24` | Alerta, aviso de validade |
| `danger` | `#EF4444` | `#F87171` | Erro, Desconectar, Zona de perigo |
| `info` | `#0EA5E9` | `#38BDF8` | Info, Debug |
| `trace` / `debug` / `warn` / `error` / `fatal` | — | slate / roxo / âmbar / vermelho / magenta | Níveis de log |

Regras: a cor semântica nunca substitui o texto — sempre acompanha rótulo ou ícone. `brand.500` é a única cor de ação; nenhuma seção usa cor decorativa.

### 2.2. Tipografia

- **Inter** (400/500/600/700) para interface, com fallback `system-ui`.
- **JetBrains Mono** para números, IDs, timestamps, IPs, comandos, logs e valores de métrica.
- Escala: título de card `14–16px/600`; subtítulo `13px/400` em `text.muted`; label de campo `13px/500`; corpo `14px`; texto de tabela `13px`; meta `11–12px`; badge `10–11px` em maiúscula com `tracking-wider`.

### 2.3. Forma, espaço e movimento

- Raio: `8px` em inputs e botões pequenos, `12px` (`rounded-xl`) em cards e pills, `16px` (`rounded-2xl`) no ícone de estado vazio, `9999px` em pílulas e avatares.
- Card: `bg-surface.card` + `border 1px border` + `rounded-xl`, sem sombra no dark; no claro, sombra mínima opcional.
- Transições: `background-color 180ms ease`, `border-color 180ms ease`, `color 150ms ease`. Nada acima de 200 ms.
- Scrollbar: 6 px, thumb `rgba(148,163,184,0.35)`, hover `0.55`.
- Espaçamento: gap de 16 px entre cards, 24 px entre seções, padding de 16–24 px dentro do card.

---

## 3. Anatomia do shell

```
┌──────────────┬───────────────────────────────────────────────────────┐
│  SIDEBAR     │  TOPBAR: breadcrumb ··············· ação de suporte   │
│  (288 px)    ├───────────────────────────────────────────────────────┤
│              │                                                       │
│  logo +      │  CONTEÚDO (coluna única, max-w ~1264 px)             │
│  badge plano │   ┌─────────────────────────────────────────────┐     │
│  cluster     │   │ card: título + subtítulo ······ ação       │     │
│  pill status │   ├─────────────────────────────────────────────┤     │
│              │   │ corpo (tabela / formulário / gráficos)      │     │
│  ─ Principal │   └─────────────────────────────────────────────┘     │
│  ─ Infra     │                                                       │
│  ─ Ferrament. │                                                       │
│  ─ Config.   │                                                       │
│              │                                                       │
│  ──────────  │                                                       │
│  card usuário │                                                       │
└──────────────┴───────────────────────────────────────────────────────┘
```

**Sidebar (fixa, `w-72`, rolagem interna, sticky):**

1. **Marca** — logo + nome do produto; à direita, badge do plano (ex.: `Diamond`, âmbar, borda âmbar 30 %).
2. **Contexto do host** — uma linha `11px` em `text.muted`: cluster, vCPU e RAM (ex.: `SION • 4 vCPU / 4 GB`).
3. **Pill de status** — faixa arredondada com fundo esmeralda 10 %, borda 20 %, ponto pulsante, rótulo (`Tudo operacional`) e percentual em mono à direita.
4. **Grupos de navegação** — títulos em `11px` maiúsculo `tracking-wider` com chevron de colapso; itens com ícone de 18 px à esquerda, `14px/500`. Item ativo: fundo `border` do tema ativo + `font-semibold`. Itens com badge (contagem) à direita; itens `NOVO`/`EM BREVE` com badge neutro e desabilitados.
5. **Rodapé** — card do usuário: avatar 36 px circular, nome, badge de plano, botão `···`.

**Topbar:** breadcrumb horizontal com chevrons (`Usuário › Seção › Recurso`), à esquerda; botão de suporte/contato alinhado à direita.

**Padrão drill-down por recurso:** ao abrir um recurso (aplicação, banco, container), a sidebar troca para: link `‹ Voltar para <seções>`, card-seletor do recurso (avatar + nome + status `Online` com ponto verde + chevron de troca) e a lista de abas do recurso. É o padrão usado por `Visão geral`, `Logs`, `Console`, `Métricas`, `Backups`, `Variáveis`, `Arquivos` e `Configurações`.

---

## 4. Padrões de componente

### 4.1. Toolbar de lista

Busca à esquerda (`Buscar por nome, descrição ou ID…`, com ícone de lupa), chips de filtro ou select à direita (`Status`, `Tipo`, `Linguagem`, `Projeto`), botão de refresh só com ícone e **botão primário** branco com ícone `+` (`Novo projeto`, `Criar database`, `Upload`, `Adicionar domínio`).

### 4.2. Estado vazio

Card centralizado, sem borda interna: ícone grande dentro de `rounded-2xl` com fundo cinza, título em negrito, descrição em `text.muted` (2 linhas), fileiras de tags de benefício e uma frase final de CTA. Ex.: *Nenhum domínio personalizado — Adicione um domínio personalizado para servir seus sites em uma URL própria.*

### 4.3. Tabela

Cabeçalho `11px` maiúsculo em `text.muted`, com ícones de ordenação; linhas com hover sutil e `border-bottom`; colunas de ação à direita com ícones de 16 px (copiar, excluir, chevron `›`) sem rótulo; rodapé com `Itens por página` (select 20/50/100), setas de paginação e contador (`2 apps`).

### 4.4. Formulário

Rótulo em `13px/500` sobre o campo; dois campos por linha; grid de colunas fixas para campos curtos e `flex-1` para o principal. Campos somente leitura viram badge cinza com botão de copiar (`ID  nano ⧉`, `LINGUAGEM  Dockerfile`). Alternador booleano é switch verde à direita da linha, com descrição secundária abaixo.

### 4.5. Chips e pills

- **Chip de seleção** — borda 1 px, `rounded-lg`, texto `13px`; selecionado com fundo `surface.elevated` e borda mais forte. Contadores em `text-muted` (`playwright 15`).
- **Pill de status** — `rounded-md` com fundo da cor semântica a 10–15 %, borda a 20–30 % e texto na cor cheia: `Online`, `Em uso`, `Livre`, `Conectado`, `Ao vivo`, `Novo`, `Em breve`.
- **Badge de contagem** — `0/200` em `text.muted` ao lado do título.

### 4.6. Painel de detalhe

Card à direita com pares rótulo/valor alinhados: rótulo em `text.muted` à esquerda, valor à direita; valores que se copiam ganham ícone de cópia. Separado por linha divisória quando muda de grupo (ex.: `Criado em` / `Último restart`).

### 4.7. Avisos

- **Informativo:** faixa com fundo neutro, borda cinza, ícone `ℹ`, texto `13px`.
- **Aviso:** faixa âmbar, borda âmbar 40 %, ícone de alerta.
- **Erro:** faixa vermelha, borda vermelha 40 %, ícone de alerta.
- **Aviso da página:** faixa no topo do conteúdo, fora de qualquer card, para o resultado de uma operação que roda em segundo plano (renovação de certificado, remoção de domínio). A faixa fica oculta enquanto não há mensagem, e é reescrita — não empilhada — a cada resultado. É o único lugar onde o erro de uma operação disparada na tabela aparece: o aviso do painel correspondente fica escondido atrás do painel fechado.
- **Zona de perigo:** card com borda vermelha 40 %, título em vermelho, ação destrutiva em `outline` vermelho.

### 4.8. Rótulo de validade do certificado

O prazo do certificado aparece em duas formas, na mesma linha:

- **No cartão do domínio do painel:** `emitido por <emissor> · válida até <AAAA-MM-DD HH:MM:SS> · vence em N dias`.
- **Na tabela de domínios:** a data de validade em `mono`, com o estado do site ao lado (`Publicado` em pill verde, `Aguardando certificado` em pill neutro).

A contagem é em dias, exceto quando falta menos de um dia: nesse caso o texto passa para horas (`vence em 11 horas`), porque dizer "vence hoje" de um certificado que vive meio dia seria enganoso. Um certificado já vencido aparece como `venceu há N dias`.

---

## 5. Padrões de tela

| Tela | Estrutura |
| :--- | :--- |
| **Lista** | Toolbar (busca + filtros + primária) → tabela ou estado vazio → paginação |
| **Detalhe de recurso** | Cabeçalho (avatar 48 px, nome, pill de status, botão abrir, "ativo há N dias", ações: Parar / Reiniciar / Backup / Rebuild) → 3 cards de métrica → grid 2 colunas (Atividade recente \| Detalhes) → barra de abas |
| **Logs** | Toolbar (busca, janela, Timestamp, pill `Ao vivo`, expand, `···`) → linha de filtros por nível com contagem → linhas mono com timestamp ISO, `[TAG]`, nível colorido e borda esquerda na cor do nível |
| **Métricas** | Tabs (Hardware / Web) + pill `Ao vivo` + select de janela → grade 2×2 de gráficos: Uso de memória (área + linha de limite tracejada em vermelho), Uso de CPU (%), Disco I/O (Leitura/Escrita), Rede (Upload/Download). Cada gráfico traz `Limite: …` e badge do percentual atual |
| **Console** | Card de altura total com pill `Conectado`, botões `Limpar`, `Desconectar` (vermelho) e expand → terminal mono |
| **Variáveis** | Cabeçalho com `{}` + título + contador `0/200` → toolbar (busca, `Mostrar`, `Copiar tudo`, `Colar .env`, `Adicionar`) → nota de precedência → tabela CHAVE/VALOR com inputs inline e ações (olho, copiar, excluir) → `Remover todas` → disclosure de variáveis de build |
| **Wizard de deploy** | Card com título e a nota de que nenhum `.env` é criado → trilha de quatro etapas (Aplicação, Exposição, Variáveis, Revisão) → uma etapa por vez: formulário de dois campos por linha, grade de presets, lista de variáveis com máscara → revisão com o resumo do plano e o `compose.yaml` em bloco mono → rodapé com `Voltar` / `Continuar` / `Publicar` |
| **Configurações** | Cards empilhados (título + subtítulo), dentro deles sub-cards de formulário; barra de ações fixa no rodapé (`Recarregar` / `Salvar alterações`) |
| **Minha conta** | Cards: Perfil (avatar 96 px + trocar avatar), Informações da conta (linhas ícone + valor + `Editar`), Contas conectadas, Aparência (temas e idiomas em chips), Sessões ativas (dispositivo, IP parcial, última atividade, id curto, `Sair`/`Encerrar`), Zona de perigo |
| **Domínios** | Card `Domínio do painel` (perfil, URL de acesso com botão de copiar, IP público com a origem da detecção, porta e estado do certificado; aviso permanente de tráfego em texto claro no perfil por IP; ação `Remover domínio do painel` com a nota de que o acesso por IP continua) → card `Proxy gerenciado` (estado do proxy, portas 80 e 443, proxies externos no host) → faixa de aviso dos certificados perto do vencer (âmbar dentro de 30 dias, vermelho dentro de 7 dias ou já vencidos, com o número de dias que faltam; o certificado interno do proxy fica fora do alarme, porque a CA local o reemite a cada reinício) → tabela dos domínios publicados (domínio, destino, estado, validade do certificado, renovar, remover; o botão `Renovar` só existe nos domínios com TLS, e a coluna mostra `Renovando…` enquanto a renovação corre e a pill `Falhou` quando ela não deu certo) → botão primário `Publicar domínio` → trilha de quatro etapas (Domínio, Destino, TLS, Revisão) → aviso de DNS e de conflito de porta → revisão com o plano e o estado do DNS → rodapé com `Voltar` / `Continuar` / `Publicar domínio` → bloco de confirmação de senha (a publicação, a remoção e a renovação exigem reautenticação) |

O `Renovar` pede confirmação antes de agir: *“Renovar o certificado de
<domínio>? O proxy gerenciado é reiniciado durante a operação.”* A renovação
não acontece dentro da requisição — ela roda em segundo plano, no host, e o
resultado chega depois. O navegador acompanha por polling, tolera a queda de
rede do reinício do proxy e recarrega a página quando o certificado novo
entra no lugar do antigo. O resultado (renovado ou falhado, com o motivo) sai
na faixa de aviso da página.

---

## 6. Adaptação ao painel single-node

### 6.1. O que entra

| Bloco do layout | Destino no TinyPanel | Requisito |
| :--- | :--- | :--- |
| Visão geral | Dashboard do host + do container | RF-04, RF-05 |
| Aplicações / Projetos | Aplicações Docker Compose com wizard | RF-07 |
| Banco de dados | PostgreSQL, MySQL e Redis em Docker | RF-10 |
| Domínios → Domínios personalizados | **Domínio do painel**, verificado e com TLS | RF-16 |
| Domínios → Subdomínios | Domínios das aplicações hospedadas | RF-08 |
| Logs | Syslog, auth e logs de container via SSE | RF-12 |
| Console | Console web com reautenticação | RF-12 |
| Métricas | CPU, RAM, swap, disco e load via SSE | RF-04, RF-06 |
| Variáveis | `.env` criptografado com máscara/revelação | RF-09 |
| Configurações | Parâmetros de deploy (memória, runtime, auto-restart) e do host | RF-07, RF-15 |
| Backups / Atividade | Dumps e prune da CLI de manutenção | RF-14 |
| Edge | Proxy reverso e conflitos de porta | RF-08 |
| Minha conta → Sessões ativas | Tabela `sessions` com revogação | RF-01 |
| Minha conta → Aparência | Tema claro/escuro | RF-01 |

### 6.2. O que fica fora de escopo

`VPS`, `CDN`, `Object storage`, `Snapshots`, `Builds`, `Templates`, `Chaves de API`, `Variáveis globais`, `Team`, `Integração com GitHub`, `Webhooks`, `Plano & Faturamento` e `Projetos` são recursos de plataforma SaaS do produto Discloud, não do painel single-node. O item `Projetos` é substituído pela noção de *cluster/host* único, já refletida no card de contexto da sidebar.

O badge de plano some e vira um badge de **versão do painel** e de **perfil do usuário** (`admin` / `operator`).

### 6.3. Ajustes necessários

- **Sem multi-tenant:** não há seletor de conta nem menu de troca de time no topbar; o breadcrumb começa em `Painel ›`.
- **Sem troca de cluster:** o card de contexto da sidebar é fixo e informational.
- **Domínios:** a seção precisa de um terceiro bloco, **Domínio do painel**, acima dos subdomínios das aplicações, com IP público detectado, URL de acesso, estado do certificado e ação de remoção — é a interface da RF-16.
- **Ciclo de vida do certificado:** o bloco de domínios mostra o prazo de validade, avisa quando o certificado está perto de vencer e oferece a renovação manual. A emissão é do proxy gerenciado, e o painel só administra os domínios que ele mesmo publicou.
- **Console:** o console WebSocket usará `/console/ws`, no mesmo host e no mesmo certificado do painel, sem subdomínio próprio. O console não faz parte da versão `v0.1.0`; a implementação está prevista para uma fase posterior.
- **Sem CDN:** Tailwind, DaisyUI, Alpine.js e HTMX são compilados e servidos localmente; o `cdn.tailwindcss.com` do protótipo `docs/template.html` é referência visual, não implementação.

---

## 7. Checklist de implementação

- [x] Tokens de cor, tipografia, raio e movimento em um único arquivo de tema
- [x] Sidebar com marca, contexto do host, pill de status, grupos colapsáveis e card de usuário
- [x] Topbar com breadcrumb e ação de suporte
- [x] Modo drill-down por recurso com seletor e abas
- [x] Toolbar de lista com busca, filtros, refresh e ação primária
- [x] Estado vazio padronizado com ícone, título, descrição e benefícios
- [ ] Tabela com ordenação, ações por linha e paginação
- [ ] Formulário em dois campos por linha, campo somente leitura com cópia e switch booleano
- [ ] Chips de seleção com contador, pills de status e badge de contagem
- [x] Painel de detalhe com pares rótulo/valor e valores copiáveis
- [x] Faixa informativa e card de zona de perigo
- [x] Faixa de aviso âmbar, faixa de erro e aviso no nível da página para operações em segundo plano
- [x] Cabeçalho de recurso com avatar, status, ações e metadados
- [ ] Tela de logs com filtros por nível e linhas coloridas por nível
- [x] Grade de gráficos com linha de limite e badge de percentual
- [ ] Console com indicador de conexão, ações e área mono
- [x] Tela de variáveis com contador, máscara/revelação, cópia e colagem de `.env`
- [ ] Barra de ações fixa nas telas de configuração
- [x] Tema claro/escuro completo, com o escuro como padrão
- [x] Layout responsivo com sidebar recolhida no mobile

Os itens marcados foram implementados nas Fases 3 e 4 do plano. O drill-down e o cabeçalho de recurso chegaram com o host como primeiro recurso: a sidebar troca as seções por link de volta, card-seletor e abas, e a tela traz avatar, pill de status, ações e metadados. A grade de gráficos é o histórico compacto de 24 horas em SVG.

O que ficou aberto depende de telas que ainda não existem: logs, console, variáveis e barra de ações fixas entram junto das telas correspondentes; ordenação e paginação dependem de volume de dados; e formulário, contador de chips e badge de contagem dependem das telas de configuração.
