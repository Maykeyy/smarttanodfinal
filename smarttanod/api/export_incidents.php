<?php
/**
 * SmartTanod - Incident Export API
 * Generates incident reports as PDF or DOCX files.
 * Accepts the same filter parameters as incidents/index.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

$format = strtolower($_GET['format'] ?? 'pdf');
if (!in_array($format, ['pdf', 'docx'])) {
    http_response_code(400);
    die('Invalid format. Use pdf or docx.');
}

// ─── Rebuild filter query (same logic as incidents/index.php) ───
$filterCategory = $_GET['category'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$filterBarangay = $_GET['barangay'] ?? '';
$filterDateRange = $_GET['date_range'] ?? '';
$search = $_GET['search'] ?? '';
$barangayId = $_SESSION['barangay_id'] ?? 0;
$scopeToBarangay = !isSuperAdmin() && $barangayId;

$where = [];
$params = [];

if ($scopeToBarangay) {
    $where[] = "i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)";
    $params[] = $barangayId;
}
if (isSuperAdmin() && $filterBarangay) {
    $where[] = "i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)";
    $params[] = intval($filterBarangay);
}
if ($filterCategory) {
    $where[] = "i.category = ?";
    $params[] = $filterCategory;
}
if ($filterStatus) {
    $where[] = "i.status = ?";
    $params[] = $filterStatus;
}
if ($filterDateRange === 'weekly') {
    $where[] = "COALESCE(i.incident_date, DATE(i.created_at)) >= DATE_SUB(CURDATE(), INTERVAL (WEEKDAY(CURDATE())) DAY) AND COALESCE(i.incident_date, DATE(i.created_at)) < DATE_ADD(DATE_SUB(CURDATE(), INTERVAL (WEEKDAY(CURDATE())) DAY), INTERVAL 7 DAY)";
} elseif ($filterDateRange === 'monthly') {
    $where[] = "MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = MONTH(CURDATE()) AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = YEAR(CURDATE())";
} elseif ($filterDateRange === 'yearly') {
    $where[] = "YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = YEAR(CURDATE())";
}
if ($search) {
    $where[] = "(i.incident_id LIKE ? OR i.title LIKE ? OR i.description LIKE ? OR i.street LIKE ?)";
    $searchTerm = "%{$search}%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Fetch all matching incidents
$stmt = $pdo->prepare("SELECT i.*, z.name as zone_name, t.name as tanod_name, b.name as barangay_name 
    FROM incidents i 
    LEFT JOIN zones z ON i.zone_id = z.id 
    LEFT JOIN tanods t ON i.assigned_tanod_id = t.id 
    LEFT JOIN barangays b ON z.barangay_id = b.id 
    $whereClause ORDER BY i.created_at DESC");
$stmt->execute($params);
$incidentsRaw = $stmt->fetchAll();

// ── Data Privacy: Decrypt fields for export ──
$incidents = [];
foreach ($incidentsRaw as $inc) {
    $incidents[] = decryptIncidentFields($inc);
}

// Barangay info
$reportBarangayName = 'Municipality of Candelaria';
$reportBarangayLogo = null;
$reportTemplatePath = null;
$effectiveBrgyId = $scopeToBarangay ? $barangayId : ($filterBarangay ? intval($filterBarangay) : 0);

if ($effectiveBrgyId) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path, report_template_path FROM barangays WHERE id = ?");
    $brgyStmt->execute([$effectiveBrgyId]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $reportBarangayName = $brgyInfo['name'];
        if ($brgyInfo['logo_path'] && file_exists(LOGO_DIR . $brgyInfo['logo_path'])) {
            $reportBarangayLogo = LOGO_DIR . $brgyInfo['logo_path'];
        }
        if ($brgyInfo['report_template_path'] && file_exists(TEMPLATE_DIR . $brgyInfo['report_template_path'])) {
            $reportTemplatePath = TEMPLATE_DIR . $brgyInfo['report_template_path'];
        }
    }
}

// Date label
$dateLabel = 'All Time';
if ($filterDateRange === 'weekly') $dateLabel = 'This Week';
elseif ($filterDateRange === 'monthly') $dateLabel = date('F Y');
elseif ($filterDateRange === 'yearly') $dateLabel = 'Year ' . date('Y');

// Summary stats
$totalCount = count($incidents);
$pendingCount = count(array_filter($incidents, fn($i) => $i['status'] === 'Pending'));
$inProgressCount = count(array_filter($incidents, fn($i) => $i['status'] === 'In Progress'));
$resolvedCount = count(array_filter($incidents, fn($i) => $i['status'] === 'Resolved'));
$catCounts = [];
foreach ($incidents as $inc) {
    $cat = $inc['category'] ?? 'Unknown';
    $catCounts[$cat] = ($catCounts[$cat] ?? 0) + 1;
}
arsort($catCounts);
$resRate = $totalCount > 0 ? round(($resolvedCount / $totalCount) * 100, 1) . '%' : '0%';

// ─── Check if custom template is an image (used as letterhead header) ───
$templateIsImage = false;
$templateImageData = '';
$templateImageExt = '';
if ($reportTemplatePath) {
    $tplExt = strtolower(pathinfo($reportTemplatePath, PATHINFO_EXTENSION));
    if (in_array($tplExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
        $templateIsImage = true;
        $templateImageData = file_get_contents($reportTemplatePath);
        $templateImageExt = $tplExt;
    }
}

// ═══════════════════════════════════════════
//  PDF EXPORT
// ═══════════════════════════════════════════
if ($format === 'pdf') {
    $pdfObjects = [];
    $pdfObjCount = 0;

    function pdfAddObj(&$objects, &$count, $content) {
        $count++;
        $objects[$count] = $content;
        return $count;
    }

    function pdfEsc($text) {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text ?? '');
    }

    // Page dimensions (US Letter)
    $pw = 612; $ph = 792;
    $ml = 40; $mr = 40; $mt = 45; $mb = 55;
    $cw = $pw - $ml - $mr;

    // Colors
    $navy = '0.059 0.094 0.165';
    $blue = '0.231 0.510 0.965';
    $gray = '0.588 0.588 0.588';
    $lightGray = '0.941 0.941 0.945';
    $green = '0.133 0.773 0.369';

    // Build page streams
    $pageStreams = [];
    $currentStream = '';
    $curY = $ph - $mt;

    function pdfNewPage(&$pageStreams, &$currentStream, &$curY, $ph, $mt) {
        if ($currentStream !== '') $pageStreams[] = $currentStream;
        $currentStream = '';
        $curY = $ph - $mt;
    }

    function pdfCheckSpace(&$pageStreams, &$currentStream, &$curY, $needed, $ph, $mt, $mb) {
        if ($curY - $needed < $mb) {
            pdfNewPage($pageStreams, $currentStream, $curY, $ph, $mt);
        }
    }

    // ─── Embed logo if available ───
    $logoObjData = '';
    $logoW = 0; $logoH = 0;
    if ($reportBarangayLogo && file_exists($reportBarangayLogo)) {
        $logoObjData = file_get_contents($reportBarangayLogo);
        $imgInfo = @getimagesize($reportBarangayLogo);
        if ($imgInfo) { $logoW = $imgInfo[0]; $logoH = $imgInfo[1]; }
    }

    // ─── Embed template image header if available ───
    $tplImgObjData = '';
    $tplImgW = 0; $tplImgH = 0;
    if ($templateIsImage && $templateImageData) {
        $tplImgObjData = $templateImageData;
        $tplImgInfo = @getimagesize($reportTemplatePath);
        if ($tplImgInfo) { $tplImgW = $tplImgInfo[0]; $tplImgH = $tplImgInfo[1]; }
    }

    // === Page 1: Header ===
    $headerH = 70;

    // Dark header background
    $currentStream .= "{$navy} rg\n";
    $currentStream .= "{$ml} " . ($ph - $mt - $headerH) . " {$cw} {$headerH} re f\n";

    // Title text on header
    $currentStream .= "BT\n1 1 1 rg\n/F2 16 Tf\n";
    $currentStream .= ($ml + 80) . " " . ($ph - $mt - 25) . " Td\n";
    $currentStream .= "(" . pdfEsc($reportBarangayName) . ") Tj\n";
    $currentStream .= "/F1 10 Tf\n0 -15 Td\n";
    $currentStream .= "(Incident Report - " . pdfEsc($dateLabel) . ") Tj\n";
    $currentStream .= "0 -13 Td\n0.8 0.8 0.8 rg\n";
    $currentStream .= "(Generated: " . date('F d, Y g:i A') . ") Tj\n";
    $currentStream .= "ET\n";

    $curY = $ph - $mt - $headerH - 20;

    // ─── Summary Stats Section ───
    $currentStream .= "{$blue} rg\n{$ml} {$curY} {$cw} 20 re f\n";
    $currentStream .= "BT\n1 1 1 rg /F2 10 Tf\n" . ($ml + 8) . " " . ($curY + 5) . " Td\n(SUMMARY) Tj\nET\n";
    $curY -= 30;

    $colW = $cw / 4;
    $statsLabels = ['Total Incidents', 'Pending', 'In Progress', 'Resolved'];
    $statsValues = [$totalCount, $pendingCount, $inProgressCount, $resolvedCount];

    for ($i = 0; $i < 4; $i++) {
        $bx = $ml + ($i * $colW) + 3;
        $bw = $colW - 6;
        $currentStream .= "{$lightGray} rg\n{$bx} " . ($curY - 3) . " {$bw} 35 re f\n";
        $currentStream .= "BT\n{$navy} rg /F2 14 Tf\n" . ($bx + 8) . " " . ($curY + 16) . " Td\n(" . pdfEsc((string)$statsValues[$i]) . ") Tj\nET\n";
        $currentStream .= "BT\n{$gray} rg /F1 7 Tf\n" . ($bx + 8) . " " . ($curY + 4) . " Td\n(" . pdfEsc($statsLabels[$i]) . ") Tj\nET\n";
    }
    $curY -= 48;

    // ─── Category Breakdown ───
    if (!empty($catCounts)) {
        $currentStream .= "BT\n{$navy} rg /F2 10 Tf\n{$ml} {$curY} Td\n(Category Breakdown) Tj\nET\n";
        $curY -= 15;
        $currentStream .= "{$lightGray} rg\n{$ml} " . ($curY - 2) . " {$cw} 14 re f\n";
        $currentStream .= "BT\n{$navy} rg /F2 8 Tf\n" . ($ml + 5) . " " . ($curY + 2) . " Td\n(Category) Tj\n" . ($cw - 60) . " 0 Td\n(Count) Tj\nET\n";
        $curY -= 15;
        foreach ($catCounts as $cat => $cnt) {
            pdfCheckSpace($pageStreams, $currentStream, $curY, 14, $ph, $mt, $mb);
            $currentStream .= "0.85 0.85 0.85 RG\n0.3 w\n{$ml} " . ($curY - 1) . " m " . ($ml + $cw) . " " . ($curY - 1) . " l S\n";
            $currentStream .= "BT\n0.2 0.2 0.2 rg /F1 8 Tf\n" . ($ml + 5) . " " . ($curY + 2) . " Td\n(" . pdfEsc($cat) . ") Tj\n" . ($cw - 60) . " 0 Td\n(" . $cnt . ") Tj\nET\n";
            $curY -= 14;
        }
        $curY -= 10;
    }

    // ─── Incident Table ───
    pdfCheckSpace($pageStreams, $currentStream, $curY, 50, $ph, $mt, $mb);
    $currentStream .= "{$blue} rg\n{$ml} {$curY} {$cw} 20 re f\n";
    $currentStream .= "BT\n1 1 1 rg /F2 10 Tf\n" . ($ml + 8) . " " . ($curY + 5) . " Td\n(INCIDENT DETAILS — " . $totalCount . " Records) Tj\nET\n";
    $curY -= 28;

    // Table header
    $cols = [
        ['label' => 'ID',       'w' => $cw * 0.12],
        ['label' => 'Title',    'w' => $cw * 0.13],
        ['label' => 'Category', 'w' => $cw * 0.11],
        ['label' => 'Barangay', 'w' => $cw * 0.13],
        ['label' => 'Zone',     'w' => $cw * 0.10],
        ['label' => 'Priority', 'w' => $cw * 0.08],
        ['label' => 'Status',   'w' => $cw * 0.09],
        ['label' => 'Assigned', 'w' => $cw * 0.12],
        ['label' => 'Date',     'w' => $cw * 0.12],
    ];

    // Header row
    $currentStream .= "{$lightGray} rg\n{$ml} " . ($curY - 2) . " {$cw} 14 re f\n";
    $cx = $ml + 3;
    $currentStream .= "BT\n{$navy} rg /F2 7 Tf\n";
    foreach ($cols as $col) {
        $currentStream .= "{$cx} " . ($curY + 2) . " Td (" . $col['label'] . ") Tj\n";
        $cx += $col['w'];
    }
    $currentStream .= "ET\n";
    $curY -= 16;

    // Data rows
    foreach ($incidents as $inc) {
        pdfCheckSpace($pageStreams, $currentStream, $curY, 14, $ph, $mt, $mb);
        $currentStream .= "0.9 0.9 0.9 RG\n0.3 w\n{$ml} " . ($curY - 1) . " m " . ($ml + $cw) . " " . ($curY - 1) . " l S\n";
        $cx = $ml + 3;
        $vals = [
            substr($inc['incident_id'] ?? '', 0, 14),
            substr($inc['title'] ?? '-', 0, 14),
            substr($inc['category'] ?? '', 0, 12),
            substr($inc['barangay_name'] ?? '-', 0, 14),
            substr($inc['zone_name'] ?? '-', 0, 12),
            $inc['priority'] ?? '',
            $inc['status'] ?? '',
            substr($inc['tanod_name'] ?? 'Unassigned', 0, 14),
            date('M d, Y', strtotime($inc['incident_date'] ?? $inc['created_at'])),
        ];
        $currentStream .= "BT\n0.2 0.2 0.2 rg /F1 7 Tf\n";
        foreach ($cols as $ci => $col) {
            $currentStream .= "{$cx} " . ($curY + 2) . " Td (" . pdfEsc($vals[$ci]) . ") Tj\n";
            $cx += $col['w'];
        }
        $currentStream .= "ET\n";
        $curY -= 13;
    }

    if (empty($incidents)) {
        $currentStream .= "BT\n{$gray} rg /F1 9 Tf\n" . ($ml + 5) . " {$curY} Td\n(No incidents found.) Tj\nET\n";
    }

    // Finalize
    if ($currentStream !== '') $pageStreams[] = $currentStream;

    // Build PDF objects
    $catObj = pdfAddObj($pdfObjects, $pdfObjCount, "<</Type/Catalog/Pages 2 0 R>>");
    $pagesObj = pdfAddObj($pdfObjects, $pdfObjCount, "PLACEHOLDER");
    $fontObj = pdfAddObj($pdfObjects, $pdfObjCount, "<</Type/Font/Subtype/Type1/BaseFont/Helvetica/Encoding/WinAnsiEncoding>>");
    $fontBoldObj = pdfAddObj($pdfObjects, $pdfObjCount, "<</Type/Font/Subtype/Type1/BaseFont/Helvetica-Bold/Encoding/WinAnsiEncoding>>");

    // Logo image object
    $imgObjNum = 0;
    if ($logoObjData && $logoW > 0) {
        $imgObjNum = pdfAddObj($pdfObjects, $pdfObjCount,
            "<</Type/XObject/Subtype/Image/Width {$logoW}/Height {$logoH}/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length " . strlen($logoObjData) . ">>stream\n{$logoObjData}\nendstream"
        );
    }

    // Template image object (for letterhead)
    $tplImgObjNum = 0;
    if ($tplImgObjData && $tplImgW > 0 && in_array($templateImageExt, ['jpg', 'jpeg'])) {
        $tplImgObjNum = pdfAddObj($pdfObjects, $pdfObjCount,
            "<</Type/XObject/Subtype/Image/Width {$tplImgW}/Height {$tplImgH}/ColorSpace/DeviceRGB/BitsPerComponent 8/Filter/DCTDecode/Length " . strlen($tplImgObjData) . ">>stream\n{$tplImgObjData}\nendstream"
        );
    }

    // Build page objects
    $pageObjNums = [];
    foreach ($pageStreams as $pi => $stream) {
        $pageNum = $pi + 1;
        $totalPages = count($pageStreams);
        $footer = "BT\n0.6 0.6 0.6 rg /F1 7 Tf\n{$ml} 30 Td\n(Generated by SmartTanod - Barangay Incident Monitoring System) Tj\nET\n";
        $footer .= "BT\n0.6 0.6 0.6 rg /F1 7 Tf\n" . ($pw - $mr - 45) . " 30 Td\n(Page {$pageNum} of {$totalPages}) Tj\nET\n";
        $footer .= "0.85 0.85 0.85 RG\n0.5 w\n{$ml} 42 m " . ($pw - $mr) . " 42 l S\n";

        // Logo on first page
        $logoCmd = '';
        if ($pi === 0 && $imgObjNum > 0) {
            $dw = 50; $dh = 50;
            $lx = $ml + 12;
            $ly = $ph - $mt - 10 - $dh;
            $logoCmd = "q\n{$dw} 0 0 {$dh} {$lx} {$ly} cm\n/Img1 Do\nQ\n";
        }

        // Template image as header on first page (above the dark bar)
        $tplCmd = '';
        if ($pi === 0 && $tplImgObjNum > 0) {
            $tplDisplayW = min($cw, 300);
            $tplDisplayH = ($tplImgH / $tplImgW) * $tplDisplayW;
            // Insert above the dark header
            $tplCmd = "q\n{$tplDisplayW} 0 0 {$tplDisplayH} " . ($ml + ($cw - $tplDisplayW) / 2) . " " . ($ph - $mt + 5) . " cm\n/TplImg Do\nQ\n";
        }

        $fullStream = $tplCmd . $logoCmd . $stream . $footer;
        $streamObjNum = pdfAddObj($pdfObjects, $pdfObjCount,
            "<</Length " . strlen($fullStream) . ">>stream\n{$fullStream}\nendstream"
        );

        $resDict = "<</Font<</F1 {$fontObj} 0 R/F2 {$fontBoldObj} 0 R>>";
        if ($pi === 0 && $imgObjNum > 0) $resDict .= "/XObject<</Img1 {$imgObjNum} 0 R";
        if ($pi === 0 && $tplImgObjNum > 0) {
            if ($imgObjNum > 0) $resDict .= "/TplImg {$tplImgObjNum} 0 R>>";
            else $resDict .= "/XObject<</TplImg {$tplImgObjNum} 0 R>>";
        } elseif ($pi === 0 && $imgObjNum > 0) {
            $resDict .= ">>";
        }
        $resDict .= ">>";

        $pageObjNum = pdfAddObj($pdfObjects, $pdfObjCount,
            "<</Type/Page/Parent 2 0 R/MediaBox[0 0 {$pw} {$ph}]/Contents {$streamObjNum} 0 R/Resources{$resDict}>>"
        );
        $pageObjNums[] = $pageObjNum;
    }

    $pageRefs = implode(' ', array_map(fn($n) => "{$n} 0 R", $pageObjNums));
    $pdfObjects[2] = "<</Type/Pages/Kids[{$pageRefs}]/Count " . count($pageObjNums) . ">>";

    // Assemble PDF
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($pdfObjects as $num => $obj) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$obj}\nendobj\n";
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 " . ($pdfObjCount + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= $pdfObjCount; $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<</Size " . ($pdfObjCount + 1) . "/Root 1 0 R>>\nstartxref\n{$xrefOffset}\n%%EOF";

    $filename = 'SmartTanod_Incident_Report_' . date('Y-m-d') . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

// ═══════════════════════════════════════════
//  DOCX EXPORT (using ZipArchive)
// ═══════════════════════════════════════════
if ($format === 'docx') {

    function docxEsc($text) {
        return htmlspecialchars($text ?? '', ENT_XML1, 'UTF-8');
    }

    // Build incident table rows XML
    $tableRows = '';
    foreach ($incidents as $inc) {
        $tableRows .= '<w:tr>';
        $cells = [
            $inc['incident_id'] ?? '',
            $inc['title'] ?? '-',
            $inc['category'] ?? '',
            $inc['barangay_name'] ?? '-',
            $inc['zone_name'] ?? '-',
            $inc['priority'] ?? '',
            $inc['status'] ?? '',
            $inc['tanod_name'] ?? 'Unassigned',
            date('M d, Y', strtotime($inc['incident_date'] ?? $inc['created_at'])),
        ];
        foreach ($cells as $cell) {
            $tableRows .= '<w:tc><w:tcPr><w:tcW w:w="0" w:type="auto"/></w:tcPr>'
                . '<w:p><w:pPr><w:spacing w:after="0"/><w:rPr><w:sz w:val="18"/></w:rPr></w:pPr>'
                . '<w:r><w:rPr><w:sz w:val="18"/></w:rPr><w:t xml:space="preserve">' . docxEsc($cell) . '</w:t></w:r></w:p></w:tc>';
        }
        $tableRows .= '</w:tr>';
    }

    // Category summary text
    $catSummary = '';
    foreach ($catCounts as $cat => $cnt) {
        $catSummary .= docxEsc($cat) . ': ' . $cnt . '    ';
    }

    // Document XML
    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas"
    xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"
    xmlns:o="urn:schemas-microsoft-com:office:office"
    xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"
    xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math"
    xmlns:v="urn:schemas-microsoft-com:vml"
    xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"
    xmlns:w10="urn:schemas-microsoft-com:office:word"
    xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"
    xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml"
    xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup"
    xmlns:wpi="http://schemas.microsoft.com/office/word/2010/wordprocessingInk"
    xmlns:wne="http://schemas.microsoft.com/office/word/2006/wordml"
    xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"
    mc:Ignorable="w14 wp14">
<w:body>

<!-- Report Title -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="100"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="32"/><w:color w:val="1E3A5F"/></w:rPr>
<w:t>' . docxEsc($reportBarangayName) . '</w:t></w:r></w:p>

<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="60"/></w:pPr>
<w:r><w:rPr><w:sz w:val="22"/><w:color w:val="666666"/></w:rPr>
<w:t>Incident Report — ' . docxEsc($dateLabel) . '</w:t></w:r></w:p>

<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="18"/><w:color w:val="999999"/></w:rPr>
<w:t>Generated: ' . date('F d, Y g:i A') . '</w:t></w:r></w:p>

<!-- Horizontal Rule -->
<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="CCCCCC"/></w:pBdr><w:spacing w:after="200"/></w:pPr></w:p>

<!-- Summary Section -->
<w:p><w:pPr><w:spacing w:after="100"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="2563EB"/></w:rPr>
<w:t>SUMMARY</w:t></w:r></w:p>

<w:tbl>
<w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
<w:left w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
<w:bottom w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
<w:right w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
<w:insideH w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
<w:insideV w:val="single" w:sz="4" w:space="0" w:color="DDDDDD"/>
</w:tblBorders></w:tblPr>
<w:tblGrid><w:gridCol w:w="2500"/><w:gridCol w:w="2500"/><w:gridCol w:w="2500"/><w:gridCol w:w="2500"/></w:tblGrid>
<w:tr>
<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="EFF6FF"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="2563EB"/></w:rPr><w:t>' . $totalCount . '</w:t></w:r></w:p><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/></w:rPr><w:t>Total</w:t></w:r></w:p></w:tc>
<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="FEF9C3"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="A16207"/></w:rPr><w:t>' . $pendingCount . '</w:t></w:r></w:p><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/></w:rPr><w:t>Pending</w:t></w:r></w:p></w:tc>
<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="E0F2FE"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="0369A1"/></w:rPr><w:t>' . $inProgressCount . '</w:t></w:r></w:p><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/></w:rPr><w:t>In Progress</w:t></w:r></w:p></w:tc>
<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="DCFCE7"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="15803D"/></w:rPr><w:t>' . $resolvedCount . '</w:t></w:r></w:p><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/></w:rPr><w:t>Resolved</w:t></w:r></w:p></w:tc>
</w:tr>
</w:tbl>

<!-- Category Breakdown -->
<w:p><w:pPr><w:spacing w:before="200" w:after="100"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="1F2937"/></w:rPr>
<w:t>Category Breakdown: </w:t></w:r>
<w:r><w:rPr><w:sz w:val="18"/><w:color w:val="666666"/></w:rPr>
<w:t>' . $catSummary . '</w:t></w:r></w:p>

<!-- Incident Details Section -->
<w:p><w:pPr><w:spacing w:before="200" w:after="100"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="2563EB"/></w:rPr>
<w:t>INCIDENT DETAILS</w:t></w:r></w:p>

<w:tbl>
<w:tblPr><w:tblStyle w:val="TableGrid"/><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideH w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideV w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
</w:tblBorders></w:tblPr>
<w:tblGrid><w:gridCol w:w="1100"/><w:gridCol w:w="1200"/><w:gridCol w:w="1100"/><w:gridCol w:w="1200"/><w:gridCol w:w="1000"/><w:gridCol w:w="800"/><w:gridCol w:w="900"/><w:gridCol w:w="1100"/><w:gridCol w:w="1100"/></w:tblGrid>
<!-- Header Row -->
<w:tr>';

    $headers = ['ID', 'Title', 'Category', 'Barangay', 'Zone', 'Priority', 'Status', 'Assigned', 'Date'];
    foreach ($headers as $hdr) {
        $documentXml .= '<w:tc><w:tcPr><w:shd w:val="clear" w:color="auto" w:fill="1E3A5F"/></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>'
            . '<w:r><w:rPr><w:b/><w:sz w:val="16"/><w:color w:val="FFFFFF"/></w:rPr>'
            . '<w:t>' . $hdr . '</w:t></w:r></w:p></w:tc>';
    }

    $documentXml .= '</w:tr>' . $tableRows . '</w:tbl>

<!-- Footer -->
<w:p><w:pPr><w:spacing w:before="300"/><w:jc w:val="center"/><w:pBdr><w:top w:val="single" w:sz="4" w:space="6" w:color="DDDDDD"/></w:pBdr></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="AAAAAA"/></w:rPr>
<w:t>Generated by SmartTanod — Barangay Incident Monitoring System · ' . date('Y') . '</w:t></w:r></w:p>

<w:sectPr>
<w:pgSz w:w="12240" w:h="15840"/>
<w:pgMar w:top="1200" w:right="1200" w:bottom="1200" w:left="1200" w:header="720" w:footer="720" w:gutter="0"/>
</w:sectPr>
</w:body></w:document>';

    // Content Types
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>
<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>';

    // Relationships
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';

    $wordRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
</Relationships>';

    // Create DOCX (ZIP)
    $tmpFile = tempnam(sys_get_temp_dir(), 'docx_');
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        die('Failed to create DOCX file.');
    }

    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('word/_rels/document.xml.rels', $wordRels);
    $zip->addFromString('word/document.xml', $documentXml);
    $zip->close();

    $docxContent = file_get_contents($tmpFile);
    @unlink($tmpFile);

    $filename = 'SmartTanod_Incident_Report_' . date('Y-m-d') . '.docx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($docxContent));
    echo $docxContent;
    exit;
}
