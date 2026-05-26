<?php
/**
 * SmartTanod — Delete Evidence API
 * Handles evidence deletion with role-based access:
 *   - Admin: Direct delete
 *   - Clerk: Request deletion (needs admin approval)
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
$evidenceId = intval($input['evidence_id'] ?? 0);
$action = $input['action'] ?? '';

if (!$evidenceId || !in_array($action, ['delete', 'request_delete'])) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit;
}

// Fetch evidence record
$stmt = $pdo->prepare("SELECT e.*, i.zone_id FROM evidence e JOIN incidents i ON e.incident_id = i.id WHERE e.id = ?");
$stmt->execute([$evidenceId]);
$evidence = $stmt->fetch();

if (!$evidence) {
    http_response_code(404);
    echo json_encode(['error' => 'Evidence not found.']);
    exit;
}

// Barangay scope check
if (!isSuperAdmin()) {
    $userBrgy = $_SESSION['barangay_id'] ?? 0;
    if ($userBrgy && $evidence['zone_id']) {
        $zStmt = $pdo->prepare("SELECT barangay_id FROM zones WHERE id = ?");
        $zStmt->execute([$evidence['zone_id']]);
        $zRow = $zStmt->fetch();
        if ($zRow && $zRow['barangay_id'] != $userBrgy) {
            http_response_code(403);
            echo json_encode(['error' => 'Access denied.']);
            exit;
        }
    }
}

if ($action === 'delete' && isAdminLevel()) {
    // Admin: direct delete
    $filePath = UPLOAD_DIR . $evidence['file_path'];
    if (file_exists($filePath)) {
        @unlink($filePath);
    }
    $pdo->prepare("DELETE FROM evidence WHERE id = ?")->execute([$evidenceId]);
    echo json_encode(['success' => true, 'message' => 'Evidence deleted.']);
} elseif ($action === 'request_delete') {
    // Clerk: create approval request for evidence deletion
    // Get barangay_id from zone
    $brgyId = 0;
    if ($evidence['zone_id']) {
        $zStmt = $pdo->prepare("SELECT barangay_id FROM zones WHERE id = ?");
        $zStmt->execute([$evidence['zone_id']]);
        $zRow = $zStmt->fetch();
        if ($zRow) $brgyId = $zRow['barangay_id'];
    }

    $requestData = json_encode([
        'evidence_id' => $evidenceId,
        'file_path' => $evidence['file_path'],
        'incident_id' => $evidence['incident_id']
    ]);

    $pdo->prepare(
        "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('evidence', ?, 'delete', ?, ?, 'pending', ?)"
    )->execute([$evidenceId, $_SESSION['user_id'] ?? 0, $requestData, $brgyId]);

    echo json_encode(['success' => true, 'message' => 'Deletion request submitted for admin approval.']);
} else {
    http_response_code(403);
    echo json_encode(['error' => 'You do not have permission to delete evidence directly.']);
}
