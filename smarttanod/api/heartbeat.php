<?php
/**
 * SmartTanod - Heartbeat API
 * Simple endpoint to verify server reachability and active session.
 * Used by the JS connectivity monitor.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['status' => 'unauthorized']);
    exit;
}

echo json_encode([
    'status' => 'ok',
    'time'   => date('Y-m-d H:i:s'),
    'user'   => $_SESSION['user_id'] ?? null
]);
