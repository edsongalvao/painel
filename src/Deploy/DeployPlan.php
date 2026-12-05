<?php

declare(strict_types=1);

namespace Panel\Deploy;

/**
 * Plano de deploy já validado.
 *
 * O plano é montado a partir dos dados do formulário e passa por todas as
 * validações antes de virar arquivo. Ele carrega **apenas os nomes** das
 * variáveis: o valor nunca entra no plano, no YAML ou em qualquer arquivo
 * gerado pelo painel.
 *
 * O plano é a única fonte de verdade do deploy — o servidor o reconstrói a
 * partir da requisição e nunca confia em um plano vindo do navegador.
 */
final class DeployPlan
{
    /** Memórias possíveis para o container. */
    public const MEMORY_OPTIONS = ['128M', '256M', '512M', '1G', '2G'];

    /** Slugs reservados: nomes que não podem virar uma aplicação. */
    public const RESERVED_SLUGS = ['panel', 'tinypanel', 'www', 'api', 'default'];

    /** Portas reservadas para o proxy do painel. */
    public const RESERVED_PORTS = [80, 443];

    /**
     * @param array{id: string, label: string, image: string, command: list<string>, port: int|null, description: string} $preset
     * @param list<string> $variables
     */
    private function __construct(
        public readonly string $name,
        public readonly string $slug,
        public readonly array $preset,
        public readonly ?int $publicPort,
        public readonly ?string $domain,
        public readonly string $memory,
        public readonly array $variables,
    ) {
    }

    /**
     * Monta o plano a partir dos dados do formulário.
     *
     * @param array<string, mixed> $input
     *
     * @throws DeployException quando algum campo não passa na validação
     */
    public static function fromInput(array $input): self
    {
        $name = trim((string) ($input['name'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 64) {
            throw new DeployException('O nome da aplicação deve ter entre 2 e 64 caracteres.');
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new DeployException('O nome da aplicação contém caracteres de controle.');
        }

        $slug = trim((string) ($input['slug'] ?? ''));

        if ($slug === '') {
            $slug = ComposeBuilder::slugify($name);
        } else {
            $slug = ComposeBuilder::slugify($slug);
        }

        if (!ComposeBuilder::isValidSlug($slug)) {
            throw new DeployException('O identificador da aplicação deve ter letras minúsculas, números e hífen.');
        }

        if (in_array($slug, self::RESERVED_SLUGS, true)) {
            throw new DeployException('O identificador "' . $slug . '" é reservado pelo painel.');
        }

        $presetId = trim((string) ($input['preset'] ?? ''));
        $preset = Preset::find($presetId);

        if ($preset === null) {
            throw new DeployException('Preset desconhecido: ' . ($presetId === '' ? '(vazio)' : $presetId));
        }

        $publicPort = self::parsePort($input['public_port'] ?? null);

        if ($publicPort !== null && in_array($publicPort, self::RESERVED_PORTS, true)) {
            throw new DeployException(
                'A porta ' . $publicPort . ' é reservada para o proxy do painel. Escolha outra porta.'
            );
        }

        $domain = self::parseDomain($input['domain'] ?? null);

        $memory = trim((string) ($input['memory'] ?? ComposeBuilder::DEFAULT_MEMORY));

        if ($memory === '') {
            $memory = ComposeBuilder::DEFAULT_MEMORY;
        }

        if (!in_array($memory, self::MEMORY_OPTIONS, true)) {
            throw new DeployException('Limite de memória inválido: ' . $memory);
        }

        $variables = self::parseVariables($input['variables'] ?? []);

        return new self(
            $name,
            $slug,
            $preset,
            $publicPort,
            $domain,
            $memory,
            $variables,
        );
    }

    /**
     * O compose.yaml da aplicação.
     *
     * O arquivo é escrito por modelo: o `environment:` traz só o nome de cada
     * variável, e nenhum `env_file:` é emitido.
     */
    public function composeYaml(): string
    {
        return (new ComposeBuilder())->build([
            'slug' => $this->slug,
            'preset' => $this->preset,
            'domain' => $this->domain,
            'publicPort' => $this->publicPort,
            'variables' => $this->variables,
            'memory' => $this->memory,
        ]);
    }

    /**
     * O Caddyfile da aplicação, quando o preset usa o FrankenPHP.
     */
    public function caddyfile(): ?string
    {
        if ($this->preset['id'] !== Preset::PHP_FRANKENPHP) {
            return null;
        }

        $port = (int) ($this->preset['port'] ?? 8000);

        return (new ComposeBuilder())->buildCaddyfile($this->slug, $port);
    }

    /**
     * Os nomes das variáveis que a aplicação recebe.
     *
     * @return list<string>
     */
    public function variableNames(): array
    {
        return $this->variables;
    }

    /**
     * O plano em forma de dados, para a API e para a tela.
     *
     * Nunca inclui valores de variável: apenas os nomes.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'slug' => $this->slug,
            'preset' => [
                'id' => $this->preset['id'],
                'label' => $this->preset['label'],
                'image' => $this->preset['image'],
                'command' => $this->preset['command'],
                'port' => $this->preset['port'],
                'description' => $this->preset['description'],
            ],
            'public_port' => $this->publicPort,
            'domain' => $this->domain,
            'memory' => $this->memory,
            'variables' => $this->variables,
            'compose' => $this->composeYaml(),
        ];
    }

    /**
     * @param mixed $value
     */
    private static function parsePort(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);

        if ($raw === '') {
            return null;
        }

        if (preg_match('/^[0-9]{1,5}$/', $raw) !== 1) {
            throw new DeployException('Porta pública inválida: ' . $raw);
        }

        $port = (int) $raw;

        if ($port < 1 || $port > 65535) {
            throw new DeployException('Porta fora do intervalo permitido: ' . $port);
        }

        return $port;
    }

    private static function parseDomain(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $domain = strtolower(trim((string) $value));

        if ($domain === '') {
            return null;
        }

        $pattern = '/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

        if (preg_match($pattern, $domain) !== 1) {
            throw new DeployException('Domínio inválido: ' . $domain);
        }

        return $domain;
    }

    /**
     * @param mixed $value
     *
     * @return list<string>
     */
    private static function parseVariables(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (!is_array($value)) {
            throw new DeployException('A lista de variáveis é inválida.');
        }

        $variables = [];

        foreach ($value as $name) {
            $name = trim((string) $name);

            if ($name === '') {
                continue;
            }

            if (!VariableChannel::isValidName($name)) {
                throw new DeployException('Nome de variável inválido: ' . $name);
            }

            if (!in_array($name, $variables, true)) {
                $variables[] = $name;
            }
        }

        return $variables;
    }
}
