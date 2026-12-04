<?php

declare(strict_types=1);

namespace Panel\Telemetry;

/**
 * Fonte das métricas do sistema operacional.
 *
 * A interface existe para que o coletor possa ser exercitado em qualquer
 * plataforma: a implementação de produção lê o /proc do Linux, e os testes
 * usam uma implementação com valores fixos. Toda métrica pode devolver null
 * quando não for possível lê-la — a interface degrada sem quebrar a tela.
 */
interface MetricsSource
{
    /**
     * Contadores acumulados de CPU: jiffies ociosos e jiffies totais.
     *
     * O percentual de uso é a diferença entre duas leituras: um contador
     * absoluto não diz quanto a CPU foi ocupada.
     *
     * @return array{idle: int, total: int}|null
     */
    public function cpuTicks(): ?array;

    /**
     * Memória e swap.
     *
     * @return array{total_mb: float, used_mb: float, percent: float, swap_total_mb: float, swap_used_mb: float, swap_percent: float}|null
     */
    public function memory(): ?array;

    /**
     * Carga média do sistema.
     *
     * @return array{load1: float, load5: float, load15: float}|null
     */
    public function load(): ?array;

    /**
     * Uso do disco que contém o caminho informado.
     *
     * @return array{total_gb: float, used_gb: float, percent: float}|null
     */
    public function disk(string $path): ?array;

    /**
     * Segundos desde o boot do host.
     */
    public function uptimeSeconds(): ?int;
}
