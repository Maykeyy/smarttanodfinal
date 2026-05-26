<?php
/**
 * SmartTanod — Incident Search API
 * Returns JSON results ranked by relevance score.
 * Respects barangay scoping and report type filters.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

header('Content-Type: application/json');

$query = trim($_GET['q'] ?? '');
$reportTypeFilter = $_GET['report_type'] ?? ''; // 'incident', 'blotter', or '' (all)
$limit = min(intval($_GET['limit'] ?? 15), 50);

if (strlen($query) < 1) {
    echo json_encode(['results' => [], 'query' => $query]);
    exit;
}

// ─── Fetch Incidents (barangay-scoped) ───
$where = ["1=1"];
$params = [];

$barangayId = $_SESSION['barangay_id'] ?? 0;
if (!isSuperAdmin() && $barangayId) {
    $where[] = "i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)";
    $params[] = $barangayId;
}

if ($reportTypeFilter === 'incident' || $reportTypeFilter === 'blotter') {
    $where[] = "i.report_type = ?";
    $params[] = $reportTypeFilter;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare(
    "SELECT i.id, i.incident_id, i.title, i.category, i.priority, i.status, i.report_type,
            i.complainant_name, i.respondent_name, i.description,
            DATE_FORMAT(i.incident_date, '%M %d, %Y') as formatted_date,
            z.name as zone_name, b.name as barangay_name
     FROM incidents i
     LEFT JOIN zones z ON i.zone_id = z.id
     LEFT JOIN barangays b ON z.barangay_id = b.id
     WHERE {$whereClause}
     ORDER BY i.created_at DESC
     LIMIT 500"
);
$stmt->execute($params);
$incidentsRaw = $stmt->fetchAll(PDO::FETCH_ASSOC);

// ── Data Privacy: Decrypt fields for search matching ──
$incidents = [];
foreach ($incidentsRaw as $inc) {
    $incidents[] = decryptIncidentFields($inc);
}

if (empty($incidents)) {
    echo json_encode(['results' => [], 'query' => $query]);
    exit;
}

// ═══════════════════════════════════════════
// ALGORITHM 1: Fuzzy Search (Levenshtein)
// ═══════════════════════════════════════════
function fuzzyScore($query, $target) {
    if (empty($target)) return 0;
    $query = strtolower($query);
    $target = strtolower($target);

    // Exact match
    if ($query === $target) return 100;

    // Contains match (high score)
    if (strpos($target, $query) !== false) {
        return 80 + (strlen($query) / strlen($target)) * 20;
    }

    // Levenshtein distance (for short strings)
    if (strlen($query) <= 255 && strlen($target) <= 255) {
        $maxLen = max(strlen($query), strlen($target));
        if ($maxLen === 0) return 0;
        $distance = levenshtein($query, $target);
        $similarity = 1 - ($distance / $maxLen);
        return max(0, $similarity * 60); // Max 60 points for fuzzy match
    }

    return 0;
}

// ═══════════════════════════════════════════
// ALGORITHM 2: Inverted Index (Full-Text)
// ═══════════════════════════════════════════
function buildInvertedIndex($incidents) {
    $index = [];
    foreach ($incidents as $i => $inc) {
        // Tokenize searchable fields
        $text = implode(' ', [
            $inc['incident_id'] ?? '',
            $inc['title'] ?? '',
            $inc['category'] ?? '',
            $inc['complainant_name'] ?? '',
            $inc['respondent_name'] ?? '',
            $inc['description'] ?? '',
            $inc['zone_name'] ?? '',
            $inc['barangay_name'] ?? '',
        ]);

        $tokens = preg_split('/[\s,.\-\/]+/', strtolower($text));
        $tokens = array_filter($tokens, fn($t) => strlen($t) >= 2);

        foreach (array_unique($tokens) as $token) {
            if (!isset($index[$token])) {
                $index[$token] = [];
            }
            $index[$token][] = $i;
        }
    }
    return $index;
}

function fullTextScore($query, $invertedIndex, $totalDocs) {
    $queryTokens = preg_split('/[\s,.\-\/]+/', strtolower($query));
    $queryTokens = array_filter($queryTokens, fn($t) => strlen($t) >= 2);

    if (empty($queryTokens)) return [];

    $scores = [];

    foreach ($queryTokens as $qt) {
        foreach ($invertedIndex as $token => $docIds) {
            // Exact token match
            if ($token === $qt) {
                $idf = log($totalDocs / (1 + count($docIds)));
                foreach ($docIds as $docId) {
                    $scores[$docId] = ($scores[$docId] ?? 0) + (10 * $idf);
                }
            }
            // Prefix match
            elseif (strpos($token, $qt) === 0) {
                $idf = log($totalDocs / (1 + count($docIds)));
                foreach ($docIds as $docId) {
                    $scores[$docId] = ($scores[$docId] ?? 0) + (5 * $idf);
                }
            }
        }
    }

    // Normalize to 0-100 range
    if (!empty($scores)) {
        $maxScore = max($scores);
        if ($maxScore > 0) {
            foreach ($scores as &$s) {
                $s = ($s / $maxScore) * 100;
            }
            unset($s);
        }
    }

    return $scores;
}

// ═══════════════════════════════════════════
// ALGORITHM 3: Trie (Prefix Tree)
// ═══════════════════════════════════════════
class TrieNode {
    public $children = [];
    public $docIds = [];
    public $isEnd = false;
}

function buildTrie($incidents) {
    $root = new TrieNode();

    foreach ($incidents as $i => $inc) {
        // Index key fields as trie entries
        $terms = [
            strtolower($inc['incident_id'] ?? ''),
            strtolower($inc['title'] ?? ''),
            strtolower($inc['category'] ?? ''),
            strtolower($inc['complainant_name'] ?? ''),
            strtolower($inc['respondent_name'] ?? ''),
        ];

        foreach ($terms as $term) {
            if (strlen($term) < 2) continue;

            // Also insert individual words
            $words = preg_split('/[\s,.\-\/]+/', $term);
            $words[] = $term; // Full term too

            foreach ($words as $word) {
                if (strlen($word) < 2) continue;
                $node = $root;
                for ($c = 0; $c < strlen($word) && $c < 50; $c++) {
                    $char = $word[$c];
                    if (!isset($node->children[$char])) {
                        $node->children[$char] = new TrieNode();
                    }
                    $node = $node->children[$char];
                    $node->docIds[$i] = true;
                }
                $node->isEnd = true;
            }
        }
    }

    return $root;
}

function trieSearch($root, $prefix) {
    $prefix = strtolower($prefix);
    $node = $root;

    for ($c = 0; $c < strlen($prefix); $c++) {
        $char = $prefix[$c];
        if (!isset($node->children[$char])) {
            return []; // No match
        }
        $node = $node->children[$char];
    }

    // Return all document IDs at this prefix node
    return array_keys($node->docIds);
}

// ═══════════════════════════════════════════
// COMBINE ALL THREE ALGORITHMS
// ═══════════════════════════════════════════
$invertedIndex = buildInvertedIndex($incidents);
$trie = buildTrie($incidents);

// Full-text scores
$ftScores = fullTextScore($query, $invertedIndex, count($incidents));

// Trie prefix matches
$trieMatches = trieSearch($trie, $query);
$trieSet = array_flip($trieMatches);

// Composite scoring
$compositeScores = [];
$searchableFields = ['incident_id', 'title', 'category', 'complainant_name', 'respondent_name'];

foreach ($incidents as $i => $inc) {
    $score = 0;

    // Algorithm 1: Fuzzy match on each field
    foreach ($searchableFields as $field) {
        $fieldScore = fuzzyScore($query, $inc[$field] ?? '');
        $score += $fieldScore;
    }

    // Algorithm 2: Full-text inverted index score
    if (isset($ftScores[$i])) {
        $score += $ftScores[$i] * 0.5;
    }

    // Algorithm 3: Trie bonus (prefix match)
    if (isset($trieSet[$i])) {
        $score += 30; // Prefix match bonus
    }

    if ($score > 5) { // Minimum relevance threshold
        $compositeScores[$i] = $score;
    }
}

// Sort by composite score descending
arsort($compositeScores);

// Build results
$results = [];
$count = 0;
foreach ($compositeScores as $idx => $score) {
    if ($count >= $limit) break;

    $inc = $incidents[$idx];
    $results[] = [
        'id'              => (int)$inc['id'],
        'incident_id'     => $inc['incident_id'],
        'title'           => $inc['title'] ?? '',
        'category'        => $inc['category'] ?? '',
        'priority'        => $inc['priority'] ?? '',
        'status'          => $inc['status'] ?? '',
        'report_type'     => $inc['report_type'] ?? '',
        'date'            => $inc['formatted_date'] ?? '',
        'zone'            => $inc['zone_name'] ?? '',
        'barangay'        => $inc['barangay_name'] ?? '',
        'complainant'     => $inc['complainant_name'] ?? '',
        'respondent'      => $inc['respondent_name'] ?? '',
        'relevance_score' => round($score, 1),
    ];
    $count++;
}

echo json_encode([
    'results' => $results,
    'query'   => $query,
    'total'   => count($compositeScores),
]);
