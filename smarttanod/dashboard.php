<?php
/**
 * SmartTanod - Dashboard
 *
 * Map system flow:
 * 1. On login, the user's barangay_id is stored in session.
 * 2. This page loads the barangay's boundary_geojson automatically.
 * 3. If boundary exists but NO zones are computed yet, zones are
 *    auto-partitioned (3Ã—3 grid clipped to boundary) and scored.
 * 4. Each zone is tagged HIGH / MODERATE / LOW based on incident count.
 * 5. "Full Map" button zooms out to show surrounding area while
 *    keeping the barangay boundary + zones highlighted.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';
requireLogin();

$pageTitle = 'Dashboard';
$barangayId   = $_SESSION['barangay_id'] ?? 0;
$barangayName = $_SESSION['barangay_name'] ?? '';

// Scoping: Barangay Admin and Clerk see only their barangay; Super Admin sees all
$scopeToBarangay = !isSuperAdmin() && $barangayId;

// â”€â”€ Month/Year filter for heatmap â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
$hmMonth = intval($_GET['month'] ?? date('n'));
$hmYear  = intval($_GET['year'] ?? date('Y'));
if ($hmMonth < 1 || $hmMonth > 12) $hmMonth = (int)date('n');
if ($hmYear < 2020 || $hmYear > 2099) $hmYear = (int)date('Y');
$isCurrentMonth = ($hmMonth == date('n') && $hmYear == date('Y'));
$hmMonthName = date('F', mktime(0, 0, 0, $hmMonth, 1, $hmYear));
$hmLabel = $hmMonthName . ' ' . $hmYear;

// â”€â”€ Statistics â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($scopeToBarangay) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)");
    $stmt->execute([$barangayId]);
    $totalIncidents = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status = 'Resolved' AND zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)");
    $stmt->execute([$barangayId]);
    $resolvedIncidents = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, resolved_at)) as avg_hours FROM incidents WHERE status = 'Resolved' AND resolved_at IS NOT NULL AND zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)");
    $stmt->execute([$barangayId]);
    $avgResponse = $stmt->fetch();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM zones WHERE barangay_id = ?");
    $stmt->execute([$barangayId]);
    $totalZones = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(DISTINCT p.zone_id) FROM patrols p JOIN zones z ON p.zone_id = z.id WHERE p.date = CURDATE() AND z.barangay_id = ?");
    $stmt->execute([$barangayId]);
    $coveredZones = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM patrols p JOIN zones z ON p.zone_id = z.id WHERE p.date = CURDATE() AND p.start_time <= CURTIME() AND p.end_time >= CURTIME() AND z.barangay_id = ?");
    $stmt->execute([$barangayId]);
    $activePatrols = $stmt->fetchColumn();
} else {
    // Super Admin: municipality-wide stats
    $totalIncidents    = $pdo->query("SELECT COUNT(*) FROM incidents")->fetchColumn();
    $resolvedIncidents = $pdo->query("SELECT COUNT(*) FROM incidents WHERE status = 'Resolved'")->fetchColumn();
    $avgResponse       = $pdo->query("SELECT AVG(TIMESTAMPDIFF(HOUR, created_at, resolved_at)) as avg_hours FROM incidents WHERE status = 'Resolved' AND resolved_at IS NOT NULL")->fetch();
    $totalZones        = $pdo->query("SELECT COUNT(*) FROM zones")->fetchColumn();
    $coveredZones      = $pdo->query("SELECT COUNT(DISTINCT zone_id) FROM patrols WHERE date = CURDATE()")->fetchColumn();
    $activePatrols     = $pdo->query("SELECT COUNT(*) FROM patrols WHERE date = CURDATE() AND start_time <= CURTIME() AND end_time >= CURTIME()")->fetchColumn();
}

$resolvedRate      = $totalIncidents > 0 ? round(($resolvedIncidents / $totalIncidents) * 100, 1) : 0;
$avgResponseTime   = $avgResponse['avg_hours'] ? round($avgResponse['avg_hours'], 1) . ' hrs' : 'N/A';
$zoneCoverage      = $totalZones > 0 ? round(($coveredZones / $totalZones) * 100, 1) : 0;

// â”€â”€ Recent Incidents (for tables) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($scopeToBarangay) {
    $stmt = $pdo->prepare("SELECT i.*, z.name as zone_name, t.name as tanod_name FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id LEFT JOIN tanods t ON i.assigned_tanod_id = t.id WHERE i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?) ORDER BY i.created_at DESC LIMIT 5");
    $stmt->execute([$barangayId]);
    $recentIncidents = $stmt->fetchAll();
} else {
    $recentIncidents = $pdo->query("SELECT i.*, z.name as zone_name, t.name as tanod_name FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id LEFT JOIN tanods t ON i.assigned_tanod_id = t.id ORDER BY i.created_at DESC LIMIT 5")->fetchAll();
}

// â”€â”€ Map incidents (filtered by selected month/year) â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($scopeToBarangay) {
    $mapIncStmt = $pdo->prepare(
        "SELECT i.*, z.name as zone_name, t.name as tanod_name 
         FROM incidents i 
         LEFT JOIN zones z ON i.zone_id = z.id 
         LEFT JOIN tanods t ON i.assigned_tanod_id = t.id 
         WHERE i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)
         AND MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = ? 
         AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = ?
         ORDER BY i.created_at DESC"
    );
    $mapIncStmt->execute([$barangayId, $hmMonth, $hmYear]);
    $mapIncidents = $mapIncStmt->fetchAll();
} else {
    $mapIncStmt = $pdo->prepare(
        "SELECT i.*, z.name as zone_name, t.name as tanod_name 
         FROM incidents i 
         LEFT JOIN zones z ON i.zone_id = z.id 
         LEFT JOIN tanods t ON i.assigned_tanod_id = t.id 
         WHERE MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = ? 
         AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = ?
         ORDER BY i.created_at DESC"
    );
    $mapIncStmt->execute([$hmMonth, $hmYear]);
    $mapIncidents = $mapIncStmt->fetchAll();
}

// â”€â”€ Today's Patrols â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
if ($scopeToBarangay) {
    $stmt = $pdo->prepare("SELECT p.*, z.name as zone_name, t.name as tanod_name FROM patrols p LEFT JOIN zones z ON p.zone_id = z.id LEFT JOIN tanods t ON p.tanod_id = t.id WHERE p.date = CURDATE() AND z.barangay_id = ? ORDER BY p.start_time ASC LIMIT 5");
    $stmt->execute([$barangayId]);
    $todayPatrols = $stmt->fetchAll();
} else {
    $todayPatrols = $pdo->query("SELECT p.*, z.name as zone_name, t.name as tanod_name FROM patrols p LEFT JOIN zones z ON p.zone_id = z.id LEFT JOIN tanods t ON p.tanod_id = t.id WHERE p.date = CURDATE() ORDER BY p.start_time ASC LIMIT 5")->fetchAll();
}

// â”€â”€ Role-conditional map data â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
$boundaryGeoJson = null;
$zonesData = [];

if ($scopeToBarangay) {
    // BARANGAY VIEW (Clerk + Barangay Admin): load their specific barangay boundary + zones
    $stmt = $pdo->prepare("SELECT boundary_geojson FROM barangays WHERE id = ?");
    $stmt->execute([$barangayId]);
    $brgyRow = $stmt->fetch();
    if ($brgyRow && !empty($brgyRow['boundary_geojson'])) {
        $boundaryGeoJson = $brgyRow['boundary_geojson'];
    }

    // Auto-compute zones from GeoJSON if missing, wrong count, or no boundary
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM zones WHERE barangay_id = ?");
    $stmt->execute([$barangayId]);
    $zoneCount = (int)$stmt->fetchColumn();
    if ($zoneCount !== 4 || !$boundaryGeoJson) {
        require_once __DIR__ . '/api/compute_zones.php';
        computeZonesForBarangay($pdo, $barangayId);
        header("Location: dashboard.php");
        exit;
    }

    $stmt = $pdo->prepare(
        "SELECT z.*,
            (SELECT COUNT(*) FROM incidents i WHERE i.zone_id = z.id 
             AND MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = ? 
             AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = ?) AS incident_count
         FROM zones z WHERE z.barangay_id = ? ORDER BY z.name"
    );
    $stmt->execute([$hmMonth, $hmYear, $barangayId]);
    $zonesData = $stmt->fetchAll();

    // ALGORITHM 1 + 2: Weighted Scoring + SMA Trend for each zone
    require_once __DIR__ . '/api/algorithms.php';

    foreach ($zonesData as &$zd) {
        // Calculate weighted risk score for the selected month
        $monthStart = sprintf('%04d-%02d-01', $hmYear, $hmMonth);
        $monthEnd   = date('Y-m-t', mktime(0, 0, 0, $hmMonth, 1, $hmYear));
        $riskData   = weightedRiskScore($pdo, $zd['id'], $monthStart, $monthEnd);

        $zd['weighted_score']  = $riskData['score'];
        $zd['effective_risk']  = classifyRiskLevel($riskData['score']);

        // SMA trend detection (comparing selected month vs. previous)
        $smaData = simpleMovingAverage($pdo, $zd['id'], $hmMonth, $hmYear);
        $zd['risk_trend']   = $smaData['trend'];
        $zd['trend_arrow']  = trendArrow($smaData['trend']);

        // Only update DB risk level if viewing current month
        if ($isCurrentMonth) {
            $pdo->prepare("UPDATE zones SET risk_level = ?, weighted_score = ?, risk_trend = ? WHERE id = ?")
                ->execute([$zd['effective_risk'], $zd['weighted_score'], $zd['risk_trend'], $zd['id']]);
        }
    }
    unset($zd);
}
// SUPER ADMIN VIEW: full Candelaria map data is fetched client-side via API

// â•â•â• Predictive Analytics Data (Daily Forecasting) â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•
require_once __DIR__ . '/api/algorithms.php';
$dashPredictive = [];
$dashCategoryForecast = ['categories' => [], 'daily_forecasts' => []];
$dashNaiveBayes = ['predictions' => [], 'conditions' => []];
$dashExpSmoothing = ['forecasts' => []];
$dbscanSummary = ['total_clusters' => 0, 'top_hotspot' => 'N/A'];
{
    // Build barangay scope WHERE for predictive queries
    $predBrgyFilter = '';
    if ($scopeToBarangay) {
        $predBrgyFilter = " AND zone_id IN (SELECT id FROM zones WHERE barangay_id = " . intval($barangayId) . ")";
    }

    // Daily forecast engine — wrapped in try/catch for stability
    try {
        $dashPredictive = dailyForecast($pdo, $predBrgyFilter, 30, 7);
    } catch (Throwable $e) { /* graceful fallback — already initialized above */ }

    // â•â•â• Category-Based Incident Forecasting â•â•â•
    // Category-Based Incident Forecasting
    try {
        $dashCategoryForecast = categoryForecast($pdo, $predBrgyFilter, 90, 7);
    } catch (Throwable $e) { /* graceful fallback */ }

    // â•â•â• NaÃ¯ve Bayes â€” Current Conditions Prediction â•â•â•
    // Current Conditions Prediction
    try {
        $currentHour = (int)date('G');
        if ($currentHour >= 0 && $currentHour <= 5) $currentBucket = 0;
        elseif ($currentHour >= 6 && $currentHour <= 11) $currentBucket = 1;
        elseif ($currentHour >= 12 && $currentHour <= 16) $currentBucket = 2;
        else $currentBucket = 3;
        $currentDow = (int)date('w');
        $dashNaiveBayes = naiveBayesPredict($pdo, $predBrgyFilter, $currentBucket, $currentDow, null, 180);
    } catch (Throwable $e) { /* graceful fallback */ }

    // â•â•â• Exponential Smoothing Forecast â•â•â•
    // Trend Smoothing Forecast
    try {
        $dashExpSmoothing = exponentialSmoothingForecast($pdo, $predBrgyFilter, 30, 7, 0.3);
    } catch (Throwable $e) { /* graceful fallback */ }

    // â•â•â• DBSCAN Summary (cluster count for insight cards) â•â•â•
    // Hotspot Summary (cluster count for insight cards)
    try {
        $clSql = "SELECT id, latitude, longitude, category, priority FROM incidents
                  WHERE latitude IS NOT NULL AND longitude IS NOT NULL AND latitude != 0 AND longitude != 0
                  AND report_type = 'incident'
                  AND MONTH(COALESCE(incident_date, DATE(created_at))) = ? AND YEAR(COALESCE(incident_date, DATE(created_at))) = ?
                  {$predBrgyFilter}";
        $clStmt = $pdo->prepare($clSql);
        $clStmt->execute([$hmMonth, $hmYear]);
        $clRows = $clStmt->fetchAll(PDO::FETCH_ASSOC);
        $clPoints = [];
        foreach ($clRows as $cr) {
            $clPoints[] = ['id' => (int)$cr['id'], 'lat' => (float)$cr['latitude'], 'lng' => (float)$cr['longitude'], 'category' => $cr['category'], 'priority' => $cr['priority']];
        }
        if (!empty($clPoints)) {
            $clResult = dbscan($clPoints, 0.002, 3);
            $dbscanSummary['total_clusters'] = count($clResult['clusters']);
            if (!empty($clResult['clusters'])) {
                $dbscanSummary['top_hotspot'] = $clResult['clusters'][0]['dominant_category'] . ' (' . $clResult['clusters'][0]['size'] . ' incidents)';
            }
        }
    } catch (Throwable $e) { /* graceful fallback */ }
}
?>

<?php
require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<!-- â•â•â•â•â•â•â•â•â•â•â• Stats Cards (7 cards: 5 core + 2 predictive) â•â•â•â•â•â•â•â•â•â•â• -->
<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4 mb-4 stats-grid">
    <div class="bg-white rounded-xl p-5 border border-gray-100 shadow-sm stat-card">
        <div class="w-10 h-10 bg-blue-50 rounded-lg flex items-center justify-center mb-3">
            <svg class="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>
        </div>
        <p class="text-2xl font-bold text-dark-900"><?= $totalIncidents ?></p>
        <p class="text-xs text-dark-400 mt-1" data-i18n="dash.total_incidents">Total Incidents</p>
    </div>
    <div class="bg-white rounded-xl p-5 border border-gray-100 shadow-sm stat-card">
        <div class="w-10 h-10 bg-green-50 rounded-lg flex items-center justify-center mb-3">
            <svg class="w-5 h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <p class="text-2xl font-bold text-dark-900"><?= $resolvedRate ?>%</p>
        <p class="text-xs text-dark-400 mt-1" data-i18n="dash.resolved_rate">Resolution Rate</p>
    </div>
    <div class="bg-white rounded-xl p-5 border border-gray-100 shadow-sm stat-card">
        <div class="w-10 h-10 bg-amber-50 rounded-lg flex items-center justify-center mb-3">
            <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <p class="text-2xl font-bold text-dark-900"><?= $avgResponseTime ?></p>
        <p class="text-xs text-dark-400 mt-1" data-i18n="dash.avg_response">Avg Response</p>
    </div>
    <div class="bg-white rounded-xl p-5 border border-gray-100 shadow-sm stat-card">
        <div class="w-10 h-10 bg-purple-50 rounded-lg flex items-center justify-center mb-3">
            <svg class="w-5 h-5 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
        </div>
        <p class="text-2xl font-bold text-dark-900"><?= $zoneCoverage ?>%</p>
        <p class="text-xs text-dark-400 mt-1" data-i18n="dash.zone_coverage">Zone Coverage</p>
    </div>
    <div class="bg-white rounded-xl p-5 border border-gray-100 shadow-sm stat-card">
        <div class="w-10 h-10 bg-indigo-50 rounded-lg flex items-center justify-center mb-3">
            <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
        </div>
        <p class="text-2xl font-bold text-dark-900"><?= $activePatrols ?></p>
        <p class="text-xs text-dark-400 mt-1" data-i18n="dash.active_patrols">Active Patrols</p>
    </div>
</div>

<!-- Quick Actions -->
<div class="flex flex-wrap gap-3 mb-4">
    <a href="<?= APP_URL ?>/incidents/create.php" class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors shadow-sm">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        <span data-i18n="dash.new_incident">New Incident</span>
    </a>
    <a href="<?= APP_URL ?>/patrols/index.php" class="inline-flex items-center gap-2 px-4 py-2 bg-white border border-gray-300 text-dark-700 rounded-lg text-sm font-medium hover:bg-gray-50 transition-colors">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
        <span data-i18n="dash.schedule_patrol">Schedule Patrol</span>
    </a>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-4">
    <!-- Recent Incidents -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="dash.recent_incidents">Recent Incidents</h3>
            <a href="<?= APP_URL ?>/incidents/index.php" class="text-xs text-blue-600 hover:text-blue-700 font-medium" data-i18n="dash.view_all">View All â†’</a>
        </div>
        <div class="overflow-x-auto max-h-[280px] overflow-y-auto">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-white z-10"><tr class="text-left text-xs text-dark-400 uppercase tracking-wider">
                    <th class="px-5 py-3" data-i18n="th.id">ID</th><th class="px-5 py-3" data-i18n="th.category">Category</th>
                    <th class="px-5 py-3" data-i18n="th.status">Status</th><th class="px-5 py-3" data-i18n="th.priority">Priority</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                <?php if (empty($recentIncidents)): ?>
                    <tr><td colspan="4" class="px-5 py-8 text-center text-dark-400">No incidents yet</td></tr>
                <?php else: foreach ($recentIncidents as $inc): ?>
                    <tr class="hover:bg-gray-50 transition-colors cursor-pointer" onclick="window.location.href='<?= APP_URL ?>/incidents/view.php?id=<?= $inc['id'] ?>'">
                        <td class="px-5 py-3 font-mono text-xs text-blue-600"><?= h($inc['incident_id']) ?></td>
                        <td class="px-5 py-3"><?= h($inc['category']) ?></td>
                        <td class="px-5 py-3"><span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?php
                            switch($inc['status']){
                                case 'Pending':     echo 'bg-yellow-50 text-yellow-700'; break;
                                case 'In Progress': echo 'bg-blue-50 text-blue-700'; break;
                                case 'Resolved':    echo 'bg-green-50 text-green-700'; break;
                            } ?>"><?= h($inc['status']) ?></span></td>
                        <td class="px-5 py-3"><span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?php
                            switch($inc['priority']){
                                case 'Low':    echo 'bg-gray-50 text-gray-600'; break;
                                case 'Moderate': echo 'bg-amber-50 text-amber-700'; break;
                                case 'High':   echo 'bg-orange-50 text-orange-700'; break;
                                case 'Urgent': echo 'bg-red-50 text-red-700'; break;
                            } ?>"><?= h($inc['priority']) ?></span></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <!-- Today's Patrols -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="dash.todays_patrols">Today's Patrols</h3>
            <a href="<?= APP_URL ?>/patrols/index.php" class="text-xs text-blue-600 hover:text-blue-700 font-medium" data-i18n="dash.view_all">View All â†’</a>
        </div>
        <div class="overflow-x-auto max-h-[280px] overflow-y-auto">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-white z-10"><tr class="text-left text-xs text-dark-400 uppercase tracking-wider">
                    <th class="px-5 py-3" data-i18n="patrol.tanod">Tanod</th><th class="px-5 py-3" data-i18n="patrol.zone">Zone</th><th class="px-5 py-3" data-i18n="patrol.time_slot">Time</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-50">
                <?php if (empty($todayPatrols)): ?>
                    <tr><td colspan="3" class="px-5 py-8 text-center text-dark-400">No patrols today</td></tr>
                <?php else: foreach ($todayPatrols as $patrol): ?>
                    <tr class="hover:bg-gray-50 transition-colors">
                        <td class="px-5 py-3 font-medium"><?= h($patrol['tanod_name']) ?></td>
                        <td class="px-5 py-3"><?= h($patrol['zone_name']) ?></td>
                        <td class="px-5 py-3 text-xs text-dark-500"><?= date('g:i A', strtotime($patrol['start_time'])) ?> â€“ <?= date('g:i A', strtotime($patrol['end_time'])) ?></td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php $catForecastCategories = $dashCategoryForecast['categories'] ?? []; $catForecastDaily = $dashCategoryForecast['daily_forecasts'] ?? []; $catColors = ['#6366f1', '#f59e0b', '#ef4444', '#10b981', '#8b5cf6']; ?>
<?php if (!$scopeToBarangay): ?>
<!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<!-- ADMIN: FULL CANDELARIA MAP                                     -->
<!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm flex flex-col overflow-hidden h-[500px]">
    <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3 shrink-0">
        <div>
            <h3 class="text-sm font-semibold text-dark-800">Candelaria, Quezon â€” Barangay Boundaries</h3>
            <p class="text-xs text-dark-400 mt-0.5">Incidents for <strong><?= h($hmLabel) ?></strong></p>
        </div>
        <div class="flex items-center gap-3">
            <input type="month" id="hmDatePicker" value="<?= sprintf('%04d-%02d', $hmYear, $hmMonth) ?>"
                onchange="window.location.href='dashboard.php?month=' + parseInt(this.value.split('-')[1]) + '&year=' + this.value.split('-')[0]"
                class="px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
            <div class="relative">
                <input type="text" id="searchInput" placeholder="Search barangay..."
                    class="w-56 pl-9 pr-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all"
                    autocomplete="off">
                <svg class="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/>
                </svg>
            </div>
            <button onclick="toggleTiles()" id="tileToggleBtn"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-gray-700 text-white rounded-lg text-xs font-semibold hover:bg-gray-800 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                </svg>
                <span id="tileToggleText">Satellite</span>
            </button>
            <button onclick="toggleAdminClusters()" id="adminClusterBtn"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-white border border-gray-300 text-dark-700 rounded-lg text-xs font-semibold hover:bg-gray-50 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3" stroke-width="2"/><circle cx="12" cy="5" r="2" stroke-width="2"/><circle cx="19" cy="12" r="2" stroke-width="2"/><circle cx="5" cy="12" r="2" stroke-width="2"/><circle cx="12" cy="19" r="2" stroke-width="2"/></svg>
                <span id="adminClusterText">Incident Hotspots</span>
            </button>
            <button onclick="resetView()"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold hover:bg-blue-700 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                </svg>
                Reset View
            </button>
        </div>
    </div>
    <div class="flex flex-1 relative overflow-hidden">
        <div id="dashboardMap" class="flex-1"></div>
        <div id="legendPanel" class="w-72 bg-white border-l border-gray-100 overflow-y-auto shrink-0 hidden lg:block">
            <div class="px-4 py-3 border-b border-gray-100 sticky top-0 bg-white z-10">
                <h4 class="text-sm font-semibold text-dark-800">Barangay Legend</h4>
                <p class="text-xs text-dark-400 mt-0.5" id="barangayCount">Loading...</p>
            </div>
            <div id="legendList" class="p-2 space-y-0.5"></div>
        </div>
        <button onclick="toggleLegend()" id="legendToggle"
            class="absolute bottom-4 right-4 lg:hidden z-[1000] bg-white shadow-lg border border-gray-200 rounded-xl p-3 hover:bg-gray-50 transition-colors">
            <svg class="w-5 h-5 text-dark-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 10h16M4 14h16M4 18h16"/>
            </svg>
        </button>
    </div>
</div>

<script>
const APP_URL = '<?= APP_URL ?>';
const CENTER  = [13.931, 121.423];
const ZOOM    = 13;
const PALETTE = [
    '#3b82f6','#ef4444','#22c55e','#f59e0b','#8b5cf6',
    '#ec4899','#14b8a6','#f97316','#6366f1','#06b6d4',
    '#84cc16','#e11d48','#0ea5e9','#a855f7','#10b981',
    '#d946ef','#eab308','#2563eb','#dc2626','#059669',
    '#7c3aed','#db2777','#0891b2','#ca8a04','#4f46e5'
];

const map = L.map('dashboardMap', { zoomControl: true }).setView(CENTER, ZOOM);
const streetTile = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: 'Â© OpenStreetMap', maxZoom: 19
}).addTo(map);
const satelliteTile = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    attribution: 'Â© Esri', maxZoom: 19
});
let useSatellite = false;
function toggleTiles() {
    useSatellite = !useSatellite;
    if (useSatellite) { map.removeLayer(streetTile); satelliteTile.addTo(map); document.getElementById('tileToggleText').textContent = 'Street'; }
    else { map.removeLayer(satelliteTile); streetTile.addTo(map); document.getElementById('tileToggleText').textContent = 'Satellite'; }
}

const polygonGroup = L.layerGroup().addTo(map);
const labelGroup   = L.layerGroup().addTo(map);
let allLayers = [], allBounds = null;

fetch(APP_URL + '/api/candelaria_geojson.php')
    .then(r => r.json())
    .then(geojson => {
        if (geojson.error) { console.error(geojson.error); return; }
        const features = geojson.features || [];
        document.getElementById('barangayCount').textContent = features.length + ' barangays';

        features.forEach((feature, i) => {
            const name  = feature.properties.NAME_3 || 'Unknown';
            const color = PALETTE[i % PALETTE.length];
            const layer = L.geoJSON(feature, {
                style: { color, weight: 2.5, fillColor: color, fillOpacity: 0.25, opacity: 0.9 }
            });
            layer.bindTooltip(
                `<div style="font-family:'Inter',sans-serif"><div style="font-weight:700;font-size:13px">${name}</div><div style="font-size:11px;color:#6b7280;margin-top:2px">Barangay â€¢ Candelaria, Quezon</div></div>`,
                { sticky: true, direction: 'top', offset: [0, -10] }
            );
            layer.bindPopup(
                `<div style="font-family:'Inter',sans-serif;min-width:180px;padding:4px 0">` +
                `<div style="font-weight:700;font-size:14px;color:#111827;margin-bottom:6px">${name}</div>` +
                `<div style="font-size:12px;color:#6b7280;line-height:1.6">` +
                `<div><strong>Type:</strong> ${feature.properties.TYPE_3 || 'Barangay'}</div>` +
                `<div><strong>Municipality:</strong> ${feature.properties.NAME_2 || 'Candelaria'}</div>` +
                `<div><strong>Province:</strong> ${feature.properties.NAME_1 || 'Quezon'}</div>` +
                `<div><strong>Region:</strong> ${feature.properties.REGION || 'CALABARZON'}</div>` +
                `</div></div>`, { maxWidth: 260 }
            );
            layer.on('mouseover', () => layer.setStyle({ fillOpacity: 0.50, weight: 4 }));
            layer.on('mouseout',  () => layer.setStyle({ fillOpacity: 0.25, weight: 2.5 }));
            layer.addTo(polygonGroup);

            const center = layer.getBounds().getCenter();
            const labelMarker = L.marker(center, {
                icon: L.divIcon({ className: 'brgy-label-wrap', html: `<div class="brgy-label" style="border-color:${color}">${name}</div>`, iconSize: [100, 20], iconAnchor: [50, 10] }),
                interactive: false
            }).addTo(labelGroup);
            allLayers.push({ name, layer, labelMarker, color });
        });

        if (features.length > 0) {
            allBounds = L.featureGroup(allLayers.map(l => l.layer)).getBounds();
            map.fitBounds(allBounds, { padding: [30, 30] });
        }
        buildLegend();
        map.on('zoomend', updateLabelVisibility);
        updateLabelVisibility();
        plotIncidents();
    })
    .catch(e => console.error('Failed to load barangay data:', e));

function plotIncidents() {
    const mapIncidents = <?= json_encode($mapIncidents) ?>;
    mapIncidents.forEach(inc => {
        if (!inc.latitude || !inc.longitude) return;
        const color = inc.priority === 'Urgent' ? '#ef4444' : (inc.priority === 'High' ? '#f97316' : '#3b82f6');
        L.circleMarker([parseFloat(inc.latitude), parseFloat(inc.longitude)], {
            radius: 7, fillColor: color, color: '#fff', weight: 2, fillOpacity: 0.9
        }).addTo(map).on('click', () => window.location.href = '<?= APP_URL ?>/incidents/view.php?id=' + inc.id);
    });
}

function updateLabelVisibility() {
    if (map.getZoom() >= 13) { if (!map.hasLayer(labelGroup)) map.addLayer(labelGroup); }
    else { if (map.hasLayer(labelGroup)) map.removeLayer(labelGroup); }
}

// Zone drilldown state
const zoneLayerGroup = L.layerGroup();
const zoneLabelGroup = L.layerGroup();
const zoneIncidentGroup = L.layerGroup();
let isDrilldown = false;
let drilldownBarangayName = '';

const RISK = {
    high:     { fill: '#ef4444', border: '#b91c1c', label: 'HIGH' },
    moderate: { fill: '#f59e0b', border: '#b45309', label: 'MODERATE' },
    low:      { fill: '#22c55e', border: '#15803d', label: 'LOW' }
};

function buildLegend() {
    const list = document.getElementById('legendList');
    list.innerHTML = '';
    allLayers.sort((a, b) => a.name.localeCompare(b.name)).forEach(item => {
        const el = document.createElement('button');
        el.className = 'legend-item';
        el.innerHTML = `<span class="legend-swatch" style="background:${item.color}"></span><span class="legend-name">${item.name}</span>`;
        el.onclick = () => drillIntoBarangay(item);
        list.appendChild(el);
    });
}

// Drilldown: fetch zones for a barangay and display Clerk-style view
function drillIntoBarangay(item) {
    // First zoom and highlight
    allLayers.forEach(l => l.layer.setStyle({ fillOpacity: 0.08, weight: 1, opacity: 0.3 }));
    item.layer.setStyle({ fillOpacity: 0.15, weight: 3, opacity: 0.9 });
    map.fitBounds(item.layer.getBounds(), { padding: [60, 60], maxZoom: 16 });

    // Fetch barangay zone data from API
    const hmDate = document.getElementById('hmDatePicker').value;
    const [yr, mo] = hmDate.split('-').map(Number);

    // Find barangay_id from DB â€” we need to look it up
    fetch(APP_URL + '/api/barangays.php?q=' + encodeURIComponent(item.name))
        .then(r => r.json())
        .then(data => {
            const brgy = (data.barangays || []).find(b => b.name === item.name);
            if (!brgy) return;
            return fetch(APP_URL + '/api/barangay_zones.php?barangay_id=' + brgy.id + '&month=' + mo + '&year=' + yr);
        })
        .then(r => { if (r) return r.json(); })
        .then(zData => {
            if (!zData || zData.error) return;
            clearDrilldown();
            isDrilldown = true;
            drilldownBarangayName = item.name;

            // Draw boundary prominently
            if (zData.boundary_geojson) {
                const bLayer = L.geoJSON({ type: 'Feature', geometry: zData.boundary_geojson }, {
                    style: { color: '#2563eb', weight: 3, fillColor: '#2563eb', fillOpacity: 0.03 }
                }).addTo(zoneLayerGroup);
            }

            // Draw zones
            const boundaryFeature = zData.boundary_geojson ? turf.feature(zData.boundary_geojson) : null;
            (zData.zones || []).forEach(zone => {
                if (!zone.geojson) return;
                try {
                    let geo = JSON.parse(zone.geojson);
                    const risk = zone.effective_risk || 'low';
                    const r = RISK[risk] || RISK.low;

                    let renderGeo = geo;
                    if (boundaryFeature) {
                        try {
                            const zoneFeature = turf.feature(geo);
                            let clipped = null;
                            try { clipped = turf.intersect(turf.featureCollection([boundaryFeature, zoneFeature])); }
                            catch(e1) { try { clipped = turf.intersect(boundaryFeature, zoneFeature); } catch(e2) {} }
                            if (clipped && clipped.geometry) renderGeo = clipped.geometry;
                        } catch(e) {}
                    }

                    const layer = L.geoJSON({ type: 'Feature', geometry: renderGeo }, {
                        style: { color: r.border, weight: 2, fillColor: r.fill, fillOpacity: 0.30 }
                    });

                    const trendColor = zone.risk_trend === 'increasing' ? '#ef4444' : (zone.risk_trend === 'decreasing' ? '#22c55e' : '#6b7280');
                    layer.bindTooltip(
                        `<div style="font-family:'Inter',sans-serif;min-width:170px">` +
                        `<div style="font-weight:700;font-size:13px;margin-bottom:4px">${zone.name}</div>` +
                        `<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px">` +
                        `<span style="width:10px;height:10px;border-radius:50%;background:${r.fill};display:inline-block"></span>` +
                        `<span style="font-weight:700;color:${r.border}">${r.label}</span> Risk` +
                        `<span style="font-weight:700;color:${trendColor};font-size:14px;margin-left:4px">${zone.trend_arrow}</span></div>` +
                        `<div style="font-size:11px;color:#6b7280">Weighted Score: <strong>${zone.weighted_score}</strong></div>` +
                        `<div style="font-size:11px;color:#6b7280">Incidents: ${zone.incident_count || 0}</div>` +
                        `<div style="font-size:10px;color:${trendColor};margin-top:2px">Trend: ${zone.risk_trend} ${zone.trend_arrow}</div></div>`,
                        { sticky: true, direction: 'top', offset: [0, -8] }
                    );
                    layer.on('mouseover', () => layer.setStyle({ fillOpacity: 0.50, weight: 3 }));
                    layer.on('mouseout', () => layer.setStyle({ fillOpacity: 0.30, weight: 2 }));
                    layer.addTo(zoneLayerGroup);

                    // Zone label
                    const center = layer.getBounds().getCenter();
                    const riskClass = 'zone-label-' + risk;
                    L.marker(center, {
                        icon: L.divIcon({
                            className: 'zone-label-wrap',
                            html: `<div class="zone-label ${riskClass}">` +
                                  `<div class="zone-label-name">${zone.name}</div>` +
                                  `<div class="zone-label-risk">${r.label} <span style="color:${trendColor}">${zone.trend_arrow}</span></div>` +
                                  `<div class="zone-label-inc">${zone.incident_count || 0} incidents Â· ${zone.weighted_score} pts</div>` +
                                  `</div>`,
                            iconSize: [120, 52], iconAnchor: [60, 26]
                        }),
                        interactive: false
                    }).addTo(zoneLabelGroup);
                } catch(e) { console.warn('Zone render error:', zone.name, e); }
            });

            // Plot incidents
            (zData.incidents || []).forEach(inc => {
                if (!inc.latitude || !inc.longitude) return;
                const color = inc.priority === 'Urgent' ? '#ef4444' : (inc.priority === 'High' ? '#f97316' : '#3b82f6');
                L.circleMarker([parseFloat(inc.latitude), parseFloat(inc.longitude)], {
                    radius: 7, fillColor: color, color: '#fff', weight: 2, fillOpacity: 0.9
                }).addTo(zoneIncidentGroup).on('click', () => window.location.href = APP_URL + '/incidents/view.php?id=' + inc.id);
            });

            zoneLayerGroup.addTo(map);
            zoneLabelGroup.addTo(map);
            zoneIncidentGroup.addTo(map);

            // Update legend panel title
            document.getElementById('barangayCount').innerHTML = `<strong>${item.name}</strong> â€” Zone Drilldown <button onclick="exitDrilldown()" class="ml-2 text-blue-600 hover:text-blue-800 text-xs font-semibold">â† Back to Overview</button>`;
        })
        .catch(e => console.error('Drilldown error:', e));
}

function clearDrilldown() {
    zoneLayerGroup.clearLayers();
    zoneLabelGroup.clearLayers();
    zoneIncidentGroup.clearLayers();
    map.removeLayer(zoneLayerGroup);
    map.removeLayer(zoneLabelGroup);
    map.removeLayer(zoneIncidentGroup);
}

function exitDrilldown() {
    clearDrilldown();
    isDrilldown = false;
    drilldownBarangayName = '';
    resetView();
}

function focusBarangay(item) {
    allLayers.forEach(l => l.layer.setStyle({ fillOpacity: 0.25, weight: 2.5 }));
    item.layer.setStyle({ fillOpacity: 0.55, weight: 4 });
    map.fitBounds(item.layer.getBounds(), { padding: [60, 60], maxZoom: 16 });
    item.layer.openPopup();
}

document.getElementById('searchInput').addEventListener('input', function() {
    const q = this.value.toLowerCase().trim();
    allLayers.forEach(item => {
        const match = !q || item.name.toLowerCase().includes(q);
        item.layer.setStyle({ fillOpacity: match ? 0.25 : 0.05, weight: match ? 2.5 : 1, opacity: match ? 0.9 : 0.2 });
    });
    document.querySelectorAll('.legend-item').forEach(el => {
        const name = el.querySelector('.legend-name').textContent.toLowerCase();
        el.style.opacity = (!q || name.includes(q)) ? '1' : '0.3';
    });
    if (q) { const exact = allLayers.find(l => l.name.toLowerCase() === q); if (exact) focusBarangay(exact); }
});

function resetView() {
    if (isDrilldown) { exitDrilldown(); return; }
    document.getElementById('searchInput').value = '';
    allLayers.forEach(item => item.layer.setStyle({ fillOpacity: 0.25, weight: 2.5, opacity: 0.9 }));
    document.querySelectorAll('.legend-item').forEach(el => el.style.opacity = '1');
    if (allBounds) map.fitBounds(allBounds, { padding: [30, 30] });
    map.closePopup();
    document.getElementById('barangayCount').textContent = allLayers.length + ' barangays';
}

function toggleLegend() { document.getElementById('legendPanel').classList.toggle('hidden'); }
setTimeout(() => map.invalidateSize(), 300);

// â•â•â• DBSCAN Cluster Toggle (Admin Map) â•â•â•
const adminClusterLayer = L.layerGroup();
let adminClusterMode = false;
const RISK_COLORS = { high: '#ef4444', moderate: '#f59e0b', low: '#22c55e' };

function toggleAdminClusters() {
    adminClusterMode = !adminClusterMode;
    const btn = document.getElementById('adminClusterBtn');
    const txt = document.getElementById('adminClusterText');
    if (adminClusterMode) {
        btn.classList.add('bg-indigo-50', 'border-indigo-300', 'text-indigo-700');
        btn.classList.remove('bg-white', 'border-gray-300', 'text-dark-700');
        txt.textContent = 'Standard View';
        loadAdminClusters();
    } else {
        btn.classList.remove('bg-indigo-50', 'border-indigo-300', 'text-indigo-700');
        btn.classList.add('bg-white', 'border-gray-300', 'text-dark-700');
        txt.textContent = 'Incident Hotspots';
        map.removeLayer(adminClusterLayer);
        adminClusterLayer.clearLayers();
    }
}

function loadAdminClusters() {
    const hmDate = document.getElementById('hmDatePicker').value;
    const [yr, mo] = hmDate.split('-').map(Number);
    fetch(APP_URL + '/api/dbscan_clusters.php?month=' + mo + '&year=' + yr)
        .then(r => r.json())
        .then(data => {
            adminClusterLayer.clearLayers();
            (data.clusters || []).forEach(cl => {
                const color = RISK_COLORS[cl.risk] || RISK_COLORS.low;
                const radius = Math.max(18, Math.min(50, cl.size * 8));
                // Pulsing circle at centroid
                L.circleMarker([cl.centroid_lat, cl.centroid_lng], {
                    radius: radius, fillColor: color, color: '#fff', weight: 3, fillOpacity: 0.55, className: 'dbscan-pulse'
                }).bindTooltip(
                    `<div style="font-family:'Inter',sans-serif;min-width:160px">` +
                    `<div style="font-weight:700;font-size:13px;margin-bottom:4px">Hotspot #${cl.id}</div>` +
                    `<div style="font-size:11px;color:#666">ðŸ“Š <b>${cl.size}</b> incidents</div>` +
                    `<div style="font-size:11px;color:#666">ðŸ“‚ ${cl.dominant_category}</div>` +
                    `<div style="font-size:11px;color:#666">âš  Risk: <b style="color:${color}">${cl.risk.toUpperCase()}</b></div>` +
                    `<div style="font-size:11px;color:#666">ðŸ“ ~${cl.radius_m}m radius</div></div>`,
                    { sticky: true, direction: 'top' }
                ).addTo(adminClusterLayer);
                // Count label
                L.marker([cl.centroid_lat, cl.centroid_lng], {
                    icon: L.divIcon({
                        html: `<div style="background:${color};color:#fff;border-radius:50%;width:28px;height:28px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:11px;box-shadow:0 2px 8px rgba(0,0,0,0.3);border:2px solid #fff">${cl.size}</div>`,
                        className: '', iconSize: [28, 28], iconAnchor: [14, 14]
                    }), interactive: false
                }).addTo(adminClusterLayer);
            });
            // Noise points
            (data.noise || []).forEach(n => {
                L.circleMarker([n.lat, n.lng], {
                    radius: 4, fillColor: '#94a3b8', color: '#fff', weight: 1.5, fillOpacity: 0.5
                }).addTo(adminClusterLayer);
            });
            adminClusterLayer.addTo(map);
        })
        .catch(e => console.error('Cluster load error:', e));
}
</script>

<style>
.brgy-label-wrap { background: none !important; border: none !important; }
.brgy-label {
    font-family: 'Inter', sans-serif; font-size: 9px; font-weight: 700;
    color: #1e293b; background: rgba(255,255,255,0.88);
    backdrop-filter: blur(4px); padding: 2px 7px; border-radius: 4px;
    border-left: 3px solid; text-align: center; white-space: nowrap;
    box-shadow: 0 1px 4px rgba(0,0,0,0.12); pointer-events: none;
}
.legend-item {
    display: flex; align-items: center; gap: 10px; width: 100%;
    padding: 8px 12px; border-radius: 8px; text-align: left;
    cursor: pointer; transition: all 0.15s ease; border: none;
    background: none; font-family: 'Inter', sans-serif;
}
.legend-item:hover { background: #f1f5f9; }
.legend-swatch { width: 14px; height: 14px; border-radius: 4px; flex-shrink: 0; box-shadow: 0 1px 3px rgba(0,0,0,0.15); }
.legend-name { font-size: 12px; font-weight: 500; color: #334155; }
.leaflet-popup-content-wrapper { border-radius: 12px !important; box-shadow: 0 8px 30px rgba(0,0,0,0.15) !important; }
.leaflet-popup-content { margin: 12px 16px !important; }
.zone-label-wrap { background:none!important; border:none!important; }
.zone-label {
    display: flex; flex-direction: column; align-items: center;
    padding: 6px 12px; border-radius: 10px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.15);
    backdrop-filter: blur(8px);
    pointer-events: none; font-family: 'Inter', sans-serif; text-align: center;
}
.zone-label-name { font-size: 11px; font-weight: 700; color: #111827; line-height: 1.3; }
.zone-label-risk { font-size: 10px; font-weight: 800; letter-spacing: 0.5px; line-height: 1.3; margin-top: 1px; }
.zone-label-inc  { font-size: 8px; color: #6b7280; line-height: 1.3; margin-top: 1px; }
.zone-label-high     { background: rgba(254,226,226,0.93); border: 1.5px solid #fca5a5; }
.zone-label-high .zone-label-risk { color: #dc2626; }
.zone-label-moderate { background: rgba(255,243,199,0.93); border: 1.5px solid #fcd34d; }
.zone-label-moderate .zone-label-risk { color: #b45309; }
.zone-label-low      { background: rgba(220,252,231,0.93); border: 1.5px solid #86efac; }
.zone-label-low .zone-label-risk { color: #15803d; }
</style>

<?php else: ?>
<!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<!-- USER: BARANGAY-SPECIFIC ZONE MAP                               -->
<!-- â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â•â• -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm">
    <div class="px-5 py-4 border-b border-gray-100 flex flex-wrap items-center justify-between gap-3">
        <div>
            <h3 class="text-sm font-semibold text-dark-800">
                <?= $barangayName ? h($barangayName) . ' â€” ' : '' ?>Zone Overview Map
            </h3>
            <p class="text-xs text-dark-400 mt-0.5">
                <?php if (!$boundaryGeoJson): ?>
                    No boundary set for your barangay.
                <?php else: ?>
                    <?= count($zonesData) ?> zones â€¢ <strong><?= h($hmLabel) ?></strong>
                <?php endif; ?>
            </p>
        </div>
        <div class="flex items-center gap-3">
            <input type="month" value="<?= sprintf('%04d-%02d', $hmYear, $hmMonth) ?>"
                onchange="window.location.href='dashboard.php?month=' + parseInt(this.value.split('-')[1]) + '&year=' + this.value.split('-')[0]"
                class="px-3 py-2 text-sm border border-gray-300 rounded-lg focus:ring-2 focus:ring-blue-500 outline-none">
            <div class="hidden sm:flex items-center gap-3 text-xs">
                <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:#ef4444"></span> High</span>
                <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:#f59e0b"></span> Moderate</span>
                <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:#22c55e"></span> Low</span>
            </div>
            <button onclick="toggleUserTiles()" id="userTileToggleBtn"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-gray-700 text-white rounded-lg text-xs font-semibold hover:bg-gray-800 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span id="userTileToggleText">Satellite</span>
            </button>
            <button onclick="toggleClusterView()" id="clusterToggleBtn"
                class="inline-flex items-center gap-1.5 px-3 py-2 bg-white border border-gray-300 text-dark-700 rounded-lg text-xs font-semibold hover:bg-gray-50 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3" stroke-width="2"/><circle cx="12" cy="5" r="2" stroke-width="2"/><circle cx="19" cy="12" r="2" stroke-width="2"/><circle cx="5" cy="12" r="2" stroke-width="2"/><circle cx="12" cy="19" r="2" stroke-width="2"/></svg>
                <span id="clusterToggleText">Incident Hotspots</span>
            </button>
            <button onclick="toggleFullMap()" id="fullMapBtn"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 bg-blue-600 text-white rounded-lg text-xs font-semibold hover:bg-blue-700 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/></svg>
                <span id="fullMapBtnText">Full Map</span>
            </button>
        </div>
    </div>
    <div id="dashboardMap" class="h-[500px] rounded-b-xl"></div>
</div>

<script>
const APP_URL    = '<?= APP_URL ?>';
const barangayId = <?= $barangayId ?: 0 ?>;

const RISK = {
    high:     { fill: '#ef4444', border: '#b91c1c', label: 'HIGH',     text: '#fff',    bg: 'rgba(254,226,226,0.93)' },
    moderate: { fill: '#f59e0b', border: '#b45309', label: 'MODERATE', text: '#fff',    bg: 'rgba(254,243,199,0.93)' },
    low:      { fill: '#22c55e', border: '#15803d', label: 'LOW',      text: '#fff',    bg: 'rgba(220,252,231,0.93)' }
};

const map = L.map('dashboardMap', { zoomControl: true }).setView([13.931, 121.423], 14);
window.brgyMap = map; // Expose for cluster toggle

const streetTile = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: 'Â© OpenStreetMap', maxZoom: 19
}).addTo(map);
const satelliteTile = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
    attribution: 'Â© Esri', maxZoom: 19
});
let userUseSatellite = false;
function toggleUserTiles() {
    userUseSatellite = !userUseSatellite;
    if (userUseSatellite) { map.removeLayer(streetTile); satelliteTile.addTo(map); document.getElementById('userTileToggleText').textContent = 'Street'; }
    else { map.removeLayer(satelliteTile); streetTile.addTo(map); document.getElementById('userTileToggleText').textContent = 'Satellite'; }
}

const boundaryLayerGroup = L.layerGroup().addTo(map);
const zoneLayerGroup     = L.layerGroup().addTo(map);
const labelLayerGroup    = L.layerGroup().addTo(map);
const zoneLayers = [];

let boundaryGeoJson = <?= $boundaryGeoJson ?: 'null' ?>;
let barangayBounds  = null;

if (boundaryGeoJson) {
    // Draw the barangay boundary as a prominent blue outline
    const boundaryLayer = L.geoJSON({ type: 'Feature', geometry: boundaryGeoJson }, {
        style: { color: '#2563eb', weight: 3, fillColor: '#2563eb', fillOpacity: 0.03, dashArray: null }
    }).addTo(boundaryLayerGroup);
    barangayBounds = boundaryLayer.getBounds();
    map.fitBounds(barangayBounds, { padding: [40, 40] });
}

// Build boundary as a Turf feature for clipping zones
const boundaryFeature = boundaryGeoJson ? turf.feature(boundaryGeoJson) : null;

const zonesData = <?= json_encode($zonesData) ?>;
zonesData.forEach(zone => {
    if (!zone.geojson) return;
    try {
        let geo = JSON.parse(zone.geojson);
        const risk = zone.effective_risk || 'low';
        const r    = RISK[risk] || RISK.low;

        // Clip zone rectangle to the barangay boundary using Turf.js
        let renderGeo = geo;
        if (boundaryFeature) {
            try {
                const zoneFeature = turf.feature(geo);
                let clipped = null;
                // Try Turf v6+ featureCollection API first
                try {
                    clipped = turf.intersect(turf.featureCollection([boundaryFeature, zoneFeature]));
                } catch (e1) {
                    // Fallback: try direct two-argument API (older Turf versions)
                    try { clipped = turf.intersect(boundaryFeature, zoneFeature); } catch (e2) {}
                }
                if (clipped && clipped.geometry) {
                    renderGeo = clipped.geometry;
                }
                // If clipped is null, fall back to raw zone rectangle
            } catch (clipErr) {
                console.warn('Turf clip error for', zone.name, clipErr);
            }
        }

        const layer = L.geoJSON({ type: 'Feature', geometry: renderGeo }, {
            style: { color: r.border, weight: 2, fillColor: r.fill, fillOpacity: 0.30 }
        });

        // Trend arrow from SMA algorithm
        const trendArrow = zone.trend_arrow || 'â†’';
        const trendLabel = zone.risk_trend || 'stable';
        const trendColor = trendLabel === 'increasing' ? '#ef4444' : (trendLabel === 'decreasing' ? '#22c55e' : '#6b7280');
        const wScore = zone.weighted_score || 0;

        layer.bindTooltip(
            `<div style="font-family:'Inter',sans-serif;min-width:170px">` +
            `<div style="font-weight:700;font-size:13px;margin-bottom:4px">${zone.name}</div>` +
            `<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px">` +
            `<span style="width:10px;height:10px;border-radius:50%;background:${r.fill};display:inline-block"></span>` +
            `<span style="font-weight:700;color:${r.border}">${r.label}</span> Risk` +
            `<span style="font-weight:700;color:${trendColor};font-size:14px;margin-left:4px">${trendArrow}</span></div>` +
            `<div style="font-size:11px;color:#6b7280">Weighted Score: <strong>${wScore}</strong></div>` +
            `<div style="font-size:11px;color:#6b7280">Incidents: ${zone.incident_count || 0}</div>` +
            `<div style="font-size:10px;color:${trendColor};margin-top:2px">Trend: ${trendLabel} ${trendArrow}</div></div>`,
            { sticky: true, direction: 'top', offset: [0, -8] }
        );

        layer.on('mouseover', () => layer.setStyle({ fillOpacity: 0.50, weight: 3 }));
        layer.on('mouseout',  () => layer.setStyle({ fillOpacity: 0.30, weight: 2 }));

        // Zone label in center
        const center = layer.getBounds().getCenter();
        L.marker(center, {
            icon: L.divIcon({
                className: 'zone-label-wrap',
                html: `<div class="zone-label zone-label-${risk}">` +
                      `<div class="zone-label-name">${zone.name}</div>` +
                      `<div class="zone-label-risk">${r.label} <span style="color:${trendColor}">${trendArrow}</span></div>` +
                      `<div class="zone-label-inc">${zone.incident_count || 0} incidents Â· ${wScore} pts</div>` +
                      `</div>`,
                iconSize: [120, 52], iconAnchor: [60, 26]
            }),
            interactive: false
        }).addTo(labelLayerGroup);

        layer.addTo(zoneLayerGroup);
        zoneLayers.push(layer);
    } catch (e) { console.warn('Zone render error:', zone.name, e); }
});

if (!boundaryGeoJson && zoneLayers.length) {
    barangayBounds = L.featureGroup(zoneLayers).getBounds();
    map.fitBounds(barangayBounds, { padding: [40, 40] });
}

// Plot incident markers (current month only)
const mapIncidentsUser = <?= json_encode($mapIncidents) ?>;
mapIncidentsUser.forEach(inc => {
    if (!inc.latitude || !inc.longitude) return;
    const color = inc.priority === 'Urgent' ? '#ef4444' : (inc.priority === 'High' ? '#f97316' : '#3b82f6');
    L.circleMarker([parseFloat(inc.latitude), parseFloat(inc.longitude)], {
        radius: 7, fillColor: color, color: '#fff', weight: 2, fillOpacity: 0.9
    }).addTo(map).on('click', () => window.location.href = '<?= APP_URL ?>/incidents/view.php?id=' + inc.id);
});

let isFullMap = false;
function toggleFullMap() {
    isFullMap = !isFullMap;
    const btn = document.getElementById('fullMapBtn'), btnText = document.getElementById('fullMapBtnText');
    if (isFullMap) {
        map.setZoom(Math.max(map.getZoom() - 4, 10), { animate: true });
        boundaryLayerGroup.eachLayer(l => { if (l.setStyle) l.setStyle({ weight: 4, dashArray: '0' }); });
        zoneLayers.forEach(l => l.setStyle({ fillOpacity: 0.45, weight: 3 }));
        btn.classList.replace('bg-blue-600', 'bg-gray-700'); btn.classList.replace('hover:bg-blue-700', 'hover:bg-gray-800');
        btnText.textContent = 'Barangay View';
    } else {
        if (barangayBounds) map.fitBounds(barangayBounds, { padding: [40, 40], animate: true });
        boundaryLayerGroup.eachLayer(l => { if (l.setStyle) l.setStyle({ weight: 3, dashArray: null }); });
        zoneLayers.forEach(l => l.setStyle({ fillOpacity: 0.30, weight: 2 }));
        btn.classList.replace('bg-gray-700', 'bg-blue-600'); btn.classList.replace('hover:bg-gray-800', 'hover:bg-blue-700');
        btnText.textContent = 'Full Map';
    }
}
setTimeout(() => map.invalidateSize(), 300);
</script>

<style>
.zone-label-wrap { background:none!important; border:none!important; }
.zone-label {
    display: flex; flex-direction: column; align-items: center;
    padding: 6px 12px; border-radius: 10px;
    box-shadow: 0 2px 12px rgba(0,0,0,0.15);
    backdrop-filter: blur(8px);
    pointer-events: none; font-family: 'Inter', sans-serif; text-align: center;
}
.zone-label-name { font-size: 11px; font-weight: 700; color: #111827; line-height: 1.3; }
.zone-label-risk { font-size: 10px; font-weight: 800; letter-spacing: 0.5px; line-height: 1.3; margin-top: 1px; }
.zone-label-inc  { font-size: 8px; color: #6b7280; line-height: 1.3; margin-top: 1px; }
.zone-label-high     { background: rgba(254,226,226,0.93); border: 1.5px solid #fca5a5; }
.zone-label-high .zone-label-risk { color: #dc2626; }
.zone-label-moderate { background: rgba(255,243,199,0.93); border: 1.5px solid #fcd34d; }
.zone-label-moderate .zone-label-risk { color: #b45309; }
.zone-label-low      { background: rgba(220,252,231,0.93); border: 1.5px solid #86efac; }
.zone-label-low .zone-label-risk { color: #15803d; }
.leaflet-popup-content-wrapper { border-radius: 12px !important; box-shadow: 0 8px 30px rgba(0,0,0,0.15) !important; }
.leaflet-popup-content { margin: 12px 16px !important; }
</style>
<?php endif; ?>

<!-- â•â•â•â•â•â•â•â•â•â•â• Predictive Analytics (Below Map) â•â•â•â•â•â•â•â•â•â•â• -->
<?php if (!empty($dashPredictive)):
    $predTrend = $dashPredictive['trend'] ?? 'stable';
    $predAvgDaily = $dashPredictive['avg_daily'] ?? 0;
    $predYesterday = $dashPredictive['yesterday'] ?? 0;
    $predTomorrowForecast = $dashPredictive['tomorrow_forecast'] ?? 0;
    $predAccuracyRate = $dashPredictive['accuracy_rate'] ?? 0;
    $predAccurateCount = $dashPredictive['accurate_count'] ?? 0;
    $predTotalComparisons = $dashPredictive['total_comparisons'] ?? 0;
    $predHistorical = $dashPredictive['historical'] ?? [];
    $predRetro = $dashPredictive['retro_forecasts'] ?? [];
    $predForecasts = $dashPredictive['forecasts'] ?? [];
    $predPeakHours = $dashPredictive['peak_hours'] ?? [];
?>

<!-- Insights & Forecasting — Unified Tabbed Panel (Below Map) -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm mb-4 overflow-hidden" id="insightsPanel">
    <div class="px-5 py-3 border-b border-gray-100 flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <div class="w-8 h-8 bg-indigo-50 rounded-lg flex items-center justify-center">
                <svg class="w-4 h-4 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            </div>
            <h3 class="text-sm font-semibold text-dark-800">Insights & Forecasting</h3>
        </div>
        <div class="flex items-center gap-1 overflow-x-auto" id="insightsTabs">
            <button class="dash-tab active px-3 py-1.5 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap" onclick="switchInsightTab(this, 'tabOverview')">Overview</button>
            <button class="dash-tab px-3 py-1.5 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap" onclick="switchInsightTab(this, 'tabForecastChart')">Daily Trend</button>
            <?php if (!empty($predRetro)): ?>
            <button class="dash-tab px-3 py-1.5 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap" onclick="switchInsightTab(this, 'tabAccuracy')">Prediction Check</button>
            <?php endif; ?>
            <?php if (!empty($catForecastCategories)): ?>
            <button class="dash-tab px-3 py-1.5 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap" onclick="switchInsightTab(this, 'tabIncidentTypes')">Common Incidents</button>
            <?php endif; ?>
            <button class="dash-tab px-3 py-1.5 text-xs font-semibold rounded-lg transition-colors whitespace-nowrap" onclick="switchInsightTab(this, 'tabBusiestTimes')">Peak Hours</button>
        </div>
    </div>

    <!-- Tab 1: Overview -->
    <div id="tabOverview" class="insights-tab-panel p-5">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
            <div class="bg-gradient-to-br from-cyan-50 to-blue-50 rounded-xl p-4 border border-cyan-100">
                <p class="text-xs text-dark-400 mb-1">Tomorrow's Expected Incidents</p>
                <p class="text-2xl font-bold text-cyan-600"><?= $predTomorrowForecast ?></p>
                <p class="text-[10px] text-dark-400 mt-1">expected reports</p>
            </div>
            <div class="bg-gradient-to-br <?= $predTrend === 'increasing' ? 'from-red-50 to-orange-50 border-red-100' : ($predTrend === 'decreasing' ? 'from-green-50 to-emerald-50 border-green-100' : 'from-gray-50 to-slate-50 border-gray-200') ?> rounded-xl p-4 border">
                <p class="text-xs text-dark-400 mb-1">Are Incidents Going Up or Down?</p>
                <p class="text-xl font-bold <?= $predTrend === 'increasing' ? 'text-red-600' : ($predTrend === 'decreasing' ? 'text-green-600' : 'text-gray-600') ?>">
                    <?= $predTrend === 'increasing' ? '&uarr; Rising' : ($predTrend === 'decreasing' ? '&darr; Falling' : '&rarr; Stable') ?>
                </p>
                <p class="text-[10px] text-dark-400 mt-1">compared to the last 30 days</p>
            </div>
            <div class="bg-gradient-to-br from-indigo-50 to-violet-50 rounded-xl p-4 border border-indigo-100">
                <p class="text-xs text-dark-400 mb-1">Average Per Day</p>
                <p class="text-2xl font-bold text-indigo-600"><?= $predAvgDaily ?></p>
                <p class="text-[10px] text-dark-400 mt-1">reports per day</p>
            </div>
            <div class="bg-gradient-to-br from-emerald-50 to-teal-50 rounded-xl p-4 border border-emerald-100">
                <p class="text-xs text-dark-400 mb-1">How Accurate Are We?</p>
                <p class="text-2xl font-bold text-emerald-600"><?= $predAccuracyRate ?>%</p>
                <p class="text-[10px] text-dark-400 mt-1"><?= $predAccurateCount ?>/<?= $predTotalComparisons ?> days matched</p>
            </div>
        </div>
        <!-- Key Insights -->
        <div class="space-y-2">
            <div class="bg-gradient-to-br from-violet-50 to-indigo-50 rounded-lg p-3 border border-violet-100/80">
                <p class="text-xs text-violet-600 leading-relaxed">
                    &#128202; Incidents are <strong><?= $predTrend === 'increasing' ? 'rising' : ($predTrend === 'decreasing' ? 'declining' : 'steady') ?></strong>. On average, there are about <strong><?= $predAvgDaily ?></strong> reports per day. Tomorrow, expect around <strong><?= $predTomorrowForecast ?></strong> reports. Our predictions matched <strong><?= $predAccurateCount ?></strong> out of <strong><?= $predTotalComparisons ?></strong> days.
                </p>
            </div>
            <?php if ($predTrend === 'increasing'): ?>
            <div class="bg-white rounded-lg p-2 border border-red-100/80">
                <p class="text-xs text-red-600">&#9888; Incidents are increasing. You may want to add more patrols in busy areas.</p>
            </div>
            <?php elseif ($predTrend === 'decreasing'): ?>
            <div class="bg-white rounded-lg p-2 border border-green-100/80">
                <p class="text-xs text-green-600">&#10004; Good news! Incidents are going down. Current efforts are working well.</p>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Tab 2: Forecast Chart -->
    <div id="tabForecastChart" class="insights-tab-panel p-5" style="display:none">
        <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
            <h4 class="text-sm font-semibold text-dark-800">Daily Incident Trend &amp; Next 7 Days</h4>
            <div class="flex items-center gap-3 text-xs">
                <span class="flex items-center gap-1"><span class="w-3 h-0.5 bg-indigo-500 inline-block rounded"></span> Actual</span>
                <span class="flex items-center gap-1"><span class="w-3 h-0.5 bg-red-400 inline-block rounded" style="border-bottom:2px dashed #f87171"></span> Expected</span>
            </div>
        </div>
        <div style="position:relative; height:260px;">
            <canvas id="dashDailyForecastChart"></canvas>
        </div>
    </div>

    <!-- Tab 3: Accuracy -->
    <?php if (!empty($predRetro)): ?>
    <div id="tabAccuracy" class="insights-tab-panel p-5" style="display:none">
        <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
            <h4 class="text-sm font-semibold text-dark-800">How Our Predictions Compared &mdash; Past 7 Days</h4>
            <div class="flex items-center gap-3 text-xs">
                <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 bg-emerald-400 inline-block rounded-full"></span> Met</span>
                <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 bg-red-400 inline-block rounded-full"></span> Exceeded</span>
                <span class="flex items-center gap-1"><span class="w-2.5 h-2.5 bg-amber-400 inline-block rounded-full"></span> Below</span>
            </div>
        </div>
        <div style="position:relative; height:260px;">
            <canvas id="dashAccuracyChart"></canvas>
        </div>
    </div>
    <?php endif; ?>

    <!-- Tab 4: Incident Types (Category Forecast) -->
    <?php if (!empty($catForecastCategories)): ?>
    <div id="tabIncidentTypes" class="insights-tab-panel p-5" style="display:none">
        <h4 class="text-sm font-semibold text-dark-800 mb-1">Most Common Incident Types Expected</h4>
        <p class="text-xs text-dark-400 mb-4">This chart shows which types of incidents are most likely to happen, based on recent patterns.</p>
        <div style="position:relative; height:260px;">
            <canvas id="categoryForecastChart"></canvas>
        </div>
        <!-- Estimated Daily Incidents This Week -->
        <?php if (!empty($dashExpSmoothing['forecasts'])): ?>
        <div class="mt-6 pt-4 border-t border-gray-100">
            <h4 class="text-sm font-semibold text-dark-800 mb-3">Estimated Daily Incidents This Week</h4>
            <div class="grid grid-cols-7 gap-1">
                <?php foreach ($dashExpSmoothing['forecasts'] as $fc): ?>
                <div class="text-center bg-gray-50 rounded-lg py-2">
                    <p class="text-[10px] text-dark-400"><?= substr($fc['day_name'], 0, 3) ?></p>
                    <p class="text-sm font-bold text-dark-800"><?= $fc['predicted'] ?></p>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Tab 5: Busiest Times -->
    <div id="tabBusiestTimes" class="insights-tab-panel p-5" style="display:none">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- Peak Risk Hours -->
            <?php if (!empty($predPeakHours)): ?>
            <div class="bg-gradient-to-br from-amber-50 to-orange-50 rounded-xl border border-amber-100 p-4">
                <h4 class="text-sm font-semibold text-dark-800 mb-3 flex items-center gap-2">
                    <svg class="w-4 h-4 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    When Incidents Happen Most
                </h4>
                <div class="space-y-2.5">
                    <?php foreach ($predPeakHours as $i => $ph):
                        $barWidth = $predPeakHours[0]['score'] > 0 ? round(($ph['score'] / $predPeakHours[0]['score']) * 100) : 0;
                        $barColor = $i === 0 ? 'bg-red-400' : ($i === 1 ? 'bg-amber-400' : 'bg-emerald-400');
                    ?>
                    <div>
                        <div class="flex items-center justify-between text-xs mb-1">
                            <span class="font-medium text-dark-700"><?= htmlspecialchars($ph['label']) ?></span>
                            <span class="text-dark-400"><?= $ph['count'] ?> incidents</span>
                        </div>
                        <div class="w-full h-2 bg-gray-200 rounded-full overflow-hidden">
                            <div class="h-full <?= $barColor ?> rounded-full transition-all duration-500" style="width:<?= $barWidth ?>%"></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- What's Likely Now (Current Prediction) -->
            <div class="bg-gradient-to-br from-indigo-50 to-violet-50 rounded-xl border border-indigo-100 p-4">
                <h4 class="text-sm font-semibold text-dark-800 mb-3 flex items-center gap-2">
                    <svg class="w-4 h-4 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    Most Likely Incidents Right Now
                </h4>
                <?php if (!empty($dashNaiveBayes['predictions'])): ?>
                <div class="flex items-center gap-2 mb-3">
                    <span class="text-xs text-dark-400">Current:</span>
                    <span class="text-xs font-medium text-dark-700 bg-white/70 px-2 py-0.5 rounded"><?= h($dashNaiveBayes['conditions']['day_label'] ?? '') ?></span>
                    <span class="text-xs font-medium text-dark-700 bg-white/70 px-2 py-0.5 rounded"><?= h($dashNaiveBayes['conditions']['hour_bucket_label'] ?? '') ?></span>
                </div>
                <div class="space-y-2.5">
                    <?php foreach ($dashNaiveBayes['predictions'] as $i => $pred): ?>
                    <div class="flex items-center gap-3">
                        <span class="w-5 text-right text-xs font-bold <?= $i === 0 ? 'text-indigo-600' : 'text-dark-400' ?>">#<?= $i + 1 ?></span>
                        <div class="flex-1">
                            <div class="flex items-center justify-between mb-1">
                                <span class="text-xs font-medium text-dark-700"><?= h($pred['category']) ?></span>
                                <span class="text-xs font-bold <?= $i === 0 ? 'text-indigo-600' : 'text-dark-500' ?>"><?= $pred['probability'] ?>%</span>
                            </div>
                            <div class="h-1.5 bg-white/50 rounded-full overflow-hidden">
                                <div class="h-full rounded-full transition-all duration-500 <?= $i === 0 ? 'bg-indigo-500' : 'bg-gray-300' ?>" style="width: <?= $pred['probability'] ?>%"></div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <p class="text-xs text-dark-400 text-center py-6">Not enough data for prediction</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Collapsible: 7-Day Forecast Comparison Table -->
<?php if (!empty($catForecastDaily)): ?>
<details class="mb-4 bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden dash-details">
    <summary class="px-5 py-4 cursor-pointer flex items-center justify-between text-sm font-semibold text-dark-800 hover:bg-gray-50 transition-colors select-none">
        <span class="flex items-center gap-2">
            <svg class="w-4 h-4 text-amber-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
            This Week's Incident Forecast
        </span>
        <svg class="w-4 h-4 text-dark-400 dash-chevron transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
    </summary>
    <div class="overflow-x-auto border-t border-gray-100">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                <th class="px-5 py-3">Day</th><th class="px-5 py-3">Date</th>
                <th class="px-5 py-3">Expected Type</th><th class="px-5 py-3">Est. Count</th>
                <th class="px-5 py-3">Peak Time</th><th class="px-5 py-3">Confidence</th>
            </tr></thead>
            <tbody class="divide-y divide-gray-50">
            <?php foreach ($catForecastDaily as $df): ?>
                <tr class="hover:bg-gray-50 transition-colors">
                    <td class="px-5 py-3 font-medium text-dark-700"><?= h($df['day_name']) ?></td>
                    <td class="px-5 py-3 text-dark-500"><?= date('M j', strtotime($df['date'])) ?></td>
                    <td class="px-5 py-3"><span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700"><?= h($df['predicted_category']) ?></span></td>
                    <td class="px-5 py-3 font-semibold text-dark-800"><?= $df['estimated_count'] ?></td>
                    <td class="px-5 py-3 text-xs text-dark-500"><?= h($df['peak_time']) ?></td>
                    <td class="px-5 py-3">
                        <?php $conf = $df['confidence']; $confColor = $conf >= 70 ? 'bg-green-500' : ($conf >= 40 ? 'bg-amber-500' : 'bg-red-400'); ?>
                        <div class="flex items-center gap-2">
                            <div class="flex-1 bg-gray-200 rounded-full h-1.5 max-w-[80px]">
                                <div class="<?= $confColor ?> h-1.5 rounded-full" style="width: <?= min(100, $conf) ?>%"></div>
                            </div>
                            <span class="text-xs text-dark-500"><?= $conf ?>%</span>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</details>
<?php endif; ?>

<!-- Collapsible: Forecast Comparison Table (Predicted vs Actual) -->
<?php if (!empty($predRetro) || !empty($predForecasts)): ?>
<details class="mb-4 bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden dash-details">
    <summary class="px-5 py-4 cursor-pointer flex items-center justify-between text-sm font-semibold text-dark-800 hover:bg-gray-50 transition-colors select-none">
        <span class="flex items-center gap-2">
            <svg class="w-4 h-4 text-violet-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
            How Our Predictions Compared â€” <?= $predAccurateCount ?>/<?= $predTotalComparisons ?> Exact matches
        </span>
        <svg class="w-4 h-4 text-dark-400 dash-chevron transition-transform" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
    </summary>
    <div class="overflow-x-auto border-t border-gray-100">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                <th class="px-5 py-3">Date</th><th class="px-5 py-3">Forecasted</th>
                <th class="px-5 py-3">Actual</th><th class="px-5 py-3">Comparison</th>
            </tr></thead>
            <tbody class="divide-y divide-gray-50">
                <?php
                $allComparisons = array_merge(array_reverse($predRetro), $predForecasts);
                foreach ($allComparisons as $cmp):
                    $dateFormatted = date('M d, D', strtotime($cmp['date']));
                    $isFuture = $cmp['actual'] === null;
                    $compClass = ''; $compIcon = '';
                    if ($cmp['comparison'] === 'Met') { $compClass = 'bg-emerald-50 text-emerald-700 border-emerald-200'; $compIcon = 'âœ“'; }
                    elseif ($cmp['comparison'] === 'Exceeded') { $compClass = 'bg-red-50 text-red-700 border-red-200'; $compIcon = 'â¬†'; }
                    elseif ($cmp['comparison'] === 'Below Forecast') { $compClass = 'bg-amber-50 text-amber-700 border-amber-200'; $compIcon = 'â¬‡'; }
                    else { $compClass = 'bg-gray-50 text-gray-500 border-gray-200'; $compIcon = 'â³'; }
                ?>
                <tr class="hover:bg-gray-50 transition-colors <?= $isFuture ? 'opacity-75' : '' ?>">
                    <td class="px-5 py-2.5 font-medium text-dark-700"><?= $dateFormatted ?><?php if ($isFuture): ?><span class="text-[9px] text-violet-500 ml-1">FORECAST</span><?php endif; ?></td>
                    <td class="px-5 py-2.5 text-dark-500"><?= $cmp['predicted'] ?></td>
                    <td class="px-5 py-2.5 font-medium text-dark-800"><?= $isFuture ? 'â€”' : $cmp['actual'] ?></td>
                    <td class="px-5 py-2.5"><span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold <?= $compClass ?> border"><?= $compIcon ?> <?= $cmp['comparison'] ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</details>
<?php endif; ?>

<!-- Insights Tab System + Lazy Chart Loading -->
<script>
const _chartInitialized = {};
function switchInsightTab(btn, panelId) {
    const panel = document.getElementById('insightsPanel');
    if (!panel) return;
    panel.querySelectorAll('.dash-tab').forEach(t => { t.classList.remove('active'); t.style.background = ''; t.style.color = ''; });
    btn.classList.add('active'); btn.style.background = '#eef2ff'; btn.style.color = '#4f46e5';
    panel.querySelectorAll('.insights-tab-panel').forEach(p => p.style.display = 'none');
    const target = document.getElementById(panelId);
    if (target) target.style.display = 'block';
    // Lazy-load charts only when their tab is first activated
    if (!_chartInitialized[panelId]) {
        _chartInitialized[panelId] = true;
        if (panelId === 'tabForecastChart' && typeof _initForecastChart === 'function') _initForecastChart();
        if (panelId === 'tabAccuracy' && typeof _initAccuracyChart === 'function') _initAccuracyChart();
        if (panelId === 'tabIncidentTypes' && typeof _initCategoryChart === 'function') _initCategoryChart();
    }
    // Trigger chart resize for proper rendering
    if (['tabForecastChart', 'tabAccuracy', 'tabIncidentTypes'].includes(panelId)) {
        setTimeout(() => { window.dispatchEvent(new Event('resize')); }, 50);
    }
}
// Initialize active tab styling
document.querySelectorAll('#insightsPanel .dash-tab.active').forEach(btn => { btn.style.background = '#eef2ff'; btn.style.color = '#4f46e5'; });
</script>
<style>
.dash-tab { color: #94a3b8; cursor: pointer; }
.dash-tab:hover { color: #64748b; background: #f8fafc; }
.dash-tab.active { background: #eef2ff; color: #4f46e5; }
.dash-details[open] .dash-chevron { transform: rotate(180deg); }
</style>


<script>
// Daily Forecast Chart — lazy loaded on tab activation
function _initForecastChart() {
    const historical = <?= json_encode(array_slice($predHistorical, -14)) ?>;
    const forecasts = <?= json_encode($predForecasts) ?>;

    // Build labels and datasets
    const histDates = historical.map(h => h.date);
    const foreDates = forecasts.map(f => f.date);
    const allDates = [...histDates, ...foreDates];

    // Format dates as "Apr 15"
    const allLabels = allDates.map(d => {
        const dt = new Date(d + 'T00:00:00');
        return dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    });

    // Historical counts
    const histCounts = historical.map(h => h.count);
    const historicalDataset = [...histCounts, ...foreDates.map(() => null)];

    // SMA line
    const smaDataset = [...historical.map(h => h.sma), ...foreDates.map(() => null)];

    // Forecast line (connect from last historical point)
    const forecastDataset = [...histDates.map(() => null)];
    forecastDataset[forecastDataset.length - 1] = histCounts[histCounts.length - 1]; // bridge point
    forecasts.forEach(f => forecastDataset.push(f.predicted));

    const ctx = document.getElementById('dashDailyForecastChart').getContext('2d');
    const gradient = ctx.createLinearGradient(0, 0, 0, 280);
    gradient.addColorStop(0, 'rgba(99,102,241,0.18)');
    gradient.addColorStop(1, 'rgba(99,102,241,0.01)');

    new Chart(ctx, {
        type: 'line',
        data: {
            labels: allLabels,
            datasets: [{
                label: 'Actual Incidents',
                data: historicalDataset,
                borderColor: '#6366f1',
                backgroundColor: gradient,
                fill: true,
                tension: 0.3,
                borderWidth: 2.5,
                pointRadius: 4,
                pointHoverRadius: 7,
                pointBackgroundColor: '#6366f1',
                pointBorderColor: '#fff',
                pointBorderWidth: 2,
                spanGaps: false
            }, {
                label: 'Weekly Average',
                data: smaDataset,
                borderColor: 'rgba(139,92,246,0.45)',
                borderWidth: 2,
                borderDash: [3, 3],
                pointRadius: 0,
                pointHoverRadius: 4,
                fill: false,
                tension: 0.4,
                spanGaps: true
            }, {
                label: 'Forecast',
                data: forecastDataset,
                borderColor: '#f87171',
                borderDash: [6, 4],
                borderWidth: 2.5,
                pointRadius: 5,
                pointHoverRadius: 8,
                pointBackgroundColor: '#fff',
                pointBorderColor: '#f87171',
                pointBorderWidth: 2.5,
                fill: false,
                tension: 0.3,
                spanGaps: false
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000 },
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(15,23,42,0.92)',
                    cornerRadius: 8,
                    padding: 12,
                    titleFont: { size: 12, weight: '600' },
                    bodyFont: { size: 11 },
                    callbacks: {
                        label: function(ctx) {
                            const labels = ['Actual', 'Weekly Avg', 'Forecast'];
                            const prefix = labels[ctx.datasetIndex] || '';
                            if (ctx.parsed.y === null) return '';
                            return ` ${prefix}: ${ctx.parsed.y} incidents`;
                        }
                    }
                }
            },
            scales: {
                y: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)', borderDash: [4,4] }, border: { display: false } },
                x: { ticks: { font: { size: 9 }, color: '#94a3b8', maxRotation: 45 }, grid: { display: false }, border: { display: false } }
            }
        }
    });
};
</script>

<?php if (!empty($predRetro)): ?>
<script>
// Accuracy Chart — lazy loaded on tab activation
function _initAccuracyChart() {
    const retro = <?= json_encode(array_reverse($predRetro)) ?>;
    if (!retro.length) return;

    const labels = retro.map(r => {
        const dt = new Date(r.date + 'T00:00:00');
        return dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    });
    const actualData = retro.map(r => r.actual !== null ? r.actual : null);
    const predictedData = retro.map(r => r.predicted);

    // Color-code points based on comparison
    const pointColors = retro.map(r => {
        if (r.comparison === 'Met') return '#34d399';
        if (r.comparison === 'Exceeded') return '#f87171';
        if (r.comparison === 'Below Forecast') return '#fbbf24';
        return '#94a3b8';
    });
    const pointBorderColors = retro.map(r => {
        if (r.comparison === 'Met') return '#059669';
        if (r.comparison === 'Exceeded') return '#dc2626';
        if (r.comparison === 'Below Forecast') return '#d97706';
        return '#64748b';
    });

    const ctx = document.getElementById('dashAccuracyChart').getContext('2d');

    // Gradient fill for actual line
    const gradientActual = ctx.createLinearGradient(0, 0, 0, 260);
    gradientActual.addColorStop(0, 'rgba(99,102,241,0.15)');
    gradientActual.addColorStop(1, 'rgba(99,102,241,0.01)');

    // Gradient fill for predicted line
    const gradientPredicted = ctx.createLinearGradient(0, 0, 0, 260);
    gradientPredicted.addColorStop(0, 'rgba(139,92,246,0.08)');
    gradientPredicted.addColorStop(1, 'rgba(139,92,246,0.01)');

    new Chart(ctx, {
        type: 'line',
        data: {
            labels: labels,
            datasets: [{
                label: 'Actual Incidents',
                data: actualData,
                borderColor: '#6366f1',
                backgroundColor: gradientActual,
                fill: true,
                tension: 0.35,
                borderWidth: 2.5,
                pointRadius: 7,
                pointHoverRadius: 10,
                pointBackgroundColor: pointColors,
                pointBorderColor: pointBorderColors,
                pointBorderWidth: 2.5,
                spanGaps: false
            }, {
                label: 'Forecasted',
                data: predictedData,
                borderColor: '#a78bfa',
                backgroundColor: gradientPredicted,
                fill: true,
                borderDash: [6, 4],
                borderWidth: 2,
                tension: 0.35,
                pointRadius: 4,
                pointHoverRadius: 7,
                pointBackgroundColor: '#a78bfa',
                pointBorderColor: '#fff',
                pointBorderWidth: 2,
                spanGaps: true
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 1000 },
            interaction: { intersect: false, mode: 'index' },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(15,23,42,0.92)',
                    cornerRadius: 8,
                    padding: 12,
                    titleFont: { size: 12, weight: '600' },
                    bodyFont: { size: 11 },
                    callbacks: {
                        afterBody: function(ctx) {
                            const idx = ctx[0].dataIndex;
                            const comp = retro[idx] ? retro[idx].comparison : '';
                            return comp ? '\n' + comp : '';
                        }
                    }
                }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' },
                    grid: { color: 'rgba(148,163,184,0.12)', borderDash: [4,4] },
                    border: { display: false }
                },
                x: {
                    ticks: { font: { size: 10 }, color: '#94a3b8' },
                    grid: { display: false },
                    border: { display: false }
                }
            }
        }
    });
};
</script>
<?php endif; ?>
<?php endif; ?>



<!-- â•â•â• Category Forecast Chart JS â•â•â• -->
<?php if (!empty($catForecastCategories)): ?>
<script>
// Category Forecast — Horizontal Bar Chart (lazy loaded on tab activation)
function _initCategoryChart() {
    const ctx = document.getElementById('categoryForecastChart');
    if (!ctx) return;
    const catData = <?= json_encode(array_map(fn($c) => ['label' => $c['category'], 'value' => $c['probability']], $catForecastCategories)) ?>;
    const barColors = ['#6366f1', '#f59e0b', '#ef4444', '#10b981', '#8b5cf6', '#ec4899', '#14b8a6'];
    const bgColors = catData.map((_, i) => barColors[i % barColors.length]);
    const bgColorsLight = bgColors.map(c => c + '22');
    new Chart(ctx.getContext('2d'), {
        type: 'bar',
        data: {
            labels: catData.map(d => d.label),
            datasets: [{
                label: 'Likelihood (%)',
                data: catData.map(d => d.value),
                backgroundColor: bgColors,
                borderColor: bgColors,
                borderWidth: 0,
                borderRadius: 6,
                borderSkipped: false,
                barThickness: 28,
                maxBarThickness: 36
            }]
        },
        options: {
            indexAxis: 'y',
            responsive: true,
            maintainAspectRatio: false,
            animation: { duration: 800, easing: 'easeOutQuart' },
            layout: { padding: { right: 20 } },
            plugins: {
                legend: { display: false },
                tooltip: {
                    backgroundColor: 'rgba(15,23,42,0.92)',
                    cornerRadius: 8,
                    padding: 12,
                    titleFont: { size: 12, weight: '600' },
                    bodyFont: { size: 11 },
                    callbacks: {
                        label: function(context) {
                            return ' ' + context.parsed.x + '% likelihood';
                        }
                    }
                }
            },
            scales: {
                x: {
                    beginAtZero: true,
                    max: 100,
                    ticks: { font: { size: 11 }, color: '#94a3b8', callback: v => v + '%' },
                    grid: { color: 'rgba(148,163,184,0.10)', borderDash: [4,4] },
                    border: { display: false }
                },
                y: {
                    ticks: { font: { size: 12, weight: '500' }, color: '#334155', padding: 8 },
                    grid: { display: false },
                    border: { display: false }
                }
            }
        }
    });
};
</script>
<?php endif; ?>


<!-- â•â•â• Map Cluster Toggle (Barangay View) â•â•â• -->
<?php if ($scopeToBarangay && !empty($zonesData)): ?>
<script>
(function() {
    const map = window.brgyMap;
    if (!map) return;
    const APP_URL = '<?= APP_URL ?>';
    const barangayId = <?= $barangayId ?: 0 ?>;
    const clusterLayerGroup = L.layerGroup();
    let clusterMode = false;
    const RISK_COLORS = { high: '#ef4444', moderate: '#f59e0b', low: '#22c55e' };
    const RISK_LABELS = { high: 'High Risk', moderate: 'Moderate Risk', low: 'Low Risk' };

    // Use the toolbar button instead of a floating button
    const toggleBtn = document.getElementById('clusterToggleBtn');
    const toggleText = document.getElementById('clusterToggleText');

    // Cluster legend element
    let legendEl = null;
    function buildClusterLegend(data) {
        if (legendEl) legendEl.remove();
        const counts = { high: 0, moderate: 0, low: 0, noise: (data.noise || []).length };
        (data.clusters || []).forEach(cl => { counts[cl.risk] = (counts[cl.risk] || 0) + cl.size; });
        legendEl = document.createElement('div');
        legendEl.className = 'cluster-legend';
        legendEl.style.cssText = 'position:absolute;bottom:12px;left:12px;z-index:1000;background:rgba(255,255,255,0.95);backdrop-filter:blur(8px);border-radius:10px;padding:10px 14px;box-shadow:0 2px 12px rgba(0,0,0,0.12);font-family:Inter,sans-serif;font-size:11px;border:1px solid #e5e7eb;transition:opacity 0.3s ease;';
        legendEl.innerHTML =
            '<div style="font-weight:700;font-size:11px;margin-bottom:6px;color:#1f2937">Incident Hotspots</div>' +
            (counts.high > 0 ? '<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px"><span style="width:10px;height:10px;border-radius:50%;background:#ef4444;display:inline-block"></span> High Risk <span style="color:#9ca3af;margin-left:auto">' + counts.high + '</span></div>' : '') +
            (counts.moderate > 0 ? '<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px"><span style="width:10px;height:10px;border-radius:50%;background:#f59e0b;display:inline-block"></span> Moderate <span style="color:#9ca3af;margin-left:auto">' + counts.moderate + '</span></div>' : '') +
            (counts.low > 0 ? '<div style="display:flex;align-items:center;gap:6px;margin-bottom:3px"><span style="width:10px;height:10px;border-radius:50%;background:#22c55e;display:inline-block"></span> Low Risk <span style="color:#9ca3af;margin-left:auto">' + counts.low + '</span></div>' : '') +
            (counts.noise > 0 ? '<div style="display:flex;align-items:center;gap:6px"><span style="width:10px;height:10px;border-radius:50%;background:#94a3b8;display:inline-block"></span> Isolated <span style="color:#9ca3af;margin-left:auto">' + counts.noise + '</span></div>' : '');
        const mapContainer = document.getElementById('dashboardMap')?.parentElement;
        if (mapContainer) { mapContainer.style.position = 'relative'; mapContainer.appendChild(legendEl); }
    }

    function loadBrgyDBSCAN() {
        fetch(APP_URL + '/api/dbscan_clusters.php?month=<?= $hmMonth ?>&year=<?= $hmYear ?>&barangay_id=' + barangayId)
            .then(r => r.json())
            .then(data => {
                clusterLayerGroup.clearLayers();
                (data.clusters || []).forEach(cl => {
                    const color = RISK_COLORS[cl.risk] || RISK_COLORS.low;
                    const radius = Math.max(18, Math.min(50, cl.size * 8));
                    L.circleMarker([cl.centroid_lat, cl.centroid_lng], {
                        radius: radius, fillColor: color, color: '#fff', weight: 3, fillOpacity: 0.55, className: 'dbscan-pulse'
                    }).bindTooltip(
                        '<div style="font-family:Inter,sans-serif;min-width:160px">' +
                        '<div style="font-weight:700;font-size:13px;margin-bottom:4px">Hotspot #' + cl.id + '</div>' +
                        '<div style="font-size:11px;color:#666"><b>' + cl.size + '</b> incidents</div>' +
                        '<div style="font-size:11px;color:#666">Most common: ' + cl.dominant_category + '</div>' +
                        '<div style="font-size:11px;color:#666">Risk Level: <b style="color:' + color + '">' + (RISK_LABELS[cl.risk] || 'Low Risk') + '</b></div></div>',
                        { sticky: true, direction: 'top' }
                    ).addTo(clusterLayerGroup);
                    L.marker([cl.centroid_lat, cl.centroid_lng], {
                        icon: L.divIcon({
                            html: '<div style="background:' + color + ';color:#fff;border-radius:50%;width:28px;height:28px;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:11px;box-shadow:0 2px 8px rgba(0,0,0,0.3);border:2px solid #fff">' + cl.size + '</div>',
                            className: '', iconSize: [28, 28], iconAnchor: [14, 14]
                        }), interactive: false
                    }).addTo(clusterLayerGroup);
                });
                (data.noise || []).forEach(n => {
                    L.circleMarker([n.lat, n.lng], { radius: 4, fillColor: '#94a3b8', color: '#fff', weight: 1.5, fillOpacity: 0.5 }).addTo(clusterLayerGroup);
                });
                clusterLayerGroup.addTo(map);
                buildClusterLegend(data);
            }).catch(e => console.error('Cluster load error:', e));
    }

    // Expose as global function for the toolbar button
    window.toggleClusterView = function() {
        clusterMode = !clusterMode;
        if (clusterMode) {
            toggleBtn.classList.add('bg-indigo-50', 'border-indigo-300', 'text-indigo-700');
            toggleBtn.classList.remove('bg-white', 'border-gray-300', 'text-dark-700');
            toggleText.textContent = 'Standard View';
            // Reduce zone opacity but keep boundaries visible
            document.querySelectorAll('.leaflet-interactive').forEach(el => {
                el.style.transition = 'opacity 0.3s ease';
            });
            loadBrgyDBSCAN();
        } else {
            toggleBtn.classList.remove('bg-indigo-50', 'border-indigo-300', 'text-indigo-700');
            toggleBtn.classList.add('bg-white', 'border-gray-300', 'text-dark-700');
            toggleText.textContent = 'Incident Hotspots';
            map.removeLayer(clusterLayerGroup);
            clusterLayerGroup.clearLayers();
            if (legendEl) { legendEl.remove(); legendEl = null; }
        }
    };
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
