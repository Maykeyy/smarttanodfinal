<?php
/**
 * SmartTanod - Barangay Search API
 * Returns only official Candelaria, Quezon barangays matching the search query.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
header('Content-Type: application/json');

// Official Candelaria, Quezon barangays
$candelariaBrgys = [
    'Buenavista East',
    'Buenavista West',
    'Bukal Norte',
    'Bukal Sur',
    'Kinatihan I',
    'Kinatihan II',
    'Malabanban Norte',
    'Malabanban Sur',
    'Mangilag Norte',
    'Mangilag Sur',
    'Masalukot I',
    'Masalukot II',
    'Masalukot III',
    'Masalukot IV',
    'Masalukot V',
    'Masin Norte',
    'Masin Sur',
    'Mayabobo',
    'Pahinga Norte',
    'Pahinga Sur',
    'Poblacion',
    'San Andres',
    'San Isidro',
    'Santa Catalina Norte',
    'Santa Catalina Sur'
];

$q = trim($_GET['q'] ?? '');

if (strlen($q) < 1) {
    echo json_encode(['barangays' => []]);
    exit;
}

// Search existing barangays that match the query AND are in the Candelaria list
$placeholders = implode(',', array_fill(0, count($candelariaBrgys), '?'));
$stmt = $pdo->prepare(
    "SELECT id, name FROM barangays WHERE name IN ({$placeholders}) AND name LIKE ? ORDER BY name LIMIT 20"
);
$params = array_merge($candelariaBrgys, ['%' . $q . '%']);
$stmt->execute($params);
$results = $stmt->fetchAll(PDO::FETCH_ASSOC);

// If some Candelaria barangays aren't in DB yet, also suggest them from the hardcoded list
$dbNames = array_column($results, 'name');
foreach ($candelariaBrgys as $brgyName) {
    if (stripos($brgyName, $q) !== false && !in_array($brgyName, $dbNames)) {
        // Insert the missing barangay into DB
        $pdo->prepare("INSERT INTO barangays (name) VALUES (?)")->execute([$brgyName]);
        $newId = $pdo->lastInsertId();
        $results[] = ['id' => $newId, 'name' => $brgyName];
    }
}

// Sort alphabetically
usort($results, fn($a, $b) => strcmp($a['name'], $b['name']));

echo json_encode(['barangays' => $results]);
