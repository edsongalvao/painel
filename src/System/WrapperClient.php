<?php

declare(strict_types=1);

namespace Panel\System;

use RuntimeException;

class WrapperClient
{
    public function __construct(
        private readonly string $sudoBinary = '/usr/bin/sudo',
        private readonly string $wrapperBinary = '/usr/local/bin/panel-wrapper'
    ) {
    }

    public function run(array $arguments): string
    {
        $process = proc_open(
            array_merge([$this->sudoBinary, '-n', $this->wrapperBinary], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Não foi possível iniciar o wrapper administrativo.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            throw new RuntimeException('Wrapper administrativo retornou erro.');
        }
        return trim((string) $stdout);
    }
}
