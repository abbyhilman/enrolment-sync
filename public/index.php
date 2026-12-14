<?php

declare(strict_types=1);

use EnrolmentSync\Config\DatabaseConfig;
use EnrolmentSync\Core\ImportService;
use EnrolmentSync\Database\ConnectionFactory;
use EnrolmentSync\Http\Application;
use EnrolmentSync\Http\PreviewWorkspace;

require_once dirname(__DIR__) . '/vendor/autoload.php';

try {
    $pdo = ConnectionFactory::connect(DatabaseConfig::fromEnvironment());
    $root = getenv('PREVIEW_STORAGE') ?: dirname(__DIR__) . '/storage/previews';
    $ttl = (int) (getenv('PREVIEW_TTL_SECONDS') ?: 7200);
    (new Application(new ImportService($pdo), new PreviewWorkspace($root, $ttl)))->run();
} catch (Throwable) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'status' => 'error', 'db' => 'disconnected',
        'error' => ['code' => 'DB_UNAVAILABLE', 'message' => 'Database connection is unavailable.'],
    ], JSON_THROW_ON_ERROR);
}
