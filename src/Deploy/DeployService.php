<?php

declare(strict_types=1);

namespace Panel\Deploy;

use Panel\Database\Database;
use Panel\Security\EnvStore;

/**
 * Execução do deploy de uma aplicação.
 *
 * O serviço garante as duas propriedades do projeto:
 *
 * 1. **Nenhum `.env` persistente.** O diretório da aplicação recebe apenas o
 *    `compose.yaml` (e o `Caddyfile` do preset PHP). Um `.env` antigo é
 *    removido, e o wrapper passa `--env-file /dev/null` ao Compose para que
 *    nem um `.env` deixado no diretório seja lido.
 *
 * 2. **Nenhum valor no YAML.** As variáveis entram no `environment:` apenas
 *    pelo nome. O valor sai do {@see EnvStore} já decifrado em memória, viaja
 *    pela entrada padrão do wrapper em base64 e é injetado no ambiente do
 *    processo do Docker Compose. Ele não vai para arquivo, para o YAML nem
 *    para argumento de processo.
 */
final class DeployService
{
    /** Tempo máximo do deploy, em segundos. */
    public const DEPLOY_TIMEOUT = 300;

    /** Máscara que substitui um valor de variável em qualquer texto de saída. */
    public const REDACTED = '[oculto]';

    public function __construct(
        private readonly Database $database,
        private readonly EnvStore $envStore,
        private readonly WrapperRunner $wrapper,
        private readonly string $appsDir,
        private readonly ComposeBuilder $builder = new ComposeBuilder(),
    ) {
    }

    /**
     * Monta o plano a partir dos dados do formulário.
     *
     * @param array<string, mixed> $input
     */
    public function plan(array $input): DeployPlan
    {
        return DeployPlan::fromInput($input);
    }

    /**
     * Os avisos do plano, antes de publicar.
     *
     * @return list<string>
     */
    public function warnings(DeployPlan $plan): array
    {
        $warnings = [];

        if (!$this->wrapper->dockerAvailable()) {
            $warnings[] = 'O Docker Engine não está disponível neste host: a publicação vai falhar.';
        }

        if ($plan->publicPort !== null) {
            $inUse = $this->wrapper->portInUse($plan->publicPort);

            if ($inUse === true) {
                $warnings[] = 'A porta ' . $plan->publicPort . ' já está em escuta neste host.';
            }
        }

        if ($plan->variables === []) {
            $warnings[] = 'Nenhuma variável foi selecionada: a aplicação sobe sem variáveis de ambiente.';
        }

        foreach ($plan->variables as $name) {
            if (!$this->envStore->has($name)) {
                $warnings[] = 'A variável ' . $name . ' não existe mais no store cifrado.';
            }
        }

        return $warnings;
    }

    /**
     * Publica a aplicação.
     *
     * @return array<string, mixed>
     *
     * @throws DeployException
     */
    public function apply(DeployPlan $plan): array
    {
        $existing = $this->database->fetchOne('SELECT id FROM apps WHERE slug = ?', [$plan->slug]);

        if ($existing !== null) {
            throw new DeployException('Já existe uma aplicação com o identificador "' . $plan->slug . '".');
        }

        // Conflito de porta bloqueia a publicação: subir um container cuja
        // porta já está em escuta só produziria um erro do Docker mais
        // tarde, sem explicação.
        if ($plan->publicPort !== null) {
            $inUse = $this->wrapper->portInUse($plan->publicPort);

            if ($inUse === true) {
                throw new DeployException(
                    'A porta ' . $plan->publicPort . ' já está em escuta neste host. Escolha outra porta.'
                );
            }
        }

        $values = [];

        foreach ($plan->variables as $name) {
            $value = $this->envStore->get($name);

            if ($value === null) {
                throw new DeployException('A variável ' . $name . ' não existe no store cifrado.');
            }

            $values[$name] = $value;
        }

        $composePath = $this->writeFiles($plan);

        $now = gmdate('Y-m-d H:i:s');

        $this->database->execute(
            'INSERT INTO apps (name, slug, domain, type, status, compose_path, created_at, updated_at)
             VALUES (:name, :slug, :domain, :type, :status, :compose_path, :created_at, :updated_at)',
            [
                'name' => $plan->name,
                'slug' => $plan->slug,
                'domain' => $plan->domain,
                'type' => $plan->preset['id'],
                'status' => 'pending',
                'compose_path' => $composePath,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        $appId = (int) $this->database->fetchValue('SELECT id FROM apps WHERE slug = ?', [$plan->slug]);

        $result = $this->wrapper->run(
            ['deploy', $plan->slug],
            VariableChannel::encode($values),
            self::DEPLOY_TIMEOUT
        );

        if ($result['status'] !== 0) {
            $this->updateStatus($appId, 'failed', $now);

            $message = $this->scrub(trim($result['stderr']) !== '' ? $result['stderr'] : $result['stdout'], $values);

            throw new DeployException(
                $message !== '' ? 'Falha no deploy: ' . $message : 'Falha no deploy: o wrapper encerrou com erro.'
            );
        }

        foreach ($plan->variables as $name) {
            $this->database->execute(
                'INSERT INTO app_variables (app_id, name, created_at) VALUES (:app_id, :name, :created_at)',
                ['app_id' => $appId, 'name' => $name, 'created_at' => $now]
            );
        }

        $this->updateStatus($appId, 'online', $now);

        return [
            'id' => $appId,
            'slug' => $plan->slug,
            'name' => $plan->name,
            'status' => 'online',
            'compose_path' => $composePath,
            'variables' => $plan->variables,
            'output' => $this->scrub($result['stdout'], $values),
        ];
    }

    /**
     * As aplicações registradas.
     *
     * @return list<array<string, mixed>>
     */
    public function applications(): array
    {
        return $this->database->fetchAll('SELECT * FROM apps ORDER BY id DESC');
    }

    /**
     * Os nomes das variáveis de uma aplicação.
     *
     * @return list<string>
     */
    public function variablesOf(int $appId): array
    {
        $rows = $this->database->fetchAll(
            'SELECT name FROM app_variables WHERE app_id = ? ORDER BY name',
            [$appId]
        );

        $names = [];

        foreach ($rows as $row) {
            $names[] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * Escreve os arquivos da aplicação.
     *
     * Só o `compose.yaml` e, no preset PHP, o `Caddyfile`. Um `.env` que
     * exista no diretório é removido: o deploy nunca deixa um arquivo de
     * variáveis em disco.
     */
    private function writeFiles(DeployPlan $plan): string
    {
        $directory = $this->appsDir . '/' . $plan->slug;

        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new DeployException('Não foi possível criar o diretório da aplicação: ' . $directory);
        }

        @chmod($directory, 0750);

        $composePath = $directory . '/compose.yaml';

        $this->atomicWrite($composePath, $plan->composeYaml());

        $caddyfile = $plan->caddyfile();

        if ($caddyfile !== null) {
            $this->atomicWrite($directory . '/Caddyfile', $caddyfile);
        }

        // O deploy nunca deixa um .env em disco.
        $envFile = $directory . '/.env';

        if (is_file($envFile) && !@unlink($envFile)) {
            throw new DeployException('Não foi possível remover o arquivo .env antigo: ' . $envFile);
        }

        return $composePath;
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';

        try {
            if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
                throw new DeployException('Não foi possível gravar o arquivo: ' . $path);
            }

            @chmod($temporary, 0640);

            if (!@rename($temporary, $path)) {
                throw new DeployException('Não foi possível gravar o arquivo: ' . $path);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }

        @chmod($path, 0640);
    }

    private function updateStatus(int $appId, string $status, string $now): void
    {
        $this->database->execute(
            'UPDATE apps SET status = :status, updated_at = :updated_at WHERE id = :id',
            ['status' => $status, 'updated_at' => $now, 'id' => $appId]
        );
    }

    /**
     * Troca qualquer valor de variável pelo texto de máscara.
     *
     * A saída do Docker Compose pode repetir o valor em mensagens de erro.
     * Ela nunca é guardada nem devolvida com o segredo à vista.
     *
     * @param array<string, string> $values
     */
    private function scrub(string $text, array $values): string
    {
        foreach ($values as $value) {
            if ($value === '') {
                continue;
            }

            $text = str_replace($value, self::REDACTED, $text);
            $text = str_replace(base64_encode($value), self::REDACTED, $text);
        }

        return $text;
    }
}
