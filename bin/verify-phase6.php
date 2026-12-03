<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$temp = sys_get_temp_dir() . '/vps-panel-phase6-' . bin2hex(random_bytes(6));
$cipher = new \Panel\Security\EnvCipher($temp . '/env.key');
$plaintext = "APP_ENV=production\nAPP_SECRET=phase6";
$encrypted = $cipher->encrypt($plaintext);

if ($cipher->decrypt($encrypted) !== $plaintext) {
    throw new RuntimeException('AES-256-GCM falhou.');
}
if (!str_contains($encrypted, '.')) {
    throw new RuntimeException('Payload AES inválido.');
}

if (PHP_OS_FAMILY !== 'Windows') {
    $mode = substr(sprintf('%o', fileperms($temp . '/env.key') & 0777), -4);
    if ($mode !== '600') {
        throw new RuntimeException('Chave fora do webroot não está 0600.');
    }
}

$compose = new \Panel\Docker\ComposeService($temp . '/apps');
$files = $compose->create('phase6-app', 'node-api', 'phase6.example.com', [
    'APP_SECRET' => 'phase6-secret',
]);

foreach (['compose_file', 'proxy_file'] as $key) {
    if (!is_string($files[$key]) || !is_file($files[$key])) {
        throw new RuntimeException('Arquivo de deploy ausente: ' . $key);
    }
}

$yaml = file_get_contents($files['compose_file']);
if (!str_contains((string) $yaml, 'panel_internal_net')) {
    throw new RuntimeException('Rede interna ausente no Compose.');
}
if (!str_contains((string) $yaml, '${PANEL_DEPLOY_ENV_0:?Required environment variable missing}')
    || str_contains((string) $yaml, 'phase6-secret')
    || is_file(dirname($files['compose_file']) . '/.env')) {
    throw new RuntimeException('Segredo de deploy foi persistido em texto claro.');
}
if (str_contains((string) $yaml, 'ports:')) {
    throw new RuntimeException('Deploy não deve publicar portas diretamente.');
}

$proxy = file_get_contents((string) $files['proxy_file']);
if (!str_contains((string) $proxy, 'reverse_proxy')) {
    throw new RuntimeException('Arquivo de proxy não contém reverse_proxy.');
}

$ingress = (new \Panel\Proxy\PortGuard())->detectIngress();
if (!is_array($ingress) || !array_key_exists('80', $ingress) || !array_key_exists('443', $ingress)) {
    throw new RuntimeException('Detecção de portas de entrada falhou.');
}

@unlink($temp . '/env.key');
@unlink($files['compose_file']);
@unlink((string) $files['proxy_file']);
@rmdir(dirname($files['compose_file']));
@rmdir($temp . '/apps');
@rmdir($temp);

echo "Fase 6: verificação concluída\n";
