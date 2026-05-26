<?php
/**
 * SmartTanod - Barangay Data API
 * Returns boundary, zones (with risk scoring), and tanods for a given barangay.
 * Used by Super Admin incident create/edit pages.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

header('Content-Type: application/json');

$barangayId = intval($_GET['barangay_id'] ?? 0);
if (!$barangayId) {
    echo json_encode(['error' => 'Missing barangay_id']);
    exit;
}

// Get boundary
$stmt = $pdo->prepare("SELECT boundary_geojson FROM barangays WHERE id = ?");
$stmt->execute([$barangayId]);
$brgyRow = $stmt->fetch();
$boundaryGeoJson = ($brgyRow && !empty($brgyRow['boundary_geojson']))
    ? json_decode($brgyRow['boundary_geojson'], true)
    : null;

// Auto-compute zones if missing
$stmt = $pdo->prepare("SELECT COUNT(*) FROM zones WHERE barangay_id = ?");
$stmt->execute([$barangayId]);
$zoneCount = (int)$stmt->fetchColumn();
if ($zoneCount !== 4 && $boundaryGeoJson) {
    require_once __DIR__ . '/compute_zones.php';
    computeZonesForBarangay($pdo, $barangayId);
}

// Get zones with risk data
$hmMonth = intval($_GET['month'] ?? date('n'));
$hmYear  = intval($_GET['year'] ?? date('Y'));
if ($hmMonth < 1 || $hmMonth > 12) $hmMonth = (int)date('n');
if ($hmYear < 2020 || $hmYear > 2099) $hmYear = (int)date('Y');

$stmt = $pdo->prepare(
    "SELECT z.*,
        (SELECT COUNT(*) FROM incidents i WHERE i.zone_id = z.id
         AND MONTH(i.created_at) = ?
         AND YEAR(i.created_at) = ?) AS incident_count
     FROM zones z WHERE z.barangay_id = ? ORDER BY z.name"
);
$stmt->execute([$hmMonth, $hmYear, $barangayId]);
$zones = $stmt->fetchAll();

// Apply weighted scoring + SMA trend
require_once __DIR__ . '/algorithms.php';
$isCurrentMonth = ($hmMonth == date('n') && $hmYear == date('Y'));

foreach ($zones as &$zd) {
    $monthStart = sprintf('%04d-%02d-01', $hmYear, $hmMonth);
    $monthEnd   = date('Y-m-t', mktime(0, 0, 0, $hmMonth, 1, $hmYear));
    $riskData   = weightedRiskScore($pdo, $zd['id'], $monthStart, $monthEnd);

    $zd['weighted_score'] = $riskData['score'];
    $zd['effective_risk'] = classifyRiskLevel($riskData['score']);

    $smaData = simpleMovingAverage($pdo, $zd['id'], $hmMonth, $hmYear);
    $zd['risk_trend']  = $smaData['trend'];
    $zd['trend_arrow'] = trendArrow($smaData['trend']);

    if ($isCurrentMonth) {
        $pdo->prepare("UPDATE zones SET risk_level = ?, weighted_score = ?, risk_trend = ? WHERE id = ?")
            ->execute([$zd['effective_risk'], $zd['weighted_score'], $zd['risk_trend'], $zd['id']]);
    }
}
unset($zd);

// Get active tanods
$stmt = $pdo->prepare("SELECT id, name FROM tanods WHERE status = 'Active' AND barangay_id = ? ORDER BY name");
$stmt->execute([$barangayId]);
$tanods = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Prepare zone output (only needed fields)
$zonesOut = [];
foreach ($zones as $z) {
    $zonesOut[] = [
        'id'              => $z['id'],
        'name'            => $z['name'],
        'geojson'         => $z['geojson'],
        'effective_risk'  => $z['effective_risk'] ?? 'low',
        'weighted_score'  => $z['weighted_score'] ?? 0,
        'risk_trend'      => $z['risk_trend'] ?? 'stable',
        'trend_arrow'     => $z['trend_arrow'] ?? '→',
        'incident_count'  => $z['incident_count'] ?? 0,
    ];
}

echo json_encode([
    'boundary_geojson' => $boundaryGeoJson,
    'zones'            => $zonesOut,
    'tanods'           => $tanods,
]);
