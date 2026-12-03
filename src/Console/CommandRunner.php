<?php

declare(strict_types=1);

namespace Panel\Console;

use InvalidArgumentException;
use RuntimeException;

final class CommandRunner
{
    private const MAX_RUNTIME_SECONDS = 10;
    private const MAX_OUTPUT_BYTES = 16384;

    private const COMMANDS = [
        'uptime' => ['/usr/bin/uptime'],
        'df -h' => ['/usr/bin/df', '-h'],
        'free -h' => ['/usr/bin/free', '-h'],
        'docker ps' => ['/usr/bin/docker', 'ps'],
        'docker stats' => ['/usr/bin/docker', 'stats', '--no-stream'],
        'systemctl is-active vps-panel.service' => [
            '/usr/bin/systemctl',
            'is-active',
            'vps-panel.service',
        ],
    ];

    public function allowedCommands(): array
    {
        return array_merge(['help', 'clear'], array_keys(self::COMMANDS));
    }

    public function run(string $command): array
    {
        $command = trim($command);
        if ($command === 'help') {
            return [
                'output' => "Comandos disponíveis:\r\n  " . implode("\r\n  ", $this->allowedCommands()) . "\r\n",
                'exit_code' => 0,
                'clear' => false,
            ];
        }
        if ($command === 'clear') {
            return ['output' => '', 'exit_code' => 0, 'clear' => true];
        }
        if (!isset(self::COMMANDS[$command])) {
            throw new InvalidArgumentException('Comando não permitido. Use help para ver a lista.');
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $environment = [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LANG' => 'C',
            'TERM' => 'dumb',
            'NO_COLOR' => '1',
            'SYSTEMD_COLORS' => '0',
        ];
        $process = proc_open(self::COMMANDS[$command], $descriptors, $pipes, '/', $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível iniciar o comando permitido.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = '';
        $deadline = microtime(true) + self::MAX_RUNTIME_SECONDS;
        $exitCode = -1;
        $timedOut = false;

        do {
            foreach ([1, 2] as $index) {
                $chunk = stream_get_contents($pipes[$index]);
                if ($chunk !== false && $chunk !== '') {
                    $output .= $chunk;
                }
            }

            if (strlen($output) >= self::MAX_OUTPUT_BYTES) {
                $output = substr($output, 0, self::MAX_OUTPUT_BYTES) . "\r\n[saída truncada]\r\n";
                proc_terminate($process);
                break;
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = (int) $status['exitcode'];
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                proc_terminate($process);
                break;
            }
            usleep(50000);
        } while (true);

        foreach ([1, 2] as $index) {
            $chunk = stream_get_contents($pipes[$index]);
            if ($chunk !== false && $chunk !== '') {
                $output .= $chunk;
            }
            fclose($pipes[$index]);
        }
        $closeCode = proc_close($process);

        if ($timedOut) {
            $output .= "\r\n[comando encerrado: limite de 10 segundos]\r\n";
        }
        $output = substr($output, 0, self::MAX_OUTPUT_BYTES);
        $output = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $output) ?? '';

        return [
            'output' => $output,
            'exit_code' => $exitCode >= 0 ? $exitCode : $closeCode,
            'clear' => false,
        ];
    }
}
