<?php
/**
 * SmartTanod — Get Single Incident JSON API
 * Returns the full incident record for the preview modal.
 * This ensures the preview shows exactly the same data as the exported PDF/DOCX.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: private, max-age=30');

$incId = intval($_GET['id'] ?? 0);
if (!$incId) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing incident ID.']);
    exit;
}

// Fetch with all joins (same query as export_incident.php)
$stmt = $pdo->prepare(
    "SELECT i.*, z.name as zone_name, z.direction as zone_direction,
            t.name as tanod_name, b.name as barangay_name, b.id as barangay_id
     FROM incidents i
     LEFT JOIN zones z ON i.zone_id = z.id
     LEFT JOIN tanods t ON i.assigned_tanod_id = t.id
     LEFT JOIN barangays b ON z.barangay_id = b.id
     WHERE i.id = ?"
);
$stmt->execute([$incId]);
$incident = $stmt->fetch();

if (!$incident) {
    http_response_code(404);
    echo json_encode(['error' => 'Incident not found.']);
    exit;
}

// ── Data Privacy: Decrypt fields for display ──
$incident = decryptIncidentFields($incident);

// Barangay scope check for non-super-admin
if (!isSuperAdmin()) {
    $userBrgy = $_SESSION['barangay_id'] ?? 0;
    if ($userBrgy && $incident['barangay_id'] != $userBrgy) {
        http_response_code(403);
        echo json_encode(['error' => 'Access denied.']);
        exit;
    }
}

// Barangay info + logo URL + captain name
$brgyName = $incident['barangay_name'] ?? 'Municipality of Candelaria';
$brgyLogoUrl = '';
$captainName = '';

if ($incident['barangay_id']) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path, captain_name FROM barangays WHERE id = ?");
    $brgyStmt->execute([$incident['barangay_id']]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $brgyName = $brgyInfo['name'];
        // Use snapshot if available (data integrity), fallback to live setting
        $captainName = !empty($incident['captain_name_snapshot']) ? $incident['captain_name_snapshot'] : ($brgyInfo['captain_name'] ?? '');
        if ($brgyInfo['logo_path'] && file_exists(LOGO_DIR . $brgyInfo['logo_path'])) {
            $brgyLogoUrl = APP_URL . '/uploads/logos/' . $brgyInfo['logo_path'];
        }
    }
}

// Format incident_date and incident_time for display
$incidentDateFormatted = '';
if (!empty($incident['incident_date'])) {
    $incidentDateFormatted = date('F j, Y', strtotime($incident['incident_date']));
}
$incidentTimeFormatted = '';
if (!empty($incident['incident_time'])) {
    $incidentTimeFormatted = date('g:i A', strtotime($incident['incident_time']));
}

echo json_encode([
    'id'                => $incident['id'],
    'incident_id'       => $incident['incident_id'] ?? '',
    'title'             => $incident['title'] ?? '',
    'category'          => $incident['category'] ?? '',
    'priority'          => $incident['priority'] ?? '',
    'status'            => $incident['status'] ?? '',
    'incident_date'     => $incidentDateFormatted,
    'incident_time'     => $incidentTimeFormatted,
    'zone_name'         => $incident['zone_name'] ?? '',
    'street'            => $incident['street'] ?? '',
    'barangay_name'     => $brgyName,
    'barangay_logo_url' => $brgyLogoUrl,
    'captain_name'      => $captainName,
    'description'       => $incident['description'] ?? '',
    'report_type'       => $incident['report_type'] ?? 'incident',
    'complainant_name'  => $incident['complainant_name'] ?? '',
    'respondent_name'   => $incident['respondent_name'] ?? '',
]);
