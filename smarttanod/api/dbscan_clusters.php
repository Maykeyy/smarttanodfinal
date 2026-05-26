<?php
/**
 * SmartTanod — DBSCAN Clustering API
 *
 * Returns JSON with DBSCAN-clustered incident hotspots.
 * GET params: month, year, barangay_id (optional)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/algorithms.php';
requireLogin();

header('Content-Type: application/json');

$month = intval($_GET['month'] ?? date('n'));
$year  = intval($_GET['year'] ?? date('Y'));
$barangayId = intval($_GET['barangay_id'] ?? 0);

$scopeToBarangay = !isSuperAdmin() && ($_SESSION['barangay_id'] ?? 0);
if ($scopeToBarangay) {
    $barangayId = (int)$_SESSION['barangay_id'];
}

// Build WHERE clause
$where = "WHERE latitude IS NOT NULL AND longitude IS NOT NULL
          AND latitude != 0 AND longitude != 0
          AND report_type = 'incident'
          AND MONTH(COALESCE(incident_date, DATE(created_at))) = ?
          AND YEAR(COALESCE(incident_date, DATE(created_at))) = ?";
$params = [$month, $year];

if ($barangayId > 0) {
    $where .= " AND zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)";
    $params[] = $barangayId;
}

$sql = "SELECT id, latitude, longitude, category, priority, status,
               COALESCE(incident_date, DATE(created_at)) as incident_date,
               COALESCE(incident_time, TIME(created_at)) as incident_time,
               street, zone_id
        FROM incidents {$where}";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Prepare points for DBSCAN
$points = [];
foreach ($incidents as $inc) {
    $points[] = [
        'id'       => (int)$inc['id'],
        'lat'      => (float)$inc['latitude'],
        'lng'      => (float)$inc['longitude'],
        'category' => $inc['category'],
        'priority' => $inc['priority'],
        'status'   => $inc['status'],
        'date'     => $inc['incident_date'],
        'time'     => $inc['incident_time'],
        'street'   => $inc['street'],
        'zone_id'  => (int)$inc['zone_id'],
    ];
}

// Run DBSCAN (eps=0.002 ≈ 220m, minPts=3)
$result = dbscan($points, 0.002, 3);

// Strip full member details from clusters for lighter JSON (keep summary)
$clustersOut = [];
foreach ($result['clusters'] as $c) {
    $clustersOut[] = [
        'id'                => $c['id'],
        'centroid_lat'      => $c['centroid_lat'],
        'centroid_lng'      => $c['centroid_lng'],
        'radius_deg'        => $c['radius_deg'],
        'radius_m'          => $c['radius_m'],
        'size'              => $c['size'],
        'weighted_score'    => $c['weighted_score'],
        'risk'              => $c['risk'],
        'dominant_category' => $c['dominant_category'],
        'category_counts'   => $c['category_counts'],
        'members'           => array_map(fn($m) => [
            'id' => $m['id'], 'lat' => $m['lat'], 'lng' => $m['lng'],
            'category' => $m['category'], 'priority' => $m['priority']
        ], $c['members']),
    ];
}

echo json_encode([
    'clusters'    => $clustersOut,
    'noise'       => array_map(fn($m) => [
        'id' => $m['id'], 'lat' => $m['lat'], 'lng' => $m['lng'],
        'category' => $m['category'], 'priority' => $m['priority']
    ], $result['noise']),
    'total_points' => count($points),
    'total_clusters' => count($clustersOut),
    'total_noise'    => count($result['noise']),
    'params'         => ['eps' => 0.002, 'minPts' => 3, 'month' => $month, 'year' => $year],
]);
