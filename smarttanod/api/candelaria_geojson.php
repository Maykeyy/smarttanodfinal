<?php
/**
 * SmartTanod - Candelaria GeoJSON API
 * Serves filtered GeoJSON for Candelaria, Quezon barangays only.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../helpers.php';
requireLogin();

header('Content-Type: application/json');

$file = __DIR__ . '/../candelaria_geo.json';
if (!file_exists($file)) {
    echo json_encode(['error' => 'GeoJSON file not found']);
    exit;
}

$raw = json_decode(file_get_contents($file), true);
if (!$raw || !isset($raw['features'])) {
    echo json_encode(['error' => 'Invalid GeoJSON']);
    exit;
}

// Filter: keep only Quezon province features (exclude Zambales etc.)
$filtered = array_values(array_filter($raw['features'], function($f) {
    $province = $f['properties']['NAME_1'] ?? '';
    return stripos($province, 'Quezon') !== false;
}));

echo json_encode([
    'type' => 'FeatureCollection',
    'features' => $filtered
]);
