<?php
/**
 * SmartTanod — Algorithm Engine
 *
 * Six interconnected algorithms that form the intelligent scheduling pipeline:
 *
 * 1. Weighted Scoring Algorithm   — risk assessment by incident severity
 * 2. Simple Moving Average (SMA)  — short-term trend detection (1-month window)
 * 3. Min-Priority Queue           — fair tanod workload distribution
 * 4. Constraint Satisfaction      — double-booking prevention
 * 5. Temporal Risk Analysis       — incident time-of-day zone mapping
 * 6. Greedy Algorithm             — risk-prioritized zone ordering
 */

// ═══════════════════════════════════════════════════════════════
// Category weight map — higher values = more serious crimes
// ═══════════════════════════════════════════════════════════════
define('CATEGORY_WEIGHTS', [
    'Assault'            => 10,
    'Domestic Violence'  => 9,
    'Robbery'            => 9,
    'Drugs'              => 8,
    'Drug-Related'       => 8,
    'Fire'               => 7,
    'Emergency'          => 7,
    'Theft'              => 6,
    'Threat'             => 6,
    'Domestic Dispute'   => 6,
    'Vandalism'          => 5,
    'Harassment'         => 5,
    'Flood'              => 4,
    'Public Disturbance' => 4,
    'Property Damage Claim' => 4,
    'Trespassing'        => 4,
    'Traffic'            => 3,
    'Traffic Accident'   => 3,
    'Verbal Abuse'       => 3,
    'Complaint'          => 2,
    'Dispute'            => 2,
    'Mediation Case'     => 2,
    'Noise Complaint'    => 1,
    'Other'              => 3,
]);

// Priority multipliers — amplify the category weight
define('PRIORITY_MULTIPLIERS', [
    'Urgent'   => 2.0,
    'High'     => 1.5,
    'Moderate' => 1.0,
    'Low'      => 0.5,
]);

// Risk thresholds (applied to weighted score)
define('RISK_THRESHOLD_HIGH', 50);
define('RISK_THRESHOLD_MEDIUM', 30);


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 1: Weighted Scoring Algorithm
// ═══════════════════════════════════════════════════════════════
/**
 * Calculate the weighted risk score for a zone over a date range.
 *
 * Instead of simply counting incidents, each incident is scored by:
 *   score = category_weight × priority_multiplier
 *
 * The total weighted score is the sum of all individual scores.
 *
 * @param PDO    $pdo        Database connection
 * @param int    $zoneId     Zone to score
 * @param string $rangeStart Date (Y-m-d) — inclusive
 * @param string $rangeEnd   Date (Y-m-d) — inclusive
 * @return array ['score' => float, 'incident_count' => int, 'breakdown' => [...]]
 */
function weightedRiskScore($pdo, $zoneId, $rangeStart, $rangeEnd) {
    $stmt = $pdo->prepare(
        "SELECT category, priority FROM incidents
         WHERE zone_id = ?
         AND report_type = 'incident'
         AND COALESCE(incident_date, DATE(created_at)) >= ?
         AND COALESCE(incident_date, DATE(created_at)) <= ?"
    );
    $stmt->execute([$zoneId, $rangeStart, $rangeEnd]);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $totalScore = 0.0;
    $breakdown = [];

    foreach ($incidents as $inc) {
        $cat = $inc['category'] ?? 'Other';
        $pri = $inc['priority'] ?? 'Moderate';

        $catWeight = CATEGORY_WEIGHTS[$cat] ?? CATEGORY_WEIGHTS['Other'];
        $priMult   = PRIORITY_MULTIPLIERS[$pri] ?? PRIORITY_MULTIPLIERS['Moderate'];

        $incScore = $catWeight * $priMult;
        $totalScore += $incScore;

        // Track per-category breakdown for analytics display
        if (!isset($breakdown[$cat])) {
            $breakdown[$cat] = ['count' => 0, 'score' => 0.0];
        }
        $breakdown[$cat]['count']++;
        $breakdown[$cat]['score'] += $incScore;
    }

    return [
        'score'          => round($totalScore, 2),
        'incident_count' => count($incidents),
        'breakdown'      => $breakdown,
    ];
}

/**
 * Classify a weighted score into High / Moderate / Low risk level.
 *
 * @param float $score Weighted risk score
 * @return string 'high', 'moderate', or 'low'
 */
function classifyRiskLevel($score) {
    if ($score >= RISK_THRESHOLD_HIGH) return 'high';
    if ($score >= RISK_THRESHOLD_MEDIUM) return 'moderate';
    return 'low';
}

/**
 * Determine patrol frequency from risk level.
 *
 * @param string $riskLevel 'high', 'moderate', or 'low'
 * @return int Days between patrols (1 = every day)
 */
function patrolFrequencyFromRisk($riskLevel) {
    switch ($riskLevel) {
        case 'high':     return 1; // every day
        case 'moderate': return 2; // every 2 days
        default:         return 3; // every 3 days
    }
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 2: Simple Moving Average (SMA)
// ═══════════════════════════════════════════════════════════════
/**
 * Calculate Short-term Trend using 1-month Simple Moving Average.
 *
 * Compares the current month's weighted score against the previous month's
 * weighted score to determine whether risk is increasing, stable, or decreasing.
 *
 * @param PDO $pdo        Database connection
 * @param int $zoneId     Zone to analyze
 * @param int $refMonth   Reference month (1-12)
 * @param int $refYear    Reference year
 * @return array ['sma' => float, 'current_score' => float, 'previous_score' => float, 'trend' => string]
 */
function simpleMovingAverage($pdo, $zoneId, $refMonth, $refYear) {
    // Current month boundaries
    $currentStart = sprintf('%04d-%02d-01', $refYear, $refMonth);
    $currentEnd   = date('Y-m-t', mktime(0, 0, 0, $refMonth, 1, $refYear));

    // Previous month boundaries
    $prevMonth = $refMonth - 1;
    $prevYear  = $refYear;
    if ($prevMonth < 1) {
        $prevMonth = 12;
        $prevYear--;
    }
    $prevStart = sprintf('%04d-%02d-01', $prevYear, $prevMonth);
    $prevEnd   = date('Y-m-t', mktime(0, 0, 0, $prevMonth, 1, $prevYear));

    // Calculate weighted scores for both months
    $currentResult = weightedRiskScore($pdo, $zoneId, $currentStart, $currentEnd);
    $prevResult    = weightedRiskScore($pdo, $zoneId, $prevStart, $prevEnd);

    $currentScore = $currentResult['score'];
    $prevScore    = $prevResult['score'];

    // SMA = average of current + previous
    $sma = ($currentScore + $prevScore) / 2;

    // Determine trend direction
    if ($prevScore == 0 && $currentScore == 0) {
        $trend = 'stable';
    } elseif ($prevScore == 0 && $currentScore > 0) {
        $trend = 'increasing';
    } elseif ($currentScore > $prevScore * 1.1) {
        $trend = 'increasing';
    } elseif ($currentScore < $prevScore * 0.9) {
        $trend = 'decreasing';
    } else {
        $trend = 'stable';
    }

    return [
        'sma'            => round($sma, 2),
        'current_score'  => $currentScore,
        'previous_score' => $prevScore,
        'trend'          => $trend,
    ];
}

/**
 * Get a human-readable trend indicator arrow.
 *
 * @param string $trend 'increasing', 'stable', or 'decreasing'
 * @return string Arrow character
 */
function trendArrow($trend) {
    switch ($trend) {
        case 'increasing': return '↑';
        case 'decreasing': return '↓';
        default:           return '→';
    }
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 3: Min-Priority Queue
// ═══════════════════════════════════════════════════════════════
/**
 * Build a min-priority queue of tanods sorted by least duty hours.
 *
 * Evaluates all active tanods and calculates their total duty hours
 * for the given month. Returns them sorted ascending so the tanod
 * with the least workload is picked first for the next assignment.
 *
 * @param PDO   $pdo         Database connection
 * @param array $tanods      Array of tanod records (each with 'id', 'name')
 * @param int   $targetMonth Month (1-12)
 * @param int   $targetYear  Year
 * @return array Sorted array of ['id', 'name', 'total_hours']
 */
function buildMinPriorityQueue($pdo, $tanods, $targetMonth, $targetYear) {
    $monthStart = sprintf('%04d-%02d-01', $targetYear, $targetMonth);
    $monthEnd   = date('Y-m-t', mktime(0, 0, 0, $targetMonth, 1, $targetYear));

    $queue = [];

    foreach ($tanods as $tanod) {
        // Calculate total duty hours for this tanod in the target month
        $stmt = $pdo->prepare(
            "SELECT SUM(
                CASE
                    WHEN end_time > start_time THEN TIMESTAMPDIFF(MINUTE, start_time, end_time)
                    ELSE TIMESTAMPDIFF(MINUTE, start_time, '24:00:00') + TIMESTAMPDIFF(MINUTE, '00:00:00', end_time)
                END
             ) as total_minutes
             FROM patrols
             WHERE tanod_id = ?
             AND date BETWEEN ? AND ?"
        );
        $stmt->execute([$tanod['id'], $monthStart, $monthEnd]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $totalMinutes = intval($row['total_minutes'] ?? 0);

        $queue[] = [
            'id'           => $tanod['id'],
            'name'         => $tanod['name'],
            'total_hours'  => round($totalMinutes / 60, 2),
            'total_minutes'=> $totalMinutes,
        ];
    }

    // Sort ascending by total hours (min-heap behavior) — deterministic tie-break by ID
    usort($queue, function($a, $b) {
        return ($a['total_minutes'] <=> $b['total_minutes']) ?: ($a['id'] <=> $b['id']);
    });

    return $queue;
}

/**
 * Pick the next tanod from the priority queue and update their hours.
 *
 * After assigning a patrol, the tanod's total_minutes is increased
 * by the patrol duration, and the queue is re-sorted.
 *
 * @param array  &$queue      Reference to the priority queue array
 * @param PDO    $pdo         Database connection
 * @param string $date        Patrol date
 * @param string $startTime   Patrol start time
 * @param string $endTime     Patrol end time
 * @return array|null The selected tanod entry, or null if none available
 */
function pickTanodFromQueue(&$queue, $pdo, $date, $startTime, $endTime) {
    if (empty($queue)) return null;

    // Calculate duration of this patrol in minutes
    $start = strtotime("2000-01-01 $startTime");
    $end   = strtotime("2000-01-01 $endTime");
    if ($end <= $start) {
        // Crosses midnight (e.g., 20:00 -> 00:00)
        $durationMinutes = ((24 * 60) - ($start - strtotime("2000-01-01 00:00:00")) / 60)
                         + (($end - strtotime("2000-01-01 00:00:00")) / 60);
        // Simpler calculation:
        $durationMinutes = (strtotime("2000-01-02 $endTime") - $start) / 60;
    } else {
        $durationMinutes = ($end - $start) / 60;
    }

    // Try each tanod in order (least hours first)
    for ($i = 0; $i < count($queue); $i++) {
        $tanod = $queue[$i];

        // Check constraint satisfaction before selecting
        if (checkConstraintSatisfaction($pdo, $tanod['id'], $date, $startTime, $endTime)) {
            // Valid assignment — update the tanod's hours in the queue
            $queue[$i]['total_minutes'] += $durationMinutes;
            $queue[$i]['total_hours'] = round($queue[$i]['total_minutes'] / 60, 2);

            // Re-sort the queue to maintain min-heap property
            usort($queue, function($a, $b) {
                return ($a['total_minutes'] <=> $b['total_minutes']) ?: ($a['id'] <=> $b['id']);
            });

            return $tanod;
        }
    }

    // All tanods have conflicts for this slot
    return null;
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 4: Constraint Satisfaction Algorithm
// ═══════════════════════════════════════════════════════════════
/**
 * Check if a tanod can be assigned to a patrol without double-booking.
 *
 * Validates that the proposed patrol does not overlap with any existing
 * patrol for the same tanod on the same date.
 *
 * @param PDO    $pdo       Database connection
 * @param int    $tanodId   Tanod to check
 * @param string $date      Patrol date (Y-m-d)
 * @param string $startTime Proposed start time (H:i:s)
 * @param string $endTime   Proposed end time (H:i:s)
 * @return bool True if no conflict (assignment is valid), false if conflict exists
 */
function checkConstraintSatisfaction($pdo, $tanodId, $date, $startTime, $endTime) {
    // Fetch all existing patrols for this tanod on this date
    $stmt = $pdo->prepare(
        "SELECT start_time, end_time FROM patrols
         WHERE tanod_id = ? AND date = ?"
    );
    $stmt->execute([$tanodId, $date]);
    $existingPatrols = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($existingPatrols)) {
        return true; // No existing patrols — no conflict possible
    }

    // Check for time overlap with each existing patrol
    foreach ($existingPatrols as $existing) {
        $exStart = $existing['start_time'];
        $exEnd   = $existing['end_time'];

        // Standard overlap check: two intervals overlap if
        // proposed.start < existing.end AND existing.start < proposed.end
        //
        // Handle midnight-crossing shifts by normalizing times:
        if (timesOverlap($startTime, $endTime, $exStart, $exEnd)) {
            return false; // Conflict detected — cannot assign
        }
    }

    return true; // No conflicts — assignment is valid
}

/**
 * Check if two time ranges overlap, handling midnight crossings.
 *
 * @param string $start1 First interval start (H:i:s)
 * @param string $end1   First interval end (H:i:s)
 * @param string $start2 Second interval start (H:i:s)
 * @param string $end2   Second interval end (H:i:s)
 * @return bool True if the intervals overlap
 */
function timesOverlap($start1, $end1, $start2, $end2) {
    // Convert to minutes since midnight for comparison
    $s1 = timeToMinutes($start1);
    $e1 = timeToMinutes($end1);
    $s2 = timeToMinutes($start2);
    $e2 = timeToMinutes($end2);

    // Handle midnight crossing: if end <= start, it wraps to next day
    if ($e1 <= $s1) $e1 += 1440; // 24 * 60
    if ($e2 <= $s2) $e2 += 1440;

    // Standard overlap check
    return ($s1 < $e2) && ($s2 < $e1);
}

/**
 * Convert a time string to minutes since midnight.
 */
function timeToMinutes($time) {
    $parts = explode(':', $time);
    return intval($parts[0]) * 60 + intval($parts[1] ?? 0);
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 5: Temporal Risk Analysis
// ═══════════════════════════════════════════════════════════════
/**
 * Calculate risk scores for each time-of-day zone based on historical incidents.
 *
 * Analyzes when incidents occur in a specific zone and distributes the
 * weighted risk across four temporal zones:
 *   - Day Shift (Morning):       06:00 – 12:00
 *   - Day Shift (Afternoon):     12:00 – 17:00
 *   - Night Patrol (Evening):    17:00 – 00:00
 *   - Night Patrol (Late Night): 00:00 – 06:00
 *
 * Each incident contributes its category_weight × priority_multiplier
 * to the temporal zone matching its incident time (or created_at as fallback).
 *
 * @param PDO    $pdo        Database connection
 * @param int    $zoneId     Zone to analyze
 * @param string $rangeStart Date (Y-m-d) — inclusive
 * @param string $rangeEnd   Date (Y-m-d) — inclusive
 * @return array Sorted array of temporal zones (descending by risk_score),
 *               each with: label, start_time, end_time, risk_score, incident_count
 */
function calculateTemporalRisk($pdo, $zoneId, $rangeStart, $rangeEnd) {
    $stmt = $pdo->prepare(
        "SELECT category, priority, HOUR(COALESCE(incident_time, TIME(created_at))) as incident_hour
         FROM incidents
         WHERE zone_id = ?
         AND report_type = 'incident'
         AND COALESCE(incident_date, DATE(created_at)) >= ?
         AND COALESCE(incident_date, DATE(created_at)) <= ?"
    );
    $stmt->execute([$zoneId, $rangeStart, $rangeEnd]);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Define 4 temporal zones with their hour boundaries
    $temporalZones = [
        [
            'label'          => 'Day Shift (Morning)',
            'start_time'     => '06:00:00',
            'end_time'       => '12:00:00',
            'hour_min'       => 6,
            'hour_max'       => 11, // hours 6,7,8,9,10,11
            'risk_score'     => 0.0,
            'incident_count' => 0,
        ],
        [
            'label'          => 'Day Shift (Afternoon)',
            'start_time'     => '12:00:00',
            'end_time'       => '17:00:00',
            'hour_min'       => 12,
            'hour_max'       => 16, // hours 12,13,14,15,16
            'risk_score'     => 0.0,
            'incident_count' => 0,
        ],
        [
            'label'          => 'Night Patrol (Evening)',
            'start_time'     => '17:00:00',
            'end_time'       => '00:00:00',
            'hour_min'       => 17,
            'hour_max'       => 23, // hours 17,18,19,20,21,22,23
            'risk_score'     => 0.0,
            'incident_count' => 0,
        ],
        [
            'label'          => 'Night Patrol (Late Night)',
            'start_time'     => '00:00:00',
            'end_time'       => '06:00:00',
            'hour_min'       => 0,
            'hour_max'       => 5, // hours 0,1,2,3,4,5
            'risk_score'     => 0.0,
            'incident_count' => 0,
        ],
    ];

    // Score each incident into its matching temporal zone
    foreach ($incidents as $inc) {
        $hour = intval($inc['incident_hour']);
        $cat  = $inc['category'] ?? 'Other';
        $pri  = $inc['priority'] ?? 'Moderate';

        $catWeight = CATEGORY_WEIGHTS[$cat] ?? CATEGORY_WEIGHTS['Other'];
        $priMult   = PRIORITY_MULTIPLIERS[$pri] ?? PRIORITY_MULTIPLIERS['Moderate'];
        $score     = $catWeight * $priMult;

        for ($i = 0; $i < count($temporalZones); $i++) {
            if ($hour >= $temporalZones[$i]['hour_min'] && $hour <= $temporalZones[$i]['hour_max']) {
                $temporalZones[$i]['risk_score'] += $score;
                $temporalZones[$i]['incident_count']++;
                break;
            }
        }
    }

    // Round risk scores
    foreach ($temporalZones as &$tz) {
        $tz['risk_score'] = round($tz['risk_score'], 2);
    }
    unset($tz);

    // Sort descending by risk_score (highest risk zone first)
    usort($temporalZones, function($a, $b) {
        return $b['risk_score'] <=> $a['risk_score'];
    });

    // Remove internal helper keys before returning
    foreach ($temporalZones as &$tz) {
        unset($tz['hour_min'], $tz['hour_max']);
    }
    unset($tz);

    return $temporalZones;
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 6: Greedy Algorithm
// ═══════════════════════════════════════════════════════════════
/**
 * Sort zones by weighted risk score in descending order (Greedy approach).
 *
 * Instead of randomizing patrol routes (Fisher-Yates), this algorithm
 * ensures that zones with the highest risk are always prioritized first
 * in the patrol sequence. This maximizes coverage of dangerous areas.
 *
 * @param array &$zones The zone array to sort in-place (must have 'weighted_score' key)
 * @return void
 */
function greedySortByRisk(&$zones) {
    usort($zones, function($a, $b) {
        return (($b['weighted_score'] ?? 0) <=> ($a['weighted_score'] ?? 0)) ?: (($a['id'] ?? 0) <=> ($b['id'] ?? 0));
    });
}


// ═══════════════════════════════════════════════════════════════
// DAILY PREDICTIVE ANALYTICS — Dashboard Forecasting
// ═══════════════════════════════════════════════════════════════

/**
 * Daily Simple Moving Average (SMA).
 *
 * Computes the moving average of daily incident counts (weighted by severity)
 * over a configurable window. Used for trend smoothing and forecasting.
 *
 * @param array $dailyCounts Array of daily count values (numeric, ordered by date)
 * @param int   $window      SMA window size (default: 7 days)
 * @return array SMA values aligned to the input array (null for dates before full window)
 */
function dailySMA(array $dailyCounts, int $window = 7): array {
    $sma = [];
    $n = count($dailyCounts);
    for ($i = 0; $i < $n; $i++) {
        if ($i < $window - 1) {
            $sma[] = null;
        } else {
            $sum = 0;
            for ($j = $i - $window + 1; $j <= $i; $j++) {
                $sum += $dailyCounts[$j];
            }
            $sma[] = round($sum / $window, 2);
        }
    }
    return $sma;
}

/**
 * Daily Forecast — 7-day ahead incident trend prediction.
 *
 * Uses the SMA trend (slope of last 7 SMA values) combined with weighted
 * day-of-week patterns to forecast the next 7 days of incidents.
 *
 * Algorithms used:
 *   1. Simple Moving Average (SMA) — trend smoothing
 *   2. Weighted Scoring — severity weighting of historical data
 *   3. Day-of-week seasonality — pattern recognition
 *
 * @param PDO    $pdo              Database connection
 * @param string $brgyFilter       SQL snippet for barangay scoping (or empty string)
 * @param int    $lookbackDays     Days of historical data to use (default: 30)
 * @param int    $forecastDays     Days to forecast ahead (default: 7)
 * @return array [
 *   'historical'   => [ ['date'=>..., 'count'=>int, 'weighted'=>float, 'sma'=>float|null], ... ],
 *   'forecasts'    => [ ['date'=>..., 'predicted'=>int, 'actual'=>int|null, 'comparison'=>string], ... ],
 *   'trend'        => 'increasing'|'stable'|'decreasing',
 *   'avg_daily'    => float,
 *   'yesterday'    => int,
 *   'tomorrow_forecast' => int,
 *   'peak_hours'   => [ ['label'=>..., 'score'=>float, 'count'=>int], ... ],
 *   'accuracy_rate'=> float,
 * ]
 */
function dailyForecast($pdo, string $brgyFilter = '', int $lookbackDays = 30, int $forecastDays = 7): array {
    $today = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-{$lookbackDays} days"));

    // ── 1. Fetch daily incident counts (raw and weighted) ──
    $sql = "SELECT
                COALESCE(incident_date, DATE(created_at)) as d,
                COUNT(*) as cnt,
                SUM(
                    CASE priority
                        WHEN 'Urgent' THEN 2.0
                        WHEN 'High'   THEN 1.5
                        WHEN 'Moderate' THEN 1.0
                        WHEN 'Low'    THEN 0.5
                        ELSE 1.0
                    END *
                    CASE category
                        WHEN 'Assault' THEN 10 WHEN 'Robbery' THEN 9 WHEN 'Drug-Related' THEN 8
                        WHEN 'Fire' THEN 7 WHEN 'Emergency' THEN 7 WHEN 'Theft' THEN 6
                        WHEN 'Domestic Dispute' THEN 6 WHEN 'Vandalism' THEN 5
                        WHEN 'Harassment' THEN 5 WHEN 'Public Disturbance' THEN 4
                        WHEN 'Traffic Accident' THEN 3 WHEN 'Flood' THEN 4
                        ELSE 3
                    END
                ) as weighted_score
            FROM incidents
            WHERE COALESCE(incident_date, DATE(created_at)) >= ?
              AND COALESCE(incident_date, DATE(created_at)) <= ?
              {$brgyFilter}
            GROUP BY d ORDER BY d";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startDate, $today]);
    $rawData = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $dataMap = [];
    foreach ($rawData as $r) {
        $dataMap[$r['d']] = ['count' => (int)$r['cnt'], 'weighted' => round((float)$r['weighted_score'], 2)];
    }

    // ── 2. Fill in zero-days to get continuous series ──
    $historical = [];
    $counts = [];
    $weightedCounts = [];
    $dowCounts = array_fill(0, 7, []); // day-of-week pattern

    $current = new DateTime($startDate);
    $endDt = new DateTime($today);
    while ($current <= $endDt) {
        $dateStr = $current->format('Y-m-d');
        $dow = (int)$current->format('w');
        $cnt = $dataMap[$dateStr]['count'] ?? 0;
        $wt = $dataMap[$dateStr]['weighted'] ?? 0;

        $historical[] = ['date' => $dateStr, 'count' => $cnt, 'weighted' => $wt, 'sma' => null];
        $counts[] = $cnt;
        $weightedCounts[] = $wt;
        $dowCounts[$dow][] = $cnt;

        $current->modify('+1 day');
    }

    // ── 3. Compute 7-day SMA on raw counts ──
    $smaValues = dailySMA($counts, 7);
    for ($i = 0; $i < count($historical); $i++) {
        $historical[$i]['sma'] = $smaValues[$i];
    }

    // ── 4. Compute trend from SMA slope (last 7 valid SMA values) ──
    $validSma = array_filter($smaValues, fn($v) => $v !== null);
    $validSma = array_values($validSma);
    $trend = 'stable';
    if (count($validSma) >= 3) {
        $lastN = array_slice($validSma, -7);
        $n = count($lastN);
        $sumX = 0; $sumY = 0; $sumXY = 0; $sumX2 = 0;
        for ($i = 0; $i < $n; $i++) {
            $x = $i + 1;
            $sumX += $x; $sumY += $lastN[$i]; $sumXY += $x * $lastN[$i]; $sumX2 += $x * $x;
        }
        $slope = $n > 1 ? ($n * $sumXY - $sumX * $sumY) / ($n * $sumX2 - $sumX * $sumX) : 0;

        if ($slope > 0.15) $trend = 'increasing';
        elseif ($slope < -0.15) $trend = 'decreasing';
    }

    // ── 5. Day-of-week seasonality factors ──
    $dowAvg = [];
    $globalAvg = count($counts) > 0 ? array_sum($counts) / count($counts) : 0;
    for ($d = 0; $d < 7; $d++) {
        $dowAvg[$d] = !empty($dowCounts[$d]) ? array_sum($dowCounts[$d]) / count($dowCounts[$d]) : $globalAvg;
    }

    // ── 6. Generate 7-day forecasts ──
    $lastSma = !empty($validSma) ? end($validSma) : $globalAvg;
    $forecasts = [];

    // Also compute retrospective predictions for last 7 completed days
    $retroForecasts = [];
    for ($i = max(0, count($counts) - 7); $i < count($counts); $i++) {
        $date = $historical[$i]['date'];
        $dow = (int)(new DateTime($date))->format('w');
        // Use SMA from the day before as base prediction
        $basePred = ($i > 0 && $smaValues[$i - 1] !== null) ? $smaValues[$i - 1] : $globalAvg;
        // Apply day-of-week factor
        $dowFactor = ($globalAvg > 0) ? ($dowAvg[$dow] / $globalAvg) : 1.0;
        $predicted = max(0, round($basePred * $dowFactor));
        $actual = $counts[$i];

        // Comparison classification (Strict exact match)
        if ($actual === $predicted) {
            $comparison = 'Met';
        } elseif ($actual > $predicted) {
            $comparison = 'Exceeded';
        } else {
            $comparison = 'Below Forecast';
        }

        $retroForecasts[] = [
            'date' => $date,
            'predicted' => $predicted,
            'actual' => $actual,
            'comparison' => $comparison,
        ];
    }

    // Future 7-day forecasts
    $futureCounts = $counts; // extend for SMA calculation
    for ($f = 1; $f <= $forecastDays; $f++) {
        $forecastDate = date('Y-m-d', strtotime("+{$f} days"));
        $dow = (int)(new DateTime($forecastDate))->format('w');
        $dowFactor = ($globalAvg > 0) ? ($dowAvg[$dow] / $globalAvg) : 1.0;

        // Use latest SMA as base, apply dow factor
        $recentWindow = array_slice($futureCounts, -7);
        $currentSma = count($recentWindow) > 0 ? array_sum($recentWindow) / count($recentWindow) : $globalAvg;
        $predicted = max(0, round($currentSma * $dowFactor));

        // Check if actual data exists for this date (today or past)
        $actualSql = "SELECT COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) = ? {$brgyFilter}";
        $actStmt = $pdo->prepare($actualSql);
        $actStmt->execute([$forecastDate]);
        $actRow = $actStmt->fetch();
        $actual = ($forecastDate <= $today) ? (int)$actRow['cnt'] : null;

        $comparison = 'Pending';
        if ($actual !== null) {
            if ($actual === $predicted) {
                $comparison = 'Met';
            } elseif ($actual > $predicted) {
                $comparison = 'Exceeded';
            } else {
                $comparison = 'Below Forecast';
            }
        }

        $forecasts[] = [
            'date' => $forecastDate,
            'predicted' => $predicted,
            'actual' => $actual,
            'comparison' => $comparison,
        ];

        $futureCounts[] = $predicted; // feed forward for next SMA
    }

    // ── 7. Accuracy rate from retrospective predictions ──
    $accurateCount = 0;
    $totalComps = 0;
    foreach ($retroForecasts as $rf) {
        $totalComps++;
        if ($rf['comparison'] === 'Met') $accurateCount++;
    }
    $accuracyRate = $totalComps > 0 ? round(($accurateCount / $totalComps) * 100, 1) : 0;

    // ── 8. Peak hours analysis (Temporal Risk) ──
    $peakHours = dailyTemporalProfile($pdo, $brgyFilter, $startDate, $today);

    // ── 9. Summary stats ──
    $avgDaily = count($counts) > 0 ? round(array_sum($counts) / count($counts), 1) : 0;
    $yesterday = count($counts) >= 2 ? $counts[count($counts) - 2] : 0;
    $tomorrowForecast = !empty($forecasts) ? $forecasts[0]['predicted'] : 0;

    return [
        'historical'        => $historical,
        'retro_forecasts'   => $retroForecasts,
        'forecasts'         => $forecasts,
        'trend'             => $trend,
        'avg_daily'         => $avgDaily,
        'yesterday'         => $yesterday,
        'tomorrow_forecast' => $tomorrowForecast,
        'peak_hours'        => $peakHours,
        'accuracy_rate'     => $accuracyRate,
        'accurate_count'    => $accurateCount,
        'total_comparisons' => $totalComps,
    ];
}

/**
 * Daily Temporal Profile — Peak Risk Hours.
 *
 * Analyzes the time-of-day distribution of recent incidents to identify
 * the highest-risk periods. Returns the 4 temporal zones sorted by risk.
 *
 * @param PDO    $pdo        Database connection
 * @param string $brgyFilter SQL snippet for barangay scoping
 * @param string $startDate  Range start (Y-m-d)
 * @param string $endDate    Range end (Y-m-d)
 * @return array Temporal zones sorted by risk score (descending)
 */
function dailyTemporalProfile($pdo, string $brgyFilter, string $startDate, string $endDate): array {
    $sql = "SELECT HOUR(COALESCE(incident_time, TIME(created_at))) as h, COUNT(*) as cnt,
                SUM(CASE priority
                    WHEN 'Urgent' THEN 2.0 WHEN 'High' THEN 1.5
                    WHEN 'Moderate' THEN 1.0 WHEN 'Low' THEN 0.5 ELSE 1.0
                END) as weighted
            FROM incidents
            WHERE COALESCE(incident_date, DATE(created_at)) >= ?
              AND COALESCE(incident_date, DATE(created_at)) <= ?
              {$brgyFilter}
            GROUP BY h ORDER BY h";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startDate, $endDate]);
    $hourly = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $zones = [
        ['label' => 'Morning (6AM–12PM)',  'start' => 6,  'end' => 11, 'score' => 0, 'count' => 0],
        ['label' => 'Afternoon (12PM–5PM)', 'start' => 12, 'end' => 16, 'score' => 0, 'count' => 0],
        ['label' => 'Evening (5PM–12AM)',   'start' => 17, 'end' => 23, 'score' => 0, 'count' => 0],
        ['label' => 'Late Night (12AM–6AM)','start' => 0,  'end' => 5,  'score' => 0, 'count' => 0],
    ];

    foreach ($hourly as $row) {
        $h = (int)$row['h'];
        foreach ($zones as &$z) {
            if ($h >= $z['start'] && $h <= $z['end']) {
                $z['count'] += (int)$row['cnt'];
                $z['score'] += round((float)$row['weighted'], 2);
                break;
            }
        }
        unset($z);
    }

    usort($zones, fn($a, $b) => $b['score'] <=> $a['score']);

    // Clean up internal keys
    foreach ($zones as &$z) {
        unset($z['start'], $z['end']);
        $z['score'] = round($z['score'], 1);
    }
    unset($z);

    return $zones;
}

// ═══════════════════════════════════════════════════════════════
// ALGORITHM 7: Category-Based Incident Forecasting
// ═══════════════════════════════════════════════════════════════
/**
 * Forecast the top 5 most likely incident categories for the next 7 days.
 * Uses historical frequency, day-of-week seasonality, and temporal risk.
 *
 * @param PDO    $pdo          Database connection
 * @param string $brgyFilter   Additional WHERE clause for barangay scoping
 * @param int    $lookbackDays Number of historical days to analyze (default: 90)
 * @param int    $forecastDays Number of days to forecast (default: 7)
 * @return array ['categories' => [...], 'daily_forecasts' => [...], 'summary' => [...]]
 */
function categoryForecast($pdo, string $brgyFilter, int $lookbackDays = 90, int $forecastDays = 7): array {
    $endDate = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-{$lookbackDays} days"));

    // 1. Get category frequency in the lookback period
    $sql = "SELECT category, COUNT(*) as cnt,
                SUM(CASE priority
                    WHEN 'Urgent' THEN 2.0 WHEN 'High' THEN 1.5
                    WHEN 'Moderate' THEN 1.0 WHEN 'Low' THEN 0.5 ELSE 1.0
                END) as weighted_count
            FROM incidents
            WHERE COALESCE(incident_date, DATE(created_at)) >= ?
              AND COALESCE(incident_date, DATE(created_at)) <= ?
              {$brgyFilter}
            GROUP BY category
            ORDER BY weighted_count DESC
            LIMIT 5";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startDate, $endDate]);
    $topCategories = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($topCategories)) {
        return ['categories' => [], 'daily_forecasts' => [], 'summary' => []];
    }

    $totalIncidents = array_sum(array_column($topCategories, 'cnt'));
    $totalWeighted = array_sum(array_column($topCategories, 'weighted_count'));

    // 2. Get day-of-week distribution for each top category
    $categoryNames = array_column($topCategories, 'category');
    $placeholders = implode(',', array_fill(0, count($categoryNames), '?'));

    $dowSql = "SELECT category, DAYOFWEEK(COALESCE(incident_date, DATE(created_at))) as dow, COUNT(*) as cnt
               FROM incidents
               WHERE COALESCE(incident_date, DATE(created_at)) >= ?
                 AND COALESCE(incident_date, DATE(created_at)) <= ?
                 AND category IN ({$placeholders})
                 {$brgyFilter}
               GROUP BY category, dow";
    $dowStmt = $pdo->prepare($dowSql);
    $dowParams = array_merge([$startDate, $endDate], $categoryNames);
    $dowStmt->execute($dowParams);
    $dowData = $dowStmt->fetchAll(PDO::FETCH_ASSOC);

    // Build DOW lookup: category => [1=>count, 2=>count, ...]
    $dowMap = [];
    foreach ($dowData as $row) {
        $dowMap[$row['category']][(int)$row['dow']] = (int)$row['cnt'];
    }

    // 3. Get peak hour for each category
    $hourSql = "SELECT category, HOUR(COALESCE(incident_time, TIME(created_at))) as h, COUNT(*) as cnt
                FROM incidents
                WHERE COALESCE(incident_date, DATE(created_at)) >= ?
                  AND COALESCE(incident_date, DATE(created_at)) <= ?
                  AND category IN ({$placeholders})
                  {$brgyFilter}
                GROUP BY category, h";
    $hourStmt = $pdo->prepare($hourSql);
    $hourStmt->execute($dowParams);
    $hourData = $hourStmt->fetchAll(PDO::FETCH_ASSOC);

    // Find peak time zone for each category
    $categoryPeakHour = [];
    $hourBuckets = [];
    foreach ($hourData as $row) {
        $h = (int)$row['h'];
        $cat = $row['category'];
        if (!isset($hourBuckets[$cat])) $hourBuckets[$cat] = [];
        $hourBuckets[$cat][$h] = ($hourBuckets[$cat][$h] ?? 0) + (int)$row['cnt'];
    }
    $timeLabels = [
        'Morning (6AM–12PM)' => [6,7,8,9,10,11],
        'Afternoon (12PM–5PM)' => [12,13,14,15,16],
        'Evening (5PM–12AM)' => [17,18,19,20,21,22,23],
        'Late Night (12AM–6AM)' => [0,1,2,3,4,5]
    ];
    foreach ($hourBuckets as $cat => $hours) {
        $bestZone = 'Evening (5PM–12AM)';
        $bestCount = 0;
        foreach ($timeLabels as $label => $hourRange) {
            $zoneCount = 0;
            foreach ($hourRange as $h) {
                $zoneCount += $hours[$h] ?? 0;
            }
            if ($zoneCount > $bestCount) {
                $bestCount = $zoneCount;
                $bestZone = $label;
            }
        }
        $categoryPeakHour[$cat] = $bestZone;
    }

    // 4. Build category summary with probability
    $categories = [];
    foreach ($topCategories as $tc) {
        $cat = $tc['category'];
        $probability = $totalWeighted > 0 ? round(($tc['weighted_count'] / $totalWeighted) * 100, 1) : 0;
        $dailyAvg = round($tc['cnt'] / max($lookbackDays, 1), 2);
        $categories[] = [
            'category' => $cat,
            'count' => (int)$tc['cnt'],
            'weighted' => round((float)$tc['weighted_count'], 1),
            'probability' => $probability,
            'daily_avg' => $dailyAvg,
            'peak_time' => $categoryPeakHour[$cat] ?? 'N/A',
        ];
    }

    // 5. Build 7-day forecast
    $dailyForecasts = [];
    $weeks = $lookbackDays / 7;

    for ($d = 1; $d <= $forecastDays; $d++) {
        $forecastDate = date('Y-m-d', strtotime("+{$d} days"));
        $dow = (int)date('w', strtotime($forecastDate)) + 1; // 1=Sun, 7=Sat

        // Find the most likely category for this day-of-week
        $bestCategory = $categories[0]['category'] ?? 'N/A';
        $bestScore = 0;
        $estimatedCount = 0;

        foreach ($categories as $catInfo) {
            $cat = $catInfo['category'];
            $dowCount = $dowMap[$cat][$dow] ?? 0;
            // Normalize by weeks to get expected count on this DOW
            $expected = $weeks > 0 ? round($dowCount / $weeks, 2) : 0;
            // Score = expected count * category weight
            $catWeight = CATEGORY_WEIGHTS[$cat] ?? 3;
            $score = $expected * $catWeight;

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCategory = $cat;
                $estimatedCount = max(1, round($expected));
            }
        }

        $dailyForecasts[] = [
            'date' => $forecastDate,
            'day_name' => date('l', strtotime($forecastDate)),
            'predicted_category' => $bestCategory,
            'estimated_count' => $estimatedCount,
            'peak_time' => $categoryPeakHour[$bestCategory] ?? 'N/A',
            'confidence' => $bestScore > 0 ? min(100, round($bestScore * 10)) : 0,
        ];
    }

    return [
        'categories' => $categories,
        'daily_forecasts' => $dailyForecasts,
        'summary' => [
            'total_incidents' => $totalIncidents,
            'lookback_days' => $lookbackDays,
            'top_category' => $categories[0]['category'] ?? 'N/A',
            'top_probability' => $categories[0]['probability'] ?? 0,
        ]
    ];
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 8: DBSCAN Spatial Clustering
// ═══════════════════════════════════════════════════════════════
/**
 * Haversine distance between two lat/lng points in degrees-equivalent.
 * Returns approximate degree-distance for DBSCAN eps comparison.
 */
function haversineDistDeg(float $lat1, float $lng1, float $lat2, float $lng2): float {
    return sqrt(pow($lat2 - $lat1, 2) + pow(($lng2 - $lng1) * cos(deg2rad(($lat1 + $lat2) / 2)), 2));
}

/**
 * DBSCAN — Density-Based Spatial Clustering of Applications with Noise.
 *
 * Groups geographic incident points into clusters based on density.
 * Points that don't belong to any cluster are classified as noise.
 *
 * @param array $points Array of ['id'=>int, 'lat'=>float, 'lng'=>float, ...]
 * @param float $eps    Neighborhood radius in degrees (~0.002 ≈ 220m)
 * @param int   $minPts Minimum points to form a dense region
 * @return array ['clusters'=>[...], 'noise'=>[...]]
 */
function dbscan(array $points, float $eps = 0.002, int $minPts = 3): array {
    $n = count($points);
    if ($n === 0) return ['clusters' => [], 'noise' => []];

    $labels = array_fill(0, $n, -1); // -1 = unvisited
    $clusterId = 0;

    // Region query: find all points within eps of point $idx
    $regionQuery = function(int $idx) use (&$points, $n, $eps): array {
        $neighbors = [];
        $p = $points[$idx];
        for ($i = 0; $i < $n; $i++) {
            if ($i === $idx) continue;
            if (haversineDistDeg($p['lat'], $p['lng'], $points[$i]['lat'], $points[$i]['lng']) <= $eps) {
                $neighbors[] = $i;
            }
        }
        return $neighbors;
    };

    for ($i = 0; $i < $n; $i++) {
        if ($labels[$i] !== -1) continue; // already processed

        $neighbors = $regionQuery($i);

        if (count($neighbors) < $minPts - 1) {
            $labels[$i] = 0; // noise
            continue;
        }

        // Start new cluster
        $clusterId++;
        $labels[$i] = $clusterId;

        $seedSet = $neighbors;
        $j = 0;
        while ($j < count($seedSet)) {
            $q = $seedSet[$j];
            if ($labels[$q] === 0) {
                $labels[$q] = $clusterId; // noise becomes border
            }
            if ($labels[$q] !== -1) {
                $j++;
                continue;
            }
            $labels[$q] = $clusterId;
            $qNeighbors = $regionQuery($q);
            if (count($qNeighbors) >= $minPts - 1) {
                foreach ($qNeighbors as $nn) {
                    if (!in_array($nn, $seedSet)) {
                        $seedSet[] = $nn;
                    }
                }
            }
            $j++;
        }
    }

    // Build cluster output
    $clusterMap = [];
    $noise = [];
    for ($i = 0; $i < $n; $i++) {
        if ($labels[$i] <= 0) {
            $noise[] = $points[$i];
        } else {
            $clusterMap[$labels[$i]][] = $points[$i];
        }
    }

    $clusters = [];
    foreach ($clusterMap as $cid => $members) {
        $lats = array_column($members, 'lat');
        $lngs = array_column($members, 'lng');
        $centroidLat = array_sum($lats) / count($lats);
        $centroidLng = array_sum($lngs) / count($lngs);

        // Compute radius (max distance from centroid)
        $maxDist = 0;
        foreach ($members as $m) {
            $d = haversineDistDeg($centroidLat, $centroidLng, $m['lat'], $m['lng']);
            if ($d > $maxDist) $maxDist = $d;
        }

        // Dominant category
        $catCounts = [];
        $totalWeight = 0;
        foreach ($members as $m) {
            $cat = $m['category'] ?? 'Other';
            $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;
            $pri = $m['priority'] ?? 'Moderate';
            $totalWeight += (CATEGORY_WEIGHTS[$cat] ?? 3) * (PRIORITY_MULTIPLIERS[$pri] ?? 1.0);
        }
        arsort($catCounts);
        $dominantCategory = array_key_first($catCounts);

        // Risk level based on weighted score
        $risk = $totalWeight >= 50 ? 'high' : ($totalWeight >= 25 ? 'moderate' : 'low');

        $clusters[] = [
            'id'                => $cid,
            'centroid_lat'      => round($centroidLat, 6),
            'centroid_lng'      => round($centroidLng, 6),
            'radius_deg'        => round($maxDist, 6),
            'radius_m'          => round($maxDist * 111000, 0),
            'size'              => count($members),
            'weighted_score'    => round($totalWeight, 1),
            'risk'              => $risk,
            'dominant_category' => $dominantCategory,
            'category_counts'   => $catCounts,
            'members'           => $members,
        ];
    }

    // Sort clusters by weighted score descending
    usort($clusters, fn($a, $b) => $b['weighted_score'] <=> $a['weighted_score']);

    return ['clusters' => $clusters, 'noise' => $noise];
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 9: Naïve Bayes Classifier
// ═══════════════════════════════════════════════════════════════
/**
 * Naïve Bayes — Predict incident category probabilities.
 *
 * Uses historical incident data to compute posterior probabilities:
 *   P(Category | Time, Day, Zone) ∝ P(Time|Cat) × P(Day|Cat) × P(Zone|Cat) × P(Cat)
 *
 * Applies Laplace smoothing to avoid zero-probability issues.
 *
 * @param PDO    $pdo        Database connection
 * @param string $brgyFilter SQL snippet for barangay scoping
 * @param int    $hourBucket Time bucket (0=late night, 1=morning, 2=afternoon, 3=evening)
 * @param int    $dayOfWeek  Day of week (0=Sun, 6=Sat)
 * @param int|null $zoneId   Zone ID (null = all zones)
 * @param int    $lookbackDays Days of history to analyze
 * @return array ['predictions'=>[...], 'conditions'=>[...]]
 */
function naiveBayesPredict($pdo, string $brgyFilter, int $hourBucket, int $dayOfWeek, ?int $zoneId = null, int $lookbackDays = 180): array {
    $endDate = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-{$lookbackDays} days"));

    // Fetch all relevant incidents
    $sql = "SELECT category,
                HOUR(COALESCE(incident_time, TIME(created_at))) as h,
                DAYOFWEEK(COALESCE(incident_date, DATE(created_at))) - 1 as dow,
                zone_id
            FROM incidents
            WHERE COALESCE(incident_date, DATE(created_at)) >= ?
              AND COALESCE(incident_date, DATE(created_at)) <= ?
              AND report_type = 'incident'
              {$brgyFilter}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startDate, $endDate]);
    $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($incidents)) {
        return ['predictions' => [], 'conditions' => ['hour_bucket' => $hourBucket, 'day_of_week' => $dayOfWeek, 'zone_id' => $zoneId]];
    }

    // Map hour to bucket: 0=late night(0-5), 1=morning(6-11), 2=afternoon(12-16), 3=evening(17-23)
    $hourToBucket = function(int $h): int {
        if ($h >= 0 && $h <= 5) return 0;
        if ($h >= 6 && $h <= 11) return 1;
        if ($h >= 12 && $h <= 16) return 2;
        return 3;
    };

    $bucketLabels = ['Late Night (12AM–6AM)', 'Morning (6AM–12PM)', 'Afternoon (12PM–5PM)', 'Evening (5PM–12AM)'];
    $dayLabels = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    // Count priors and likelihoods
    $totalCount = count($incidents);
    $catCounts = [];
    $catTimeBucket = [];
    $catDow = [];
    $catZone = [];
    $allZones = [];

    foreach ($incidents as $inc) {
        $cat = $inc['category'] ?? 'Other';
        $bucket = $hourToBucket((int)$inc['h']);
        $dow = (int)$inc['dow'];
        $zid = (int)$inc['zone_id'];

        $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;
        $catTimeBucket[$cat][$bucket] = ($catTimeBucket[$cat][$bucket] ?? 0) + 1;
        $catDow[$cat][$dow] = ($catDow[$cat][$dow] ?? 0) + 1;
        $catZone[$cat][$zid] = ($catZone[$cat][$zid] ?? 0) + 1;
        $allZones[$zid] = true;
    }

    // Laplace smoothing constant
    $alpha = 1;
    $numTimeBuckets = 4;
    $numDows = 7;
    $numZones = max(count($allZones), 1);

    // Calculate posterior for each category
    $posteriors = [];
    foreach ($catCounts as $cat => $count) {
        // P(Category)
        $pCat = $count / $totalCount;

        // P(TimeBucket | Category) with Laplace
        $pTime = (($catTimeBucket[$cat][$hourBucket] ?? 0) + $alpha) / ($count + $alpha * $numTimeBuckets);

        // P(DayOfWeek | Category) with Laplace
        $pDay = (($catDow[$cat][$dayOfWeek] ?? 0) + $alpha) / ($count + $alpha * $numDows);

        // P(Zone | Category) with Laplace (if zone specified)
        $pZone = 1.0;
        if ($zoneId !== null) {
            $pZone = (($catZone[$cat][$zoneId] ?? 0) + $alpha) / ($count + $alpha * $numZones);
        }

        $posteriors[$cat] = $pCat * $pTime * $pDay * $pZone;
    }

    // Normalize to get probabilities
    $totalPosterior = array_sum($posteriors);
    $predictions = [];
    if ($totalPosterior > 0) {
        foreach ($posteriors as $cat => $post) {
            $predictions[] = [
                'category'    => $cat,
                'probability' => round(($post / $totalPosterior) * 100, 1),
                'count'       => $catCounts[$cat],
            ];
        }
    }

    // Sort by probability descending, take top 5
    usort($predictions, fn($a, $b) => $b['probability'] <=> $a['probability']);
    $predictions = array_slice($predictions, 0, 5);

    return [
        'predictions' => $predictions,
        'conditions'  => [
            'hour_bucket'       => $hourBucket,
            'hour_bucket_label' => $bucketLabels[$hourBucket] ?? 'Unknown',
            'day_of_week'       => $dayOfWeek,
            'day_label'         => $dayLabels[$dayOfWeek] ?? 'Unknown',
            'zone_id'           => $zoneId,
        ],
    ];
}


// ═══════════════════════════════════════════════════════════════
// ALGORITHM 10: Exponential Smoothing (Simple)
// ═══════════════════════════════════════════════════════════════
/**
 * Simple Exponential Smoothing (SES) — Time-series forecasting.
 *
 * Assigns exponentially decreasing weights to older observations:
 *   S_t = α × Y_t + (1 - α) × S_{t-1}
 *
 * More responsive to recent changes than SMA.
 *
 * @param array $values  Array of numeric observations (chronological order)
 * @param float $alpha   Smoothing factor (0 < α < 1). Default 0.3
 * @return array Smoothed values array (same length as input)
 */
function exponentialSmoothing(array $values, float $alpha = 0.3): array {
    if (empty($values)) return [];
    $smoothed = [$values[0]]; // S_1 = Y_1
    for ($i = 1; $i < count($values); $i++) {
        $smoothed[] = round($alpha * $values[$i] + (1 - $alpha) * $smoothed[$i - 1], 2);
    }
    return $smoothed;
}

/**
 * Exponential Smoothing Forecast — 7-day ahead prediction.
 *
 * Uses Simple Exponential Smoothing with day-of-week seasonality
 * to forecast future incident counts.
 *
 * @param PDO    $pdo          Database connection
 * @param string $brgyFilter   SQL snippet for barangay scoping
 * @param int    $lookbackDays Days of historical data (default: 30)
 * @param int    $forecastDays Days to forecast (default: 7)
 * @param float  $alpha        Smoothing factor (default: 0.3)
 * @return array ['historical'=>[...], 'forecasts'=>[...], 'trend'=>string, ...]
 */
function exponentialSmoothingForecast($pdo, string $brgyFilter = '', int $lookbackDays = 30, int $forecastDays = 7, float $alpha = 0.3): array {
    $today = date('Y-m-d');
    $startDate = date('Y-m-d', strtotime("-{$lookbackDays} days"));

    // Fetch daily counts
    $sql = "SELECT COALESCE(incident_date, DATE(created_at)) as d, COUNT(*) as cnt
            FROM incidents
            WHERE COALESCE(incident_date, DATE(created_at)) >= ?
              AND COALESCE(incident_date, DATE(created_at)) <= ?
              {$brgyFilter}
            GROUP BY d ORDER BY d";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$startDate, $today]);
    $rawData = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $dataMap = [];
    foreach ($rawData as $r) {
        $dataMap[$r['d']] = (int)$r['cnt'];
    }

    // Fill continuous series
    $counts = [];
    $dates = [];
    $dowCounts = array_fill(0, 7, []);
    $current = new DateTime($startDate);
    $endDt = new DateTime($today);
    while ($current <= $endDt) {
        $dateStr = $current->format('Y-m-d');
        $dow = (int)$current->format('w');
        $cnt = $dataMap[$dateStr] ?? 0;
        $counts[] = $cnt;
        $dates[] = $dateStr;
        $dowCounts[$dow][] = $cnt;
        $current->modify('+1 day');
    }

    if (empty($counts)) {
        return ['historical' => [], 'forecasts' => [], 'smoothed' => [], 'trend' => 'stable', 'avg_daily' => 0, 'tomorrow_forecast' => 0];
    }

    // Apply exponential smoothing
    $smoothed = exponentialSmoothing($counts, $alpha);

    // Day-of-week factors
    $globalAvg = array_sum($counts) / count($counts);
    $dowAvg = [];
    for ($d = 0; $d < 7; $d++) {
        $dowAvg[$d] = !empty($dowCounts[$d]) ? array_sum($dowCounts[$d]) / count($dowCounts[$d]) : $globalAvg;
    }

    // Trend from last smoothed value slope
    $lastSmoothed = end($smoothed);
    $prevSmoothed = count($smoothed) >= 7 ? $smoothed[count($smoothed) - 7] : $smoothed[0];
    $trend = 'stable';
    if ($lastSmoothed > $prevSmoothed * 1.1) $trend = 'increasing';
    elseif ($lastSmoothed < $prevSmoothed * 0.9) $trend = 'decreasing';

    // Historical with smoothed values
    $historical = [];
    for ($i = 0; $i < count($counts); $i++) {
        $historical[] = [
            'date'     => $dates[$i],
            'count'    => $counts[$i],
            'smoothed' => $smoothed[$i],
        ];
    }

    // Forecast using last smoothed value + dow seasonality
    $baseLevel = $lastSmoothed;
    $forecasts = [];
    for ($f = 1; $f <= $forecastDays; $f++) {
        $forecastDate = date('Y-m-d', strtotime("+{$f} days"));
        $dow = (int)(new DateTime($forecastDate))->format('w');
        $dowFactor = ($globalAvg > 0) ? ($dowAvg[$dow] / $globalAvg) : 1.0;
        $predicted = max(0, round($baseLevel * $dowFactor));

        $forecasts[] = [
            'date'      => $forecastDate,
            'day_name'  => date('l', strtotime($forecastDate)),
            'predicted' => $predicted,
        ];

        // Decay base level toward prediction for subsequent days
        $baseLevel = $alpha * $predicted + (1 - $alpha) * $baseLevel;
    }

    $tomorrowForecast = !empty($forecasts) ? $forecasts[0]['predicted'] : 0;

    return [
        'historical'        => $historical,
        'smoothed'          => $smoothed,
        'forecasts'         => $forecasts,
        'trend'             => $trend,
        'avg_daily'         => round($globalAvg, 1),
        'tomorrow_forecast' => $tomorrowForecast,
        'alpha'             => $alpha,
    ];
}
