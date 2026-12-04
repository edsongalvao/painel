<?php

declare(strict_types=1);

/**
 * Autoloader do painel.
 *
 * Usa o autoloader do Composer quando o vendor/ existe. Sem ele — em
 * desenvolvimento, em emergências ou antes da primeira instalação — registra
 * um carregador PSR-4 mínimo para o namespace Panel\.
 */

$autoload = dirname(__DIR__) . '/vendor/autoload.php';

if (is_file($autoload)) {
    require_once $autoload;

    return;
}

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Panel\\')) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen('Panel\\')));
    $file = __DIR__ . '/' . $relative . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
