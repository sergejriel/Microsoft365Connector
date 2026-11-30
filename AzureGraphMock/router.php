<?php

declare(strict_types=1);

use axenox\Microsoft365Connector\AzureGraphMock\MockServer;

// Only serve loopback requests through PHP's built-in server. Never serve files directly.
if (PHP_SAPI !== 'cli-server'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['SERVER_NAME'] ?? '') !== '127.0.0.1'
    || (int) getenv('PHP_CLI_SERVER_WORKERS') > 1
) {
    http_response_code(404);
    return;
}

require_once __DIR__ . '/MockServer.php';
require_once __DIR__ . '/ODataFilter.php';

if (($_SERVER['HTTP_HOST'] ?? '') !== MockServer::HOST || isset($_SERVER['HTTP_X_FORWARDED_FOR'])) {
    http_response_code(404);
    return;
}

umask(0077);
ini_set('display_errors', '0');
try {
    $server = new MockServer(
        (string) getenv('AZURE_GRAPH_MOCK_DIR'),
        (string) getenv('AZURE_GRAPH_MOCK_CALLBACK'),
        (string) getenv('AZURE_GRAPH_MOCK_SECRET')
    );
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $server->serve($_SERVER['REQUEST_METHOD'], is_string($path) ? $path : '', $_GET, $_POST);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'invalid_request', 'error_description' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('AzureGraphMock: ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"error":"server_error","error_description":"Check the local PHP server log."}';
}
