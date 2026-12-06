<?php

declare(strict_types=1);

namespace Panel\Proxy;

/**
 * Estado do host em relação ao proxy.
 *
 * Vem da leitura feita pelo wrapper privilegiado — é o wrapper que consegue
 * dizer quem ocupa a porta 80, porque o nome do processo só é visível para o
 * root. O painel nunca pergunta isso ao sistema diretamente: ele pergunta ao
 * wrapper e interpreta a resposta.
 *
 * O que interessa aqui é a distinção entre o proxy **gerenciado** (o do
 * painel, que é dono das portas 80 e 443) e um proxy **estranho** (um Caddy
 * ou Nginx já instalado no host). O primeiro é esperado; o segundo nunca é
 * tocado — o painel apenas informa o conflito.
 */
final class HostState
{
    /** Proxy gerenciado ativo. */
    public const MANAGED_ACTIVE = 'active';

    /** Proxy gerenciado instalado, mas parado. */
    public const MANAGED_INACTIVE = 'inactive';

    /** Proxy gerenciado não instalado neste host. */
    public const MANAGED_MISSING = 'ausente';

    /** Estado do proxy gerenciado desconhecido (o wrapper não respondeu). */
    public const MANAGED_UNKNOWN = 'desconhecido';

    /** Porta livre. */
    public const PORT_FREE = 'livre';

    /** Porta ocupada pelo proxy gerenciado do painel. */
    public const PORT_MANAGED = 'gerenciado';

    /** Porta ocupada por um processo que não é do painel. */
    public const PORT_FOREIGN = 'externo';

    /** Estado desconhecido (o wrapper não respondeu). */
    public const PORT_UNKNOWN = 'desconhecido';

    /**
     * @param array{name: string, pid: int}|null $port80Owner
     * @param array{name: string, pid: int}|null $port443Owner
     * @param list<string> $hostProxies
     */
    private function __construct(
        public readonly string $managed,
        public readonly string $port80,
        public readonly ?array $port80Owner,
        public readonly string $port443,
        public readonly ?array $port443Owner,
        public readonly array $hostProxies,
    ) {
    }

    /**
     * Interpreta a saída do wrapper.
     */
    public static function fromWrapperOutput(string $stdout): self
    {
        $values = [];

        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);

            $values[trim($key)] = trim($value);
        }

        [$port80, $owner80] = self::parsePort($values['port80'] ?? '');
        [$port443, $owner443] = self::parsePort($values['port443'] ?? '');

        $hostProxies = [];

        foreach (explode(',', $values['hostproxy'] ?? '') as $proxy) {
            $proxy = trim($proxy);

            if ($proxy !== '') {
                $hostProxies[] = $proxy;
            }
        }

        $managed = $values['managed'] ?? self::MANAGED_UNKNOWN;

        if (!in_array($managed, [self::MANAGED_ACTIVE, self::MANAGED_INACTIVE, self::MANAGED_MISSING], true)) {
            $managed = self::MANAGED_UNKNOWN;
        }

        return new self($managed, $port80, $owner80, $port443, $owner443, $hostProxies);
    }

    /**
     * Um estado vazio, para quando o wrapper não responde.
     */
    public static function unknown(): self
    {
        return new self(self::MANAGED_UNKNOWN, self::PORT_UNKNOWN, null, self::PORT_UNKNOWN, null, []);
    }

    /**
     * O proxy gerenciado está no ar?
     */
    public function managedRunning(): bool
    {
        return $this->managed === self::MANAGED_ACTIVE;
    }

    /**
     * Existe um proxy de host que o painel não pode tocar?
     */
    public function hasForeignProxy(): bool
    {
        return $this->hostProxies !== [];
    }

    /**
     * Alguma porta do proxy está ocupada por um processo estranho?
     */
    public function hasForeignPort(): bool
    {
        return $this->port80 === self::PORT_FOREIGN || $this->port443 === self::PORT_FOREIGN;
    }

    /**
     * As portas 80 e 443 estão prontas para o proxy do painel?
     */
    public function portsAvailable(): bool
    {
        return !$this->hasForeignPort();
    }

    /**
     * A porta bloqueada e o processo que a ocupa.
     *
     * @return array{port: int, name: string, pid: int}|null
     */
    public function blockedPort(): ?array
    {
        foreach ([80 => $this->port80Owner, 443 => $this->port443Owner] as $port => $owner) {
            if ($this->portStateFor($port) !== self::PORT_FOREIGN || $owner === null) {
                continue;
            }

            return ['port' => $port, 'name' => $owner['name'], 'pid' => $owner['pid']];
        }

        return null;
    }

    /**
     * O estado de uma porta.
     */
    private function portStateFor(int $port): string
    {
        return $port === 80 ? $this->port80 : $this->port443;
    }

    /**
     * Interpreta a linha de uma porta.
     *
     * @return array{0: string, 1: array{name: string, pid: int}|null}
     */
    private static function parsePort(string $value): array
    {
        if ($value === '' || $value === self::PORT_FREE) {
            return [self::PORT_FREE, null];
        }

        if ($value === self::PORT_MANAGED) {
            return [self::PORT_MANAGED, null];
        }

        if (!str_starts_with($value, self::PORT_FOREIGN . ':')) {
            return [self::PORT_UNKNOWN, null];
        }

        $parts = explode(':', substr($value, strlen(self::PORT_FOREIGN) + 1));
        $name = $parts[0] ?? '';
        $pid = (int) ($parts[1] ?? 0);

        if ($name === '') {
            return [self::PORT_UNKNOWN, null];
        }

        return [self::PORT_FOREIGN, ['name' => $name, 'pid' => $pid]];
    }
}
