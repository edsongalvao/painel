<?php

declare(strict_types=1);

namespace Panel\Deploy;

/**
 * Chamadas ao wrapper privilegiado.
 *
 * O painel não fala com o Docker diretamente: o acesso ao socket é um
 * privilégio elevado e passa por `/usr/local/bin/panel-wrapper`, que só aceita
 * subcomandos de uma allowlist. Aqui o comando é montado como **array**, sem
 * shell: nenhum dado do navegador vira argumento de shell.
 *
 * O ambiente repassado ao wrapper é mínimo e previsível. As variáveis da
 * aplicação **não** vão por aqui: elas trafegam pela entrada padrão, e é o
 * wrapper que as injeta no ambiente do processo de deploy.
 */
final class Wrapper implements WrapperRunner
{
    public const PATH = '/usr/local/bin/panel-wrapper';

    /**
     * @param list<string> $arguments
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function run(array $arguments, string $stdin = '', int $timeout = 120): array
    {
        $command = array_merge(['sudo', '-n', self::PATH], $arguments);

        $environment = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'HOME' => '/root',
            'LANG' => 'C.UTF-8',
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($command, $descriptors, $pipes, null, $environment);

        if (!is_resource($process)) {
            return [
                'status' => 1,
                'stdout' => '',
                'stderr' => 'Não foi possível executar o wrapper privilegiado.',
            ];
        }

        if ($stdin !== '') {
            $written = 0;
            $length = strlen($stdin);

            // A escrita pode ser parcial: o pipe tem buffer finito e o wrapper
            // lê o payload por partes.
            while ($written < $length) {
                $chunk = @fwrite($pipes[0], substr($stdin, $written));

                if ($chunk === false || $chunk === 0) {
                    break;
                }

                $written += $chunk;
            }
        }

        @fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $deadline = microtime(true) + $timeout;

        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);

            $status = proc_get_status($process);

            if (!$status['running']) {
                break;
            }

            if (microtime(true) >= $deadline) {
                $timedOut = true;

                break;
            }

            usleep(50000);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);

        @fclose($pipes[1]);
        @fclose($pipes[2]);

        if ($timedOut) {
            // Sem isto, proc_open esperaria o processo terminar e a requisição
            // ficaria presa mesmo depois do prazo.
            @proc_terminate($process, 15);
        }

        $exitCode = proc_close($process);

        if ($timedOut) {
            return [
                'status' => 124,
                'stdout' => trim($stdout),
                'stderr' => 'O deploy excedeu o tempo limite de ' . $timeout . ' segundos.',
            ];
        }

        return [
            'status' => $exitCode,
            'stdout' => trim($stdout),
            'stderr' => trim($stderr),
        ];
    }

    /**
     * Publica uma aplicação com o Docker Compose.
     *
     * As variáveis viajam pela entrada padrão, nunca por argumento: o valor
     * é decifrado no painel, codificado em base64 e entregue ao wrapper, que
     * o injeta no ambiente do processo de deploy.
     *
     * @param array<string, string> $values
     *
     * @return array{status: int, stdout: string, stderr: string}
     */
    public function deploy(string $slug, array $values, int $timeout = 300): array
    {
        return $this->run(['deploy', $slug], VariableChannel::encode($values), $timeout);
    }

    /**
     * A porta está em escuta no host?
     */
    public function portInUse(int $port): ?bool
    {
        $result = $this->run(['port-in-use', (string) $port]);

        if ($result['status'] !== 0) {
            return null;
        }

        return $result['stdout'] === 'em-uso';
    }

    /**
     * O Docker Engine está disponível?
     */
    public function dockerAvailable(): bool
    {
        $result = $this->run(['docker-version']);

        return $result['status'] === 0 && $result['stdout'] !== '';
    }
}
