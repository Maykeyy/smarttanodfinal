<?php
/**
 * SmartTanod — Naïve Bayes Prediction API
 *
 * Returns JSON with predicted incident categories for given conditions.
 * GET params: hour (0-23), day_of_week (0=Sun..6=Sat), zone_id (optional)
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/algorithms.php';
requireLogin();

header('Content-Type: application/json');

$barangayId = $_SESSION['barangay_id'] ?? 0;
$scopeToBarangay = !isSuperAdmin() && $barangayId;

$brgyFilter = '';
if ($scopeToBarangay) {
    $brgyFilter = " AND zone_id IN (SELECT id FROM zones WHERE barangay_id = " . intval($barangayId) . ")";
}

// Parse inputs — default to current time/day
$hour = isset($_GET['hour']) ? intval($_GET['hour']) : (int)date('G');
$dayOfWeek = isset($_GET['day_of_week']) ? intval($_GET['day_of_week']) : (int)date('w');
$zoneId = isset($_GET['zone_id']) ? intval($_GET['zone_id']) : null;

// Map hour to bucket
if ($hour >= 0 && $hour <= 5) $hourBucket = 0;
elseif ($hour >= 6 && $hour <= 11) $hourBucket = 1;
elseif ($hour >= 12 && $hour <= 16) $hourBucket = 2;
else $hourBucket = 3;

$result = naiveBayesPredict($pdo, $brgyFilter, $hourBucket, $dayOfWeek, $zoneId, 180);

echo json_encode($result);
