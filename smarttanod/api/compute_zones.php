<?php
/**
 * SmartTanod - Compute 4 Zones from GeoJSON
 *
 * Reads candelaria_geo.json, finds the matching barangay by NAME_3,
 * then subdivides the bounding box into a 2×2 grid (4 zones).
 * Zones are PRE-CLIPPED to the barangay boundary using the
 * Sutherland-Hodgman polygon clipping algorithm server-side,
 * so the client renders accurate zone shapes without needing Turf.js.
 */

/**
 * Sutherland-Hodgman polygon clipping algorithm.
 * Clips $subjectPolygon to $clipPolygon.
 * Both polygons are arrays of [lng, lat] pairs (open or closed).
 * Returns the clipped polygon as an array of [lng, lat] pairs (closed).
 */
function sutherlandHodgmanClip($subjectPolygon, $clipPolygon) {
    // Ensure polygons are open (no repeated last point)
    if (count($subjectPolygon) >= 2 &&
        $subjectPolygon[0][0] == $subjectPolygon[count($subjectPolygon)-1][0] &&
        $subjectPolygon[0][1] == $subjectPolygon[count($subjectPolygon)-1][1]) {
        array_pop($subjectPolygon);
    }
    if (count($clipPolygon) >= 2 &&
        $clipPolygon[0][0] == $clipPolygon[count($clipPolygon)-1][0] &&
        $clipPolygon[0][1] == $clipPolygon[count($clipPolygon)-1][1]) {
        array_pop($clipPolygon);
    }

    $output = $subjectPolygon;
    $clipLen = count($clipPolygon);

    for ($i = 0; $i < $clipLen; $i++) {
        if (count($output) === 0) return [];

        $edgeStart = $clipPolygon[$i];
        $edgeEnd   = $clipPolygon[($i + 1) % $clipLen];
        $input     = $output;
        $output    = [];

        $prevPoint = $input[count($input) - 1];
        $prevInside = isInsideEdge($prevPoint, $edgeStart, $edgeEnd);

        foreach ($input as $currPoint) {
            $currInside = isInsideEdge($currPoint, $edgeStart, $edgeEnd);

            if ($currInside) {
                if (!$prevInside) {
                    $output[] = lineIntersect($prevPoint, $currPoint, $edgeStart, $edgeEnd);
                }
                $output[] = $currPoint;
            } elseif ($prevInside) {
                $output[] = lineIntersect($prevPoint, $currPoint, $edgeStart, $edgeEnd);
            }

            $prevPoint = $currPoint;
            $prevInside = $currInside;
        }
    }

    if (count($output) < 3) return [];

    // Close the polygon
    $output[] = $output[0];
    return $output;
}

function isInsideEdge($point, $edgeStart, $edgeEnd) {
    return ($edgeEnd[0] - $edgeStart[0]) * ($point[1] - $edgeStart[1]) -
           ($edgeEnd[1] - $edgeStart[1]) * ($point[0] - $edgeStart[0]) >= 0;
}

function lineIntersect($p1, $p2, $p3, $p4) {
    $x1 = $p1[0]; $y1 = $p1[1];
    $x2 = $p2[0]; $y2 = $p2[1];
    $x3 = $p3[0]; $y3 = $p3[1];
    $x4 = $p4[0]; $y4 = $p4[1];

    $denom = ($x1 - $x2) * ($y3 - $y4) - ($y1 - $y2) * ($x3 - $x4);
    if (abs($denom) < 1e-12) {
        return $p1; // Parallel lines fallback
    }

    $t = (($x1 - $x3) * ($y3 - $y4) - ($y1 - $y3) * ($x3 - $x4)) / $denom;
    return [
        $x1 + $t * ($x2 - $x1),
        $y1 + $t * ($y2 - $y1)
    ];
}

function computeZonesForBarangay($pdo, $barangayId) {
    if (!$barangayId) return false;

    // Load algorithm engine for weighted risk scoring
    require_once __DIR__ . '/algorithms.php';

    // Get barangay name from DB
    $stmt = $pdo->prepare("SELECT name FROM barangays WHERE id = ?");
    $stmt->execute([$barangayId]);
    $brgy = $stmt->fetch();
    if (!$brgy) return false;
    $barangayName = $brgy['name'];

    // Read GeoJSON file
    $geoFile = __DIR__ . '/../candelaria_geo.json';
    if (!file_exists($geoFile)) return false;
    $geoData = json_decode(file_get_contents($geoFile), true);
    if (!$geoData || !isset($geoData['features'])) return false;

    // Find matching feature by NAME_3 (case-insensitive, Quezon only)
    $matchedGeometry = null;
    foreach ($geoData['features'] as $feature) {
        $props = $feature['properties'] ?? [];
        $province = $props['NAME_1'] ?? '';
        $name3 = $props['NAME_3'] ?? '';
        if (stripos($province, 'Quezon') !== false && strcasecmp(trim($name3), trim($barangayName)) === 0) {
            $matchedGeometry = $feature['geometry'] ?? null;
            break;
        }
    }

    if (!$matchedGeometry) return false;

    // Store the boundary_geojson in barangays table
    $pdo->prepare("UPDATE barangays SET boundary_geojson = ? WHERE id = ?")
        ->execute([json_encode($matchedGeometry), $barangayId]);

    // Extract boundary ring (for clipping)
    $type = $matchedGeometry['type'];
    $coords = $matchedGeometry['coordinates'];
    $boundaryRing = [];
    $lngs = [];
    $lats = [];

    if ($type === 'Polygon') {
        $boundaryRing = $coords[0]; // outer ring
        foreach ($coords[0] as $pt) { $lngs[] = $pt[0]; $lats[] = $pt[1]; }
    } elseif ($type === 'MultiPolygon') {
        // Use the largest polygon for clipping
        $maxArea = 0;
        foreach ($coords as $poly) {
            foreach ($poly[0] as $pt) { $lngs[] = $pt[0]; $lats[] = $pt[1]; }
            // Approximate area by bounding box
            $polyLngs = array_column($poly[0], 0);
            $polyLats = array_column($poly[0], 1);
            $area = (max($polyLngs) - min($polyLngs)) * (max($polyLats) - min($polyLats));
            if ($area > $maxArea) {
                $maxArea = $area;
                $boundaryRing = $poly[0];
            }
        }
    }

    if (empty($lngs) || empty($lats) || empty($boundaryRing)) return false;

    $minLng = min($lngs); $maxLng = max($lngs);
    $minLat = min($lats); $maxLat = max($lats);

    // Clear old zones
    $pdo->prepare("DELETE FROM zones WHERE barangay_id = ?")->execute([$barangayId]);

    // 2×2 grid = 4 zones
    $lngStep = ($maxLng - $minLng) / 2;
    $latStep = ($maxLat - $minLat) / 2;

    $zoneNames = [
        'Zone South-West', 'Zone South-East',
        'Zone North-West', 'Zone North-East'
    ];
    $zoneDirections = [
        'South-Western', 'South-Eastern',
        'North-Western', 'North-Eastern'
    ];

    $pdo->beginTransaction();
    try {
        $count = 0;
        for ($r = 0; $r < 2; $r++) {
            for ($c = 0; $c < 2; $c++) {
                $zMinLng = $minLng + ($c * $lngStep);
                $zMaxLng = $zMinLng + $lngStep;
                $zMinLat = $minLat + ($r * $latStep);
                $zMaxLat = $zMinLat + $latStep;

                // Build bounding-box rectangle
                $rect = [
                    [$zMinLng, $zMinLat], [$zMaxLng, $zMinLat],
                    [$zMaxLng, $zMaxLat], [$zMinLng, $zMaxLat],
                    [$zMinLng, $zMinLat]
                ];

                // Clip the rectangle to the barangay boundary (Sutherland-Hodgman)
                $clipped = sutherlandHodgmanClip($rect, $boundaryRing);

                // If clipping produced a valid polygon, use it; otherwise fallback to rectangle
                if (count($clipped) >= 4) {
                    $zoneGeo = json_encode([
                        'type' => 'Polygon',
                        'coordinates' => [$clipped]
                    ]);
                } else {
                    $zoneGeo = json_encode([
                        'type' => 'Polygon',
                        'coordinates' => [$rect]
                    ]);
                }

                $zoneName = $zoneNames[$count] ?? "Zone " . ($count + 1);
                $zoneDir  = $zoneDirections[$count] ?? '';

                // Insert zone first to get its ID
                $pdo->prepare("INSERT INTO zones (barangay_id, name, direction, risk_level, risk_override, geojson, weighted_score, risk_trend) VALUES (?, ?, ?, 'low', NULL, ?, 0, 'stable')")
                    ->execute([$barangayId, $zoneName, $zoneDir, $zoneGeo]);

                $newZoneId = $pdo->lastInsertId();

                // ALGORITHM 1: Weighted Scoring — use last 30 days for initial risk
                $rangeStart30 = date('Y-m-d', strtotime('-30 days'));
                $rangeEnd30   = date('Y-m-d');
                $riskData = weightedRiskScore($pdo, $newZoneId, $rangeStart30, $rangeEnd30);
                $risk = classifyRiskLevel($riskData['score']);

                // Update newly created zone with calculated risk
                $pdo->prepare("UPDATE zones SET risk_level = ?, weighted_score = ? WHERE id = ?")
                    ->execute([$risk, $riskData['score'], $newZoneId]);

                $count++;
            }
        }
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        return false;
    }
}


// Direct API call handler
if (isset($_GET['recompute'], $_GET['barangay_id'])) {
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../helpers.php';
    requireLogin();
    header('Content-Type: application/json');
    $result = computeZonesForBarangay($pdo, (int)$_GET['barangay_id']);
    echo json_encode($result ? ['success' => true] : ['error' => 'Failed to compute zones']);
    exit;
}
