<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$database = new \Panel\Database\Database();
$database->migrate();
$audit = new \Panel\Audit\AuditLogger($database);
$app = new \Panel\Console\WebSocketApp($database, $audit, new \Panel\Console\CommandRunner());
$loop = \React\EventLoop\Loop::get();
$loop->addPeriodicTimer(10, static function () use ($app): void {
    $app->expireConnections();
});
$socket = new \React\Socket\SocketServer('127.0.0.1:8081', [], $loop);
$server = new \Ratchet\Server\IoServer(
    new \Ratchet\Http\HttpServer(
        new \Ratchet\WebSocket\WsServer($app)
    ),
    $socket,
    $loop
);
$server->run();
