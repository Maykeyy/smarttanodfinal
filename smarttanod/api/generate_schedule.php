<?php
/**
 * SmartTanod — Generate Patrol Schedule (Algorithm Pipeline)
 *
 * Intelligent scheduling pipeline using 6 interconnected algorithms:
 *
 * Phase 1 — DATA ANALYSIS
 *   Algorithm 1: Weighted Scoring       → risk assessment per zone
 *   Algorithm 2: Simple Moving Average  → trend detection (↑↓→)
 *
 * Phase 2 — RESOURCE ALLOCATION
 *   Algorithm 3: Min-Priority Queue     → fair tanod assignment by least workload
 *   Algorithm 4: Constraint Satisfaction → prevent double-booking
 *
 * Phase 3 — PATROL EXECUTION
 *   Algorithm 5: Temporal Risk Analysis → dynamic shift assignment by incident time
 *   Algorithm 6: Greedy Algorithm       → risk-prioritized zone ordering
 *
 * NEVER deletes existing records — only inserts patrols for days without them.
 * Skips past dates. Preserves finalized schedules.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/algorithms.php';
requireLogin();
header('Content-Type: application/json');

// Determine barangay: from GET param (always sent by JS), fallback to session
$barangayId = intval($_GET['barangay_id'] ?? 0);
if (!$barangayId) {
    $barangayId = $_SESSION['barangay_id'] ?? 0;
}

// Security: non-admin users can only generate for their own barangay
if (!isAdminLevel() && $barangayId != ($_SESSION['barangay_id'] ?? 0)) {
    echo json_encode(['error' => 'Access denied.']);
    exit;
}

if (!$barangayId) {
    echo json_encode(['error' => 'No barangay specified.']);
    exit;
}

// Parse analysis range parameters (for incident risk scoring)
$startMonth = intval($_GET['start_month'] ?? 0);
$startYear  = intval($_GET['start_year'] ?? 0);
$endMonth   = intval($_GET['end_month'] ?? 0);
$endYear    = intval($_GET['end_year'] ?? 0);

// Parse target month (the month currently displayed — schedule generated for this month only)
$targetMonth = intval($_GET['target_month'] ?? 0);
$targetYear  = intval($_GET['target_year'] ?? 0);

if (!$startMonth || !$startYear || !$endMonth || !$endYear || !$targetMonth || !$targetYear) {
    echo json_encode(['error' => 'Missing parameters (start_month, start_year, end_month, end_year, target_month, target_year).']);
    exit;
}

// Analysis range (for incident queries — Algorithm 1)
$rangeStart = sprintf('%04d-%02d-01', $startYear, $startMonth);
$rangeEndDate = date('Y-m-t', mktime(0, 0, 0, $endMonth, 1, $endYear));

if ($rangeStart > $rangeEndDate) {
    echo json_encode(['error' => 'Analysis start date must be before or equal to end date.']);
    exit;
}

// Target month boundaries (schedule will only be generated here)
$targetStart = sprintf('%04d-%02d-01', $targetYear, $targetMonth);
$targetEnd   = date('Y-m-t', mktime(0, 0, 0, $targetMonth, 1, $targetYear));
$targetMonthName = date('F Y', mktime(0, 0, 0, $targetMonth, 1, $targetYear));

// ═══════════════════════════════════════════════════════════════
// Fetch zones for this barangay
// ═══════════════════════════════════════════════════════════════
$stmt = $pdo->prepare("SELECT id, name FROM zones WHERE barangay_id = ?");
$stmt->execute([$barangayId]);
$zones = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$zones) {
    echo json_encode(['error' => 'No zones defined for this barangay.']);
    exit;
}

$zoneIds = array_column($zones, 'id');
$zoneIdPlaceholders = implode(',', array_fill(0, count($zoneIds), '?'));

// ═══════════════════════════════════════════════════════════════
// Fetch active tanods
// ═══════════════════════════════════════════════════════════════
$stmt = $pdo->prepare(
    "SELECT DISTINCT t.id, t.name FROM tanods t
     LEFT JOIN zones z ON t.zone_id = z.id
     WHERE t.status = 'Active'
     AND (t.barangay_id = ? OR z.barangay_id = ?)
     ORDER BY t.name"
);
$stmt->execute([$barangayId, $barangayId]);
$tanods = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (!$tanods) {
    echo json_encode(['error' => 'No active Tanods found for this barangay.']);
    exit;
}

// ═══════════════════════════════════════════════════════════════
// PHASE 1: DATA ANALYSIS
// ═══════════════════════════════════════════════════════════════

$zoneRisks = [];
foreach ($zones as &$zone) {
    // ALGORITHM 1: Weighted Scoring — calculate severity-based risk score
    $riskData = weightedRiskScore($pdo, $zone['id'], $rangeStart, $rangeEndDate);
    $zone['weighted_score']  = $riskData['score'];
    $zone['incident_count']  = $riskData['incident_count'];
    $zone['score_breakdown'] = $riskData['breakdown'];

    // Classify risk level from weighted score
    $zone['risk_level'] = classifyRiskLevel($riskData['score']);

    // Map to display labels
    $zone['priority'] = match($zone['risk_level']) {
        'high'     => 'High',
        'moderate' => 'Moderate',
        default    => 'Low',
    };
    $zone['patrol_frequency'] = patrolFrequencyFromRisk($zone['risk_level']);

    // ALGORITHM 2: Simple Moving Average — detect trend direction
    $smaData = simpleMovingAverage($pdo, $zone['id'], $targetMonth, $targetYear);
    $zone['sma']            = $smaData['sma'];
    $zone['current_score']  = $smaData['current_score'];
    $zone['previous_score'] = $smaData['previous_score'];
    $zone['trend']          = $smaData['trend'];
    $zone['trend_arrow']    = trendArrow($smaData['trend']);

    $zoneRisks[] = $zone;
}
unset($zone);

// Sort zones by priority (High first, then Moderate, then Low) — deterministic tie-break by ID
usort($zoneRisks, function($a, $b) {
    return ($a['patrol_frequency'] <=> $b['patrol_frequency']) ?: ($a['id'] <=> $b['id']);
});

$today = date('Y-m-d');

// ═══════════════════════════════════════════════════════════════
// Build set of dates that already have patrols (protected from overwrite)
// ═══════════════════════════════════════════════════════════════
$existingZoneDatesStmt = $pdo->prepare(
    "SELECT zone_id, date FROM patrols
     WHERE date BETWEEN ? AND ?
     AND zone_id IN ($zoneIdPlaceholders)"
);
$existingZoneDatesStmt->execute(array_merge([$targetStart, $targetEnd], $zoneIds));
$existingZoneDates = [];
while ($row = $existingZoneDatesStmt->fetch(PDO::FETCH_ASSOC)) {
    $existingZoneDates[$row['zone_id']][$row['date']] = true;
}

// ═══════════════════════════════════════════════════════════════
// PHASE 2 & 3: RESOURCE ALLOCATION + PATROL EXECUTION
// ═══════════════════════════════════════════════════════════════

$pdo->beginTransaction();
try {

    // Default fallback shift when a zone has zero incident data
    $defaultShift = ['start_time' => '17:00:00', 'end_time' => '00:00:00'];

    $inserted = 0;
    $skippedPast = 0;
    $skippedExisting = 0;
    $skippedConflicts = 0;

    // ALGORITHM 3: Build Min-Priority Queue — tanods sorted by least duty hours
    $tanodQueue = buildMinPriorityQueue($pdo, $tanods, $targetMonth, $targetYear);

    $currentDate = new DateTime($targetStart);
    $lastDate    = new DateTime($targetEnd);

    while ($currentDate <= $lastDate) {
        $dateStr = $currentDate->format('Y-m-d');
        $dayOfMonth = (int)$currentDate->format('j') - 1; // 0-indexed

        // Skip past dates
        if ($dateStr < $today) {
            $skippedPast++;
            $currentDate->modify('+1 day');
            continue;
        }

        // ALGORITHM 6: Greedy Algorithm — sort zones by risk (highest first)
        // This ensures the most dangerous zones get assigned first each day
        $dayZones = $zoneRisks; // copy so original sort order is preserved
        greedySortByRisk($dayZones);

        foreach ($dayZones as $zone) {
            // Check patrol frequency: should this zone be patrolled today?
            if ($dayOfMonth % $zone['patrol_frequency'] !== 0) {
                continue;
            }

            // Skip if this zone already has patrols on this date — never overwrite
            if (isset($existingZoneDates[$zone['id']][$dateStr])) {
                $skippedExisting++;
                continue;
            }

            // ALGORITHM 5: Temporal Risk Analysis — determine shift times dynamically
            // Fetches incident hour distribution and returns zones sorted by risk
            $temporalZones = calculateTemporalRisk($pdo, $zone['id'], $rangeStart, $rangeEndDate);

            // How many shifts for this zone today (High = 2, Moderate/Low = 1)
            $shiftsForZone = ($zone['priority'] === 'High') ? 2 : 1;

            // Build the shift list from temporal zones (or use fallback)
            $shiftsToAssign = [];
            $hasTemporalData = false;
            foreach ($temporalZones as $tz) {
                if ($tz['risk_score'] > 0) {
                    $hasTemporalData = true;
                    break;
                }
            }

            if ($hasTemporalData) {
                // Use the top N highest-risk temporal zones
                $count = 0;
                foreach ($temporalZones as $tz) {
                    if ($count >= $shiftsForZone) break;
                    if ($tz['risk_score'] > 0) {
                        $shiftsToAssign[] = ['start' => $tz['start_time'], 'end' => $tz['end_time']];
                        $count++;
                    }
                }
            }

            // Fallback: if no temporal data or not enough zones, use default Night Patrol
            while (count($shiftsToAssign) < $shiftsForZone) {
                $shiftsToAssign[] = ['start' => $defaultShift['start_time'], 'end' => $defaultShift['end_time']];
            }

            foreach ($shiftsToAssign as $shift) {
                // ALGORITHM 3 + 4: Pick tanod from queue with constraint validation
                // pickTanodFromQueue internally calls checkConstraintSatisfaction()
                // to ensure no double-booking before assignment
                $selectedTanod = pickTanodFromQueue(
                    $tanodQueue, $pdo,
                    $dateStr, $shift['start'], $shift['end']
                );

                if ($selectedTanod === null) {
                    // All tanods have conflicts for this slot — skip
                    $skippedConflicts++;
                    continue;
                }

                $pdo->prepare(
                    "INSERT INTO patrols (zone_id, tanod_id, date, start_time, end_time, status, auto_generated, barangay_id, risk_level)
                     VALUES (?, ?, ?, ?, ?, 'Scheduled', 1, ?, ?)"
                )->execute([
                    $zone['id'], $selectedTanod['id'],
                    $dateStr, $shift['start'], $shift['end'],
                    $barangayId, $zone['risk_level']
                ]);
                $inserted++;
            }
        }

        $currentDate->modify('+1 day');
    }

    // Update zone risk levels and algorithm outputs in the database
    foreach ($zoneRisks as $zone) {
        $pdo->prepare(
            "UPDATE zones SET risk_level = ?, weighted_score = ?, risk_trend = ? WHERE id = ?"
        )->execute([
            $zone['risk_level'],
            $zone['weighted_score'],
            $zone['trend'],
            $zone['id']
        ]);
    }

    $pdo->commit();

    // ═══════════════════════════════════════════════════════════
    // Build enhanced analytics response
    // ═══════════════════════════════════════════════════════════

    // Priority summary with weighted scores and trends
    $prioritySummary = [];
    foreach ($zoneRisks as $zone) {
        $prioritySummary[] = [
            'zone'           => $zone['name'],
            'priority'       => $zone['priority'],
            'incidents'      => $zone['incident_count'],
            'weighted_score' => $zone['weighted_score'],
            'trend'          => $zone['trend'],
            'trend_arrow'    => $zone['trend_arrow'],
            'frequency'      => 'Every ' . ($zone['patrol_frequency'] === 1 ? 'day' : $zone['patrol_frequency'] . ' days'),
        ];
    }

    // Workload distribution from the priority queue
    $workloadDistribution = [];
    foreach ($tanodQueue as $tq) {
        $workloadDistribution[] = [
            'tanod' => $tq['name'],
            'hours' => $tq['total_hours'],
        ];
    }

    $msg = "Generated $inserted new patrols for $targetMonthName.";
    if ($skippedPast > 0) {
        $msg .= " ($skippedPast past days skipped.)";
    }
    if ($skippedExisting > 0) {
        $msg .= " ($skippedExisting days already had schedules — preserved.)";
    }
    if ($skippedConflicts > 0) {
        $msg .= " ($skippedConflicts slots skipped due to tanod conflicts.)";
    }
    $msg .= " Analyzed incidents from $rangeStart to $rangeEndDate.";

    echo json_encode([
        'success'               => true,
        'message'               => $msg,
        'patrols_created'       => $inserted,
        'target_month'          => $targetMonthName,
        'analysis_range'        => ['from' => $rangeStart, 'to' => $rangeEndDate],
        'days_skipped'          => $skippedPast,
        'days_preserved'        => $skippedExisting,
        'conflicts_skipped'     => $skippedConflicts,
        'priority_summary'      => $prioritySummary,
        'workload_distribution' => $workloadDistribution,
        'algorithms_used'       => [
            'weighted_scoring'        => 'Active — category weights × priority multipliers',
            'simple_moving_average'   => 'Active — 1-month trend window',
            'min_priority_queue'      => 'Active — ' . count($tanods) . ' tanods balanced by workload',
            'constraint_satisfaction' => 'Active — ' . $skippedConflicts . ' conflicts prevented',
            'temporal_risk_analysis'  => 'Active — dynamic shift assignment by incident time-of-day',
            'greedy_algorithm'        => 'Active — zones sorted by risk score descending',
        ],
    ]);

} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['error' => 'Database error: ' . $e->getMessage()]);
}
