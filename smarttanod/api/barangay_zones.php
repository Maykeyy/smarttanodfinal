<?php
/**
 * SmartTanod - Barangay Zones API
 * Returns zone-level data for a specific barangay with risk scoring.
 * Used by Super Admin dashboard for barangay click → zone drilldown.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

header('Content-Type: application/json');

$barangayId = intval($_GET['barangay_id'] ?? 0);
$hmMonth = intval($_GET['month'] ?? date('n'));
$hmYear = intval($_GET['year'] ?? date('Y'));

if (!$barangayId) {
    echo json_encode(['error' => 'Missing barangay_id']);
    exit;
}

if ($hmMonth < 1 || $hmMonth > 12)
    $hmMonth = (int) date('n');
if ($hmYear < 2020 || $hmYear > 2099)
    $hmYear = (int) date('Y');

// Get boundary
$stmt = $pdo->prepare("SELECT name, boundary_geojson FROM barangays WHERE id = ?");
$stmt->execute([$barangayId]);
$brgyRow = $stmt->fetch();

if (!$brgyRow) {
    echo json_encode(['error' => 'Barangay not found']);
    exit;
}

$boundaryGeoJson = (!empty($brgyRow['boundary_geojson']))
    ? json_decode($brgyRow['boundary_geojson'], true)
    : null;

// Auto-compute zones if missing
$stmt = $pdo->prepare("SELECT COUNT(*) FROM zones WHERE barangay_id = ?");
$stmt->execute([$barangayId]);
$zoneCount = (int) $stmt->fetchColumn();
if ($zoneCount !== 4 && $boundaryGeoJson) {
    require_once __DIR__ . '/compute_zones.php';
    computeZonesForBarangay($pdo, $barangayId);
}

// Get zones with incident counts
$stmt = $pdo->prepare(
    "SELECT z.*,
        (SELECT COUNT(*) FROM incidents i WHERE i.zone_id = z.id
         AND MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = ?
         AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = ?) AS incident_count
     FROM zones z WHERE z.barangay_id = ? ORDER BY z.name"
);
$stmt->execute([$hmMonth, $hmYear, $barangayId]);
$zones = $stmt->fetchAll();

// Apply weighted scoring + SMA trend
require_once __DIR__ . '/algorithms.php';
$isCurrentMonth = ($hmMonth == date('n') && $hmYear == date('Y'));

foreach ($zones as &$zd) {
    $monthStart = sprintf('%04d-%02d-01', $hmYear, $hmMonth);
    $monthEnd = date('Y-m-t', mktime(0, 0, 0, $hmMonth, 1, $hmYear));
    $riskData = weightedRiskScore($pdo, $zd['id'], $monthStart, $monthEnd);

    $zd['weighted_score'] = $riskData['score'];
    $zd['effective_risk'] = classifyRiskLevel($riskData['score']);

    $smaData = simpleMovingAverage($pdo, $zd['id'], $hmMonth, $hmYear);
    $zd['risk_trend'] = $smaData['trend'];
    $zd['trend_arrow'] = trendArrow($smaData['trend']);

    if ($isCurrentMonth) {
        $pdo->prepare("UPDATE zones SET risk_level = ?, weighted_score = ?, risk_trend = ? WHERE id = ?")
            ->execute([$zd['effective_risk'], $zd['weighted_score'], $zd['risk_trend'], $zd['id']]);
    }
}
unset($zd);

// Get incidents for the month
$mapIncStmt = $pdo->prepare(
    "SELECT i.id, i.incident_id, i.latitude, i.longitude, i.priority, i.category, i.status,
            z.name as zone_name
     FROM incidents i
     LEFT JOIN zones z ON i.zone_id = z.id
     WHERE i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)
     AND MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = ?
     AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = ?
     ORDER BY i.created_at DESC"
);
$mapIncStmt->execute([$barangayId, $hmMonth, $hmYear]);
$mapIncidents = $mapIncStmt->fetchAll(PDO::FETCH_ASSOC);

// Prepare zones output
$zonesOut = [];
foreach ($zones as $z) {
    $zonesOut[] = [
        'id' => $z['id'],
        'name' => $z['name'],
        'geojson' => $z['geojson'],
        'effective_risk' => $z['effective_risk'] ?? 'low',
        'weighted_score' => $z['weighted_score'] ?? 0,
        'risk_trend' => $z['risk_trend'] ?? 'stable',
        'trend_arrow' => $z['trend_arrow'] ?? '→',
        'incident_count' => $z['incident_count'] ?? 0,
    ];
}

echo json_encode([
    'barangay_name' => $brgyRow['name'],
    'boundary_geojson' => $boundaryGeoJson,
    'zones' => $zonesOut,
    'incidents' => $mapIncidents,
]);
