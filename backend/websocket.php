<?php
/**
 * TPT Transport WebSocket Server
 * Real-time communication server for live tracking
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/src/autoload.php';

use Ratchet\Server\IoServer;
use Ratchet\Http\HttpServer;
use Ratchet\WebSocket\WsServer;
use TPT\Core\WebSocketServer;
use TPT\Core\Logger;

$logger = new Logger();

// WebSocket server configuration
$port = getenv('WEBSOCKET_PORT') ?: 8080;
$host = getenv('WEBSOCKET_HOST') ?: '0.0.0.0';

try {
    $logger->info("Starting WebSocket server on {$host}:{$port}");

    $server = IoServer::factory(
        new HttpServer(
            new WsServer(
                new WebSocketServer()
            )
        ),
        $port,
        $host
    );

    $logger->info('WebSocket server started successfully');
    $server->run();

} catch (Exception $e) {
    $logger->error('Failed to start WebSocket server: ' . $e->getMessage());
    exit(1);
}
?>
