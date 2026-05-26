<?php
/**
 * SmartTanod - Reports
 * Professional, data-driven report system with enhanced UI and DOCX export.
 * - Barangay-scoped for non-admin users
 * - Admin: view all + barangay filter dropdown
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

$pageTitle = 'Reports';
$admin = isAdmin();

$reportType = $_GET['type'] ?? 'monthly';
$month = intval($_GET['month'] ?? date('n'));
$year = intval($_GET['year'] ?? date('Y'));

$monthStart = sprintf('%04d-%02d-01', $year, $month);
$monthEnd = date('Y-m-t', strtotime($monthStart));
$monthName = date('F', mktime(0, 0, 0, $month, 1, $year));

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Determine effective barangay scope Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$barangayId = $_SESSION['barangay_id'] ?? 0;
$filterBarangayId = 0;

if (isSuperAdmin()) {
    $filterBarangayId = intval($_GET['barangay_id'] ?? 0);
    $effectiveBarangayId = $filterBarangayId;
} else {
    $effectiveBarangayId = $barangayId;
}

// Fetch barangay info
$barangayName = 'Municipality of Candelaria';
$barangayLogo = null;
$barangayLogoUrl = '';
if ($effectiveBarangayId) {
    $stmt = $pdo->prepare("SELECT name, logo_path FROM barangays WHERE id = ?");
    $stmt->execute([$effectiveBarangayId]);
    $brgyRow = $stmt->fetch();
    if ($brgyRow) {
        $barangayName = $brgyRow['name'];
        if ($brgyRow['logo_path']) {
            $barangayLogo = LOGO_DIR . $brgyRow['logo_path'];
            $barangayLogoUrl = APP_URL . '/uploads/logos/' . $brgyRow['logo_path'];
        }
    }
} elseif (!isSuperAdmin() && !empty($_SESSION['barangay_name'])) {
    $barangayName = $_SESSION['barangay_name'];
}

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Helper: build WHERE clause for barangay scoping Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
function brgyIncidentWhere($effectiveBarangayId) {
    if ($effectiveBarangayId) {
        return " AND zone_id IN (SELECT id FROM zones WHERE barangay_id = " . intval($effectiveBarangayId) . ")";
    }
    return "";
}

$brgyFilter = brgyIncidentWhere($effectiveBarangayId);

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Monthly stats Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$totalIncidents = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
$totalIncidents->execute([$monthStart, $monthEnd]);
$totalIncidents = $totalIncidents->fetchColumn();

$resolvedIncidents = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status = 'Resolved' AND COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
$resolvedIncidents->execute([$monthStart, $monthEnd]);
$resolvedIncidents = $resolvedIncidents->fetchColumn();

$pendingIncidents = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status = 'Pending' AND COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
$pendingIncidents->execute([$monthStart, $monthEnd]);
$pendingIncidents = $pendingIncidents->fetchColumn();

$inProgressIncidents = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status = 'In Progress' AND COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
$inProgressIncidents->execute([$monthStart, $monthEnd]);
$inProgressIncidents = $inProgressIncidents->fetchColumn();

$resRate = $totalIncidents > 0 ? round(($resolvedIncidents / $totalIncidents) * 100, 1) : 0;

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Category breakdown Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$categories = $pdo->prepare("SELECT category, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY category ORDER BY cnt DESC");
$categories->execute([$monthStart, $monthEnd]);
$categoryData = $categories->fetchAll();

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Status distribution Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$statusDist = $pdo->prepare("SELECT status, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY status ORDER BY FIELD(status, 'Pending', 'In Progress', 'Resolved')");
$statusDist->execute([$monthStart, $monthEnd]);
$statusDistData = $statusDist->fetchAll();

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Priority breakdown Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$priorityDist = $pdo->prepare("SELECT priority, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY priority ORDER BY FIELD(priority, 'Low', 'Moderate', 'High', 'Urgent')");
$priorityDist->execute([$monthStart, $monthEnd]);
$priorityDistData = $priorityDist->fetchAll();

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Zone risk summary Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
if ($effectiveBarangayId) {
    $zoneRiskSummary = $pdo->prepare("SELECT COALESCE(risk_override, risk_level, 'unknown') as risk, COUNT(*) as cnt FROM zones WHERE barangay_id = ? GROUP BY risk ORDER BY FIELD(risk, 'high', 'moderate', 'low', 'unknown')");
    $zoneRiskSummary->execute([$effectiveBarangayId]);
    $zoneRiskSummary = $zoneRiskSummary->fetchAll();
} else {
    $zoneRiskSummary = $pdo->query("SELECT COALESCE(risk_override, risk_level, 'unknown') as risk, COUNT(*) as cnt FROM zones GROUP BY risk ORDER BY FIELD(risk, 'high', 'moderate', 'low', 'unknown')")->fetchAll();
}

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Tanod performance Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
if ($effectiveBarangayId) {
    $tanodPerf = $pdo->prepare("SELECT t.name,
        COUNT(p.id) as patrol_count,
        (SELECT COUNT(*) FROM incidents i WHERE i.assigned_tanod_id = t.id AND i.status = 'Resolved' AND COALESCE(i.incident_date, DATE(i.created_at)) BETWEEN ? AND ?" . $brgyFilter . ") as resolved_count
        FROM tanods t
        LEFT JOIN patrols p ON t.id = p.tanod_id AND p.date BETWEEN ? AND ?
        WHERE t.barangay_id = ?
        GROUP BY t.id, t.name ORDER BY patrol_count DESC");
    $tanodPerf->execute([$monthStart, $monthEnd, $monthStart, $monthEnd, $effectiveBarangayId]);
} else {
    $tanodPerf = $pdo->prepare("SELECT t.name,
        COUNT(p.id) as patrol_count,
        (SELECT COUNT(*) FROM incidents i WHERE i.assigned_tanod_id = t.id AND i.status = 'Resolved' AND COALESCE(i.incident_date, DATE(i.created_at)) BETWEEN ? AND ?) as resolved_count
        FROM tanods t
        LEFT JOIN patrols p ON t.id = p.tanod_id AND p.date BETWEEN ? AND ?
        GROUP BY t.id, t.name ORDER BY patrol_count DESC");
    $tanodPerf->execute([$monthStart, $monthEnd, $monthStart, $monthEnd]);
}
$tanodPerfData = $tanodPerf->fetchAll();

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Monthly incident trend (daily counts) Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$trendData = $pdo->prepare("SELECT DATE(COALESCE(incident_date, DATE(created_at))) as dt, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY DATE(COALESCE(incident_date, DATE(created_at))) ORDER BY dt");
$trendData->execute([$monthStart, $monthEnd]);
$dailyTrend = $trendData->fetchAll();

// â•â•â• Yearly Report Data â•â•â•
$yearlyData = [];
if ($reportType === 'yearly') {
    $yearStart = "$year-01-01";
    $yearEnd = "$year-12-31 23:59:59";
    $prevYearStart = ($year - 1) . "-01-01";
    $prevYearEnd = ($year - 1) . "-12-31 23:59:59";

    // Monthly totals for the year
    $monthlyTotals = $pdo->prepare("SELECT MONTH(COALESCE(incident_date, DATE(created_at))) as m, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY MONTH(COALESCE(incident_date, DATE(created_at))) ORDER BY m");
    $monthlyTotals->execute([$yearStart, $yearEnd]);
    $yearlyMonthlyData = array_fill(1, 12, 0);
    foreach ($monthlyTotals->fetchAll() as $row) {
        $yearlyMonthlyData[(int)$row['m']] = (int)$row['cnt'];
    }

    // Yearly totals
    $ytStmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
    $ytStmt->execute([$yearStart, $yearEnd]);
    $yearlyTotal = (int)$ytStmt->fetchColumn();

    $yrStmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE status='Resolved' AND COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
    $yrStmt->execute([$yearStart, $yearEnd]);
    $yearlyResolved = (int)$yrStmt->fetchColumn();

    // Previous year total for comparison
    $prevStmt = $pdo->prepare("SELECT COUNT(*) FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter);
    $prevStmt->execute([$prevYearStart, $prevYearEnd]);
    $prevYearTotal = (int)$prevStmt->fetchColumn();

    // Category breakdown for full year
    $ycStmt = $pdo->prepare("SELECT category, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY category ORDER BY cnt DESC");
    $ycStmt->execute([$yearStart, $yearEnd]);
    $yearlyCategoryData = $ycStmt->fetchAll();

    // Priority breakdown for full year
    $ypStmt = $pdo->prepare("SELECT priority, COUNT(*) as cnt FROM incidents WHERE COALESCE(incident_date, DATE(created_at)) BETWEEN ? AND ?" . $brgyFilter . " GROUP BY priority ORDER BY FIELD(priority, 'Low', 'Moderate', 'High', 'Urgent')");
    $ypStmt->execute([$yearStart, $yearEnd]);
    $yearlyPriorityData = $ypStmt->fetchAll();

    $yearlyResRate = $yearlyTotal > 0 ? round(($yearlyResolved / $yearlyTotal) * 100, 1) : 0;
    $yoyChange = $prevYearTotal > 0 ? round((($yearlyTotal - $prevYearTotal) / $prevYearTotal) * 100, 1) : 0;

    $yearlyData = compact('yearlyMonthlyData', 'yearlyTotal', 'yearlyResolved', 'prevYearTotal', 'yearlyResRate', 'yoyChange', 'yearlyCategoryData', 'yearlyPriorityData');
}

// â•â•â• (Predictive Analytics has been moved to Dashboard) â•â•â•

// Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Insights data Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
$topCategory = !empty($categoryData) ? $categoryData[0]['category'] : 'N/A';
$topCategoryCnt = !empty($categoryData) ? $categoryData[0]['cnt'] : 0;
$peakDay = null; $peakDayCnt = 0;
foreach ($dailyTrend as $dt) {
    if ($dt['cnt'] > $peakDayCnt) { $peakDayCnt = $dt['cnt']; $peakDay = $dt['dt']; }
}
$topTanod = null; $topTanodScore = 0;
foreach ($tanodPerfData as $tp) {
    $sc = $tp['patrol_count'] + ($tp['resolved_count'] * 2);
    if ($sc > $topTanodScore) { $topTanodScore = $sc; $topTanod = $tp['name']; }
}

// Get barangays for admin filter
$barangaysList = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $barangaysList = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
}

// Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â
//  DOCX EXPORT Ã¢â‚¬â€ Professional Government-Style
// Ã¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢ÂÃ¢â€¢Â
if (isset($_GET['export']) && $_GET['export'] === 'docx') {

    function docxEsc($text) {
        return htmlspecialchars($text ?? '', ENT_XML1, 'UTF-8');
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Prepare logo for DOCX embedding Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $docxLogoData = null;
    $docxLogoExt = '';
    $docxLogoMime = '';
    $docxLogoCx = 0;
    $docxLogoCy = 0;
    $hasDocxLogo = false;

    if ($barangayLogo && file_exists($barangayLogo)) {
        $imgInfo = @getimagesize($barangayLogo);
        if ($imgInfo) {
            $docxLogoData = file_get_contents($barangayLogo);
            $mime = $imgInfo['mime'] ?? '';
            if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
                $docxLogoExt = 'jpeg'; $docxLogoMime = 'image/jpeg';
            } elseif ($mime === 'image/png') {
                $docxLogoExt = 'png'; $docxLogoMime = 'image/png';
            } else {
                $src = null;
                switch ($mime) {
                    case 'image/gif': $src = @imagecreatefromgif($barangayLogo); break;
                    case 'image/webp': if (function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($barangayLogo); break;
                }
                if ($src) {
                    $w = imagesx($src); $h = imagesy($src);
                    $dst = imagecreatetruecolor($w, $h);
                    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                    imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
                    ob_start(); imagejpeg($dst, null, 90); $docxLogoData = ob_get_clean();
                    imagedestroy($src); imagedestroy($dst);
                    $docxLogoExt = 'jpeg'; $docxLogoMime = 'image/jpeg';
                    $imgInfo[0] = $w; $imgInfo[1] = $h;
                }
            }
            if ($docxLogoData && $docxLogoExt) {
                $hasDocxLogo = true;
                $displaySize = 609600;
                $docxLogoCx = $displaySize; $docxLogoCy = $displaySize;
                if ($imgInfo[0] > 0 && $imgInfo[1] > 0) {
                    $ratio = $imgInfo[0] / $imgInfo[1];
                    if ($ratio > 1) $docxLogoCy = intval($displaySize / $ratio);
                    else $docxLogoCx = intval($displaySize * $ratio);
                }
            }
        }
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Logo DrawingML XML Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $logoDrawingXml = '';
    if ($hasDocxLogo) {
        $logoDrawingXml = '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="40"/></w:pPr>'
            . '<w:r><w:rPr></w:rPr><w:drawing>'
            . '<wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent cx="' . $docxLogoCx . '" cy="' . $docxLogoCy . '"/>'
            . '<wp:docPr id="1" name="Barangay Logo"/>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:nvPicPr><pic:cNvPr id="1" name="logo.' . $docxLogoExt . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="rId2"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $docxLogoCx . '" cy="' . $docxLogoCy . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Letterhead XML Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $brgyLabel = $effectiveBarangayId ? 'Barangay ' . $barangayName : $barangayName;
    $genDate = date('F j, Y');
    $rptTitleMap = ['monthly' => 'MONTHLY SUMMARY REPORT', 'yearly' => 'YEARLY SUMMARY REPORT', 'tanod' => 'TANOD PERFORMANCE REPORT', 'trend' => 'INCIDENT TREND REPORT'];
    $rptTitle = $rptTitleMap[$reportType] ?? 'REPORT';
    $periodText = $reportType === 'yearly' ? 'Year ' . $year : $monthName . ' ' . $year;

    $letterheadXml = $logoDrawingXml
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Republic of the Philippines</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Province of Quezon</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="666666"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Municipality of Candelaria</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="40" w:after="0"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>' . docxEsc($brgyLabel) . '</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="60"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="16"/><w:color w:val="666666"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Office of the Punong Barangay</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:pBdr><w:bottom w:val="double" w:sz="6" w:space="1" w:color="333333"/></w:pBdr><w:spacing w:after="200"/></w:pPr></w:p>'
        . '<w:p><w:pPr><w:jc w:val="right"/><w:spacing w:after="200"/></w:pPr><w:r><w:rPr><w:sz w:val="20"/><w:color w:val="444444"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>' . docxEsc($genDate) . '</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="20"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>' . docxEsc($rptTitle) . '</w:t></w:r></w:p>'
        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="300"/></w:pPr><w:r><w:rPr><w:sz w:val="18"/><w:color w:val="666666"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>' . docxEsc($periodText) . '</w:t></w:r></w:p>';

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Helper: 2-column table row Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    function docxTableRow2($label, $value, $labelBold = true, $headerRow = false) {
        $bgColor = $headerRow ? '3B82F6' : 'F2F2F2';
        $textColor = $headerRow ? 'FFFFFF' : '555555';
        $valColor = $headerRow ? 'FFFFFF' : '222222';
        $boldTag = ($labelBold || $headerRow) ? '<w:b/>' : '';
        $valBold = $headerRow ? '<w:b/>' : '';
        return '<w:tr>'
            . '<w:tc><w:tcPr><w:tcW w:w="4000" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $bgColor . '"/><w:tcBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/></w:tcBorders></w:tcPr><w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr><w:r><w:rPr>' . $boldTag . '<w:sz w:val="18"/><w:color w:val="' . $textColor . '"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>' . docxEsc($label) . '</w:t></w:r></w:p></w:tc>'
            . '<w:tc><w:tcPr><w:tcW w:w="5500" w:type="dxa"/>' . ($headerRow ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $bgColor . '"/>' : '') . '<w:tcBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/></w:tcBorders></w:tcPr><w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr><w:r><w:rPr>' . $valBold . '<w:sz w:val="20"/><w:color w:val="' . $valColor . '"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($value) . '</w:t></w:r></w:p></w:tc>'
            . '</w:tr>';
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Helper: N-column table row Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    function docxTableRowN($cells, $headerRow = false) {
        $bgColor = $headerRow ? '3B82F6' : '';
        $textColor = $headerRow ? 'FFFFFF' : '222222';
        $boldTag = $headerRow ? '<w:b/>' : '';
        $colW = intval(9500 / count($cells));
        $row = '<w:tr>';
        foreach ($cells as $cell) {
            $shdXml = $headerRow ? '<w:shd w:val="clear" w:color="auto" w:fill="' . $bgColor . '"/>' : '';
            $row .= '<w:tc><w:tcPr><w:tcW w:w="' . $colW . '" w:type="dxa"/>' . $shdXml . '<w:tcBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/></w:tcBorders></w:tcPr><w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr><w:r><w:rPr>' . $boldTag . '<w:sz w:val="18"/><w:color w:val="' . $textColor . '"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($cell) . '</w:t></w:r></w:p></w:tc>';
        }
        return $row . '</w:tr>';
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Helper: section header Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    function docxSectionHeader($title) {
        return '<w:p><w:pPr><w:spacing w:before="200" w:after="100"/><w:shd w:val="clear" w:color="auto" w:fill="3B82F6"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="FFFFFF"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">  ' . docxEsc($title) . '</w:t></w:r></w:p>';
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Table wrapper Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $tblStart = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders><w:top w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:left w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:right w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:insideH w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/><w:insideV w:val="single" w:sz="4" w:space="0" w:color="BBBBBB"/></w:tblBorders></w:tblPr>';

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Build report body Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $bodyXml = '';

    if ($reportType === 'monthly') {
        // Summary Stats
        $bodyXml .= docxSectionHeader('SUMMARY STATISTICS');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Metric', 'Value', true, true);
        $bodyXml .= docxTableRow2('Total Incidents', (string)$totalIncidents);
        $bodyXml .= docxTableRow2('Resolved', (string)$resolvedIncidents);
        $bodyXml .= docxTableRow2('Pending', (string)$pendingIncidents);
        $bodyXml .= docxTableRow2('In Progress', (string)$inProgressIncidents);
        $bodyXml .= docxTableRow2('Resolution Rate', $resRate . '%');
        $bodyXml .= '</w:tbl>';

        // Category Breakdown
        $bodyXml .= docxSectionHeader('CATEGORY BREAKDOWN');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Category', 'Count', true, true);
        if (empty($categoryData)) {
            $bodyXml .= docxTableRow2('No incidents recorded.', '-', false);
        } else {
            foreach ($categoryData as $cat) { $bodyXml .= docxTableRow2($cat['category'] ?? 'Unknown', (string)$cat['cnt']); }
        }
        $bodyXml .= '</w:tbl>';

        // Status Distribution
        $bodyXml .= docxSectionHeader('STATUS DISTRIBUTION');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="3166"/><w:gridCol w:w="3167"/><w:gridCol w:w="3167"/></w:tblGrid>';
        $bodyXml .= docxTableRowN(['Status', 'Count', 'Percentage'], true);
        foreach ($statusDistData as $sd) {
            $pct = $totalIncidents > 0 ? round(($sd['cnt'] / $totalIncidents) * 100, 1) : 0;
            $bodyXml .= docxTableRowN([$sd['status'], (string)$sd['cnt'], $pct . '%']);
        }
        $bodyXml .= '</w:tbl>';

        // Priority Breakdown
        $bodyXml .= docxSectionHeader('PRIORITY BREAKDOWN');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Priority', 'Count', true, true);
        foreach ($priorityDistData as $pd) { $bodyXml .= docxTableRow2($pd['priority'], (string)$pd['cnt']); }
        $bodyXml .= '</w:tbl>';

        // Zone Risk Summary
        $bodyXml .= docxSectionHeader('ZONE RISK SUMMARY');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Risk Level', 'Zone Count', true, true);
        foreach ($zoneRiskSummary as $zr) { $bodyXml .= docxTableRow2(ucfirst($zr['risk']) . ' Risk', $zr['cnt'] . ' zone' . ($zr['cnt'] != 1 ? 's' : '')); }
        $bodyXml .= '</w:tbl>';

        // Key Insights
        $insightText = 'In ' . $monthName . ' ' . $year . ', ' . ($effectiveBarangayId ? 'Barangay ' : '') . $barangayName . ' recorded ' . $totalIncidents . ' incidents. ' . $resRate . '% were resolved.';
        $bodyXml .= '<w:p><w:pPr><w:spacing w:before="200" w:after="60"/><w:shd w:val="clear" w:color="auto" w:fill="EFF6FF"/><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="3B82F6"/></w:pBdr></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="18"/><w:color w:val="1E3A5F"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Key Insights</w:t></w:r></w:p>';
        $bodyXml .= '<w:p><w:pPr><w:spacing w:after="40"/><w:shd w:val="clear" w:color="auto" w:fill="EFF6FF"/><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="3B82F6"/></w:pBdr></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="444444"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($insightText) . '</w:t></w:r></w:p>';
        if ($topCategory !== 'N/A') {
            $insightLine2 = 'Top category: ' . $topCategory . ' (' . $topCategoryCnt . ' reports)';
            if ($topTanod) $insightLine2 .= ' | Top tanod: ' . $topTanod . ' (' . $topTanodScore . ' pts)';
            $bodyXml .= '<w:p><w:pPr><w:spacing w:after="100"/><w:shd w:val="clear" w:color="auto" w:fill="EFF6FF"/><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="3B82F6"/></w:pBdr></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="444444"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($insightLine2) . '</w:t></w:r></w:p>';
        }
    }

    if ($reportType === 'tanod') {
        $bodyXml .= docxSectionHeader('TANOD PERFORMANCE');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="1200"/><w:gridCol w:w="3500"/><w:gridCol w:w="1600"/><w:gridCol w:w="1600"/><w:gridCol w:w="1600"/></w:tblGrid>';
        $bodyXml .= docxTableRowN(['Rank', 'Tanod Name', 'Patrols', 'Resolved', 'Score'], true);
        if (empty($tanodPerfData)) {
            $bodyXml .= '<w:tr><w:tc><w:tcPr><w:tcW w:w="9500" w:type="dxa"/><w:gridSpan w:val="5"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="18"/><w:color w:val="888888"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>No tanod data for this period.</w:t></w:r></w:p></w:tc></w:tr>';
        } else {
            $ranked = $tanodPerfData;
            usort($ranked, fn($a, $b) => ($b['patrol_count'] + $b['resolved_count']*2) <=> ($a['patrol_count'] + $a['resolved_count']*2));
            foreach ($ranked as $ri => $tp) {
                $score = $tp['patrol_count'] + ($tp['resolved_count'] * 2);
                $bodyXml .= docxTableRowN([(string)($ri + 1), $tp['name'], (string)$tp['patrol_count'], (string)$tp['resolved_count'], $score . ' pts']);
            }
        }
        $bodyXml .= '</w:tbl>';
    }

    if ($reportType === 'trend') {
        $bodyXml .= docxSectionHeader('DAILY INCIDENT TREND');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="3166"/><w:gridCol w:w="3167"/><w:gridCol w:w="3167"/></w:tblGrid>';
        $bodyXml .= docxTableRowN(['Date', 'Day', 'Incidents'], true);
        if (empty($dailyTrend)) {
            $bodyXml .= '<w:tr><w:tc><w:tcPr><w:tcW w:w="9500" w:type="dxa"/><w:gridSpan w:val="3"/></w:tcPr><w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="18"/><w:color w:val="888888"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>No incidents recorded for this month.</w:t></w:r></w:p></w:tc></w:tr>';
        } else {
            foreach ($dailyTrend as $dt) {
                $bodyXml .= docxTableRowN([date('F j, Y', strtotime($dt['dt'])), date('l', strtotime($dt['dt'])), (string)$dt['cnt']]);
            }
        }
        $bodyXml .= '</w:tbl>';
        if (!empty($dailyTrend)) {
            $totalTrend = array_sum(array_column($dailyTrend, 'cnt'));
            $avgPerDay = count($dailyTrend) > 0 ? round($totalTrend / count($dailyTrend), 1) : 0;
            $summaryText = 'Total: ' . $totalTrend . ' incidents | Avg/Day: ' . $avgPerDay;
            if ($peakDay) $summaryText .= ' | Peak: ' . date('M d', strtotime($peakDay)) . ' (' . $peakDayCnt . ')';
            $bodyXml .= '<w:p><w:pPr><w:spacing w:before="120" w:after="60"/><w:shd w:val="clear" w:color="auto" w:fill="EFF6FF"/><w:pBdr><w:left w:val="single" w:sz="12" w:space="8" w:color="3B82F6"/></w:pBdr></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="18"/><w:color w:val="1E3A5F"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($summaryText) . '</w:t></w:r></w:p>';
        }
    }

    if ($reportType === 'yearly' && !empty($yearlyData)) {
        // Monthly Breakdown
        $bodyXml .= docxSectionHeader('MONTHLY INCIDENT BREAKDOWN');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Month', 'Incidents', true, true);
        $monthNames = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
        foreach ($yearlyData['yearlyMonthlyData'] as $mi => $cnt) {
            $bodyXml .= docxTableRow2($monthNames[$mi], (string)$cnt);
        }
        $bodyXml .= '</w:tbl>';

        // Summary Stats
        $bodyXml .= docxSectionHeader('YEARLY SUMMARY');
        $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
        $bodyXml .= docxTableRow2('Metric', 'Value', true, true);
        $bodyXml .= docxTableRow2('Total Incidents', (string)$yearlyData['yearlyTotal']);
        $bodyXml .= docxTableRow2('Resolved', (string)$yearlyData['yearlyResolved']);
        $bodyXml .= docxTableRow2('Resolution Rate', $yearlyData['yearlyResRate'] . '%');
        $bodyXml .= docxTableRow2('Previous Year Total', (string)$yearlyData['prevYearTotal']);
        $changeSign = $yearlyData['yoyChange'] >= 0 ? '+' : '';
        $bodyXml .= docxTableRow2('Year-over-Year Change', $changeSign . $yearlyData['yoyChange'] . '%');
        $bodyXml .= '</w:tbl>';

        // Category Breakdown
        if (!empty($yearlyData['yearlyCategoryData'])) {
            $bodyXml .= docxSectionHeader('CATEGORY BREAKDOWN');
            $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
            $bodyXml .= docxTableRow2('Category', 'Count', true, true);
            foreach ($yearlyData['yearlyCategoryData'] as $cat) { $bodyXml .= docxTableRow2($cat['category'] ?? 'Unknown', (string)$cat['cnt']); }
            $bodyXml .= '</w:tbl>';
        }

        // Priority Breakdown
        if (!empty($yearlyData['yearlyPriorityData'])) {
            $bodyXml .= docxSectionHeader('PRIORITY BREAKDOWN');
            $bodyXml .= $tblStart . '<w:tblGrid><w:gridCol w:w="4000"/><w:gridCol w:w="5500"/></w:tblGrid>';
            $bodyXml .= docxTableRow2('Priority', 'Count', true, true);
            foreach ($yearlyData['yearlyPriorityData'] as $pd) { $bodyXml .= docxTableRow2($pd['priority'], (string)$pd['cnt']); }
            $bodyXml .= '</w:tbl>';
        }
    }

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Footer Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $footerXml = '<w:p><w:pPr><w:spacing w:before="300"/><w:jc w:val="center"/><w:pBdr><w:top w:val="single" w:sz="4" w:space="6" w:color="DDDDDD"/></w:pBdr></w:pPr><w:r><w:rPr><w:sz w:val="14"/><w:color w:val="AAAAAA"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Generated by SmartTanod Ã¢â‚¬â€ Barangay Incident Monitoring System Ã‚Â· ' . date('Y') . '</w:t></w:r></w:p>';

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Assemble document.xml Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas" xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:m="http://schemas.openxmlformats.org/officeDocument/2006/math" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:w10="urn:schemas-microsoft-com:office:word" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:w14="http://schemas.microsoft.com/office/word/2010/wordml" xmlns:wpg="http://schemas.microsoft.com/office/word/2010/wordprocessingGroup" xmlns:wpi="http://schemas.microsoft.com/office/word/2010/wordprocessingInk" xmlns:wne="http://schemas.microsoft.com/office/word/2006/wordml" xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" mc:Ignorable="w14 wp14">
<w:body>
' . $letterheadXml . $bodyXml . $footerXml . '
<w:sectPr><w:pgSz w:w="12240" w:h="15840"/><w:pgMar w:top="1200" w:right="1200" w:bottom="1200" w:left="1200" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>
</w:body></w:document>';

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Content Types Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>';
    if ($hasDocxLogo) $contentTypes .= '<Default Extension="' . $docxLogoExt . '" ContentType="' . $docxLogoMime . '"/>';
    $contentTypes .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>';

    $wordRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    if ($hasDocxLogo) $wordRels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.' . $docxLogoExt . '"/>';
    $wordRels .= '</Relationships>';

    // Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬ Create DOCX ZIP Ã¢â€â‚¬Ã¢â€â‚¬Ã¢â€â‚¬
    $tmpFile = tempnam(sys_get_temp_dir(), 'docx_');
    $zip = new ZipArchive();
    if ($zip->open($tmpFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { http_response_code(500); die('Failed to create DOCX file.'); }
    $zip->addFromString('[Content_Types].xml', $contentTypes);
    $zip->addFromString('_rels/.rels', $rels);
    $zip->addFromString('word/_rels/document.xml.rels', $wordRels);
    $zip->addFromString('word/document.xml', $documentXml);
    if ($hasDocxLogo && $docxLogoData) $zip->addFromString('word/media/logo.' . $docxLogoExt, $docxLogoData);
    $zip->close();

    $docxContent = file_get_contents($tmpFile);
    @unlink($tmpFile);

    $reportTypeLabel = ['monthly' => 'Monthly_Summary', 'yearly' => 'Yearly_Summary', 'tanod' => 'Tanod_Performance', 'trend' => 'Incident_Trends'][$reportType] ?? 'Report';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="SmartTanod_' . $reportTypeLabel . '_' . $monthName . '_' . $year . '.docx"');
    header('Content-Length: ' . strlen($docxContent));
    echo $docxContent;
    exit;
}


require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<!-- Report Controls -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
    <div class="flex flex-wrap items-end gap-4">
        <?php if ($barangayLogoUrl): ?>
        <img src="<?= h($barangayLogoUrl) ?>" alt="Logo" class="w-12 h-12 rounded-lg object-cover border border-gray-200 flex-shrink-0 hidden sm:block">
        <?php endif; ?>
        <div class="flex-1 min-w-0">
            <h2 class="text-lg font-bold text-dark-900"><?= h($barangayName) ?></h2>
            <p class="text-xs text-dark-400">Report Period: <?= $monthName ?> <?= $year ?> Ã‚Â· Generated <?= date('M d, Y') ?></p>
        </div>
    </div>
    <form method="GET" class="flex flex-wrap gap-3 items-end mt-4 pt-4 border-t border-gray-100">
        <?php if (isSuperAdmin()): ?>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1" data-i18n="th.barangay">Barangay</label>
            <select name="barangay_id" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="" data-i18n="filter.all_barangays">All Barangays</option>
                <?php foreach ($barangaysList as $brgy): ?>
                <option value="<?= $brgy['id'] ?>" <?= $filterBarangayId == $brgy['id'] ? 'selected' : '' ?>><?= h($brgy['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Report Type</label>
            <select name="type" id="reportTypeSelect" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="monthly" <?= $reportType === 'monthly' ? 'selected' : '' ?> data-i18n="report.monthly">Monthly Summary</option>
                <option value="yearly" <?= $reportType === 'yearly' ? 'selected' : '' ?>>Yearly Report</option>
                <option value="tanod" <?= $reportType === 'tanod' ? 'selected' : '' ?> data-i18n="report.tanod">Tanod Performance</option>
                <option value="trend" <?= $reportType === 'trend' ? 'selected' : '' ?> data-i18n="report.trend">Incident Trend</option>
            </select>
        </div>
        <div id="monthSelector">
            <label class="block text-xs font-medium text-gray-600 mb-1">Month</label>
            <select name="month" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?= $m ?>" <?= $m == $month ? 'selected' : '' ?>><?= date('F', mktime(0,0,0,$m,1)) ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Year</label>
            <select name="year" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <?php for ($y = date('Y') - 2; $y <= date('Y') + 1; $y++): ?>
                <option value="<?= $y ?>" <?= $y == $year ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors" data-i18n="btn.generate">Generate</button>
        <button type="button" onclick="openReportPreview()" class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm font-medium hover:bg-emerald-700 transition-colors no-print">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
            Preview
        </button>
    </form>
</div>

<?php if ($reportType === 'monthly'): ?>
<!-- Monthly Summary -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center stat-card relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-blue-400 to-blue-600"></div>
        <div class="w-10 h-10 mx-auto mb-2 rounded-xl bg-blue-50 flex items-center justify-center">
            <svg class="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        </div>
        <p class="text-3xl font-bold text-blue-600"><?= $totalIncidents ?></p>
        <p class="text-sm text-dark-400 mt-1" data-i18n="report.total_incidents">Total Incidents</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center stat-card relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-400 to-emerald-600"></div>
        <div class="w-10 h-10 mx-auto mb-2 rounded-xl bg-emerald-50 flex items-center justify-center">
            <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <p class="text-3xl font-bold text-emerald-600"><?= $resolvedIncidents ?></p>
        <p class="text-sm text-dark-400 mt-1" data-i18n="report.resolved">Resolved</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center stat-card relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-amber-400 to-amber-600"></div>
        <div class="w-10 h-10 mx-auto mb-2 rounded-xl bg-amber-50 flex items-center justify-center">
            <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <p class="text-3xl font-bold text-amber-600"><?= $pendingIncidents ?></p>
        <p class="text-sm text-dark-400 mt-1" data-i18n="report.pending">Pending</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center stat-card relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-indigo-400 to-indigo-600"></div>
        <div class="w-10 h-10 mx-auto mb-2 rounded-xl bg-indigo-50 flex items-center justify-center">
            <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
        </div>
        <p class="text-3xl font-bold text-indigo-600"><?= $resRate ?>%</p>
        <p class="text-sm text-dark-400 mt-1" data-i18n="report.resolution_rate">Resolution Rate</p>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <!-- Category Chart -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="report.by_category">Incidents by Category</h3>
            <span class="text-xs text-dark-400"><?= $monthName ?> <?= $year ?></span>
        </div>
        <div style="position:relative; max-height:280px; display:flex; align-items:center; justify-content:center;">
            <canvas id="categoryChart"></canvas>
        </div>
    </div>

    <!-- Status Distribution -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="report.status_dist">Status Distribution</h3>
            <span class="text-xs text-dark-400"><?= $totalIncidents ?> total</span>
        </div>
        <div style="position:relative; max-height:280px; display:flex; align-items:center; justify-content:center;">
            <canvas id="statusChart"></canvas>
        </div>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <!-- Priority Breakdown -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="report.priority_breakdown">Priority Breakdown</h3>
            <span class="text-xs text-dark-400"><?= $monthName ?> <?= $year ?></span>
        </div>
        <div style="position:relative; max-height:280px;">
            <canvas id="priorityChart"></canvas>
        </div>
    </div>

    <!-- Zone Risk Distribution -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <div class="flex items-center justify-between mb-4">
            <h3 class="text-sm font-semibold text-dark-800" data-i18n="report.zone_risk">Zone Risk Distribution</h3>
            <span class="text-xs text-dark-400"><?= count($zoneRiskSummary) ?> risk levels</span>
        </div>
        <div style="position:relative; max-height:280px;">
            <canvas id="riskChart"></canvas>
        </div>
    </div>
</div>

<!-- Key Insights -->
<div class="bg-gradient-to-r from-blue-50 to-indigo-50 rounded-xl border border-blue-100 shadow-sm p-5 mb-6">
    <div class="flex items-start gap-3">
        <div class="w-8 h-8 bg-blue-100 rounded-lg flex items-center justify-center flex-shrink-0 mt-0.5">
            <svg class="w-4 h-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <div>
            <h3 class="text-sm font-semibold text-dark-800 mb-1" data-i18n="report.key_insights">Key Insights</h3>
            <p class="text-sm text-dark-600 leading-relaxed">
                In <?= $monthName ?> <?= $year ?>, <?= $effectiveBarangayId ? 'Barangay ' : '' ?><?= h($barangayName) ?> recorded <strong><?= $totalIncidents ?></strong> incidents.
                <strong><?= $resRate ?>%</strong> were resolved.
                <?php if ($topCategory !== 'N/A'): ?>
                    The most common category was <strong><?= h($topCategory) ?></strong> with <?= $topCategoryCnt ?> reports.
                <?php endif; ?>
                <?php if ($peakDay): ?>
                    Peak activity was on <strong><?= date('F j', strtotime($peakDay)) ?></strong> (<?= $peakDayCnt ?> incidents).
                <?php endif; ?>
                <?php if ($topTanod): ?>
                    Top tanod: <strong><?= h($topTanod) ?></strong> (<?= $topTanodScore ?> pts).
                <?php endif; ?>
            </p>
        </div>
    </div>
</div>

<script>
const chartColors = {
    palette: ['#6366f1','#ec4899','#f97316','#14b8a6','#8b5cf6','#06b6d4','#f59e0b','#10b981','#ef4444','#3b82f6'],
    risk: { high: '#ef4444', moderate: '#f97316', low: '#22c55e', unknown: '#94a3b8' },
    riskBg: { high: 'rgba(239,68,68,0.15)', moderate: 'rgba(249,115,22,0.15)', low: 'rgba(34,197,94,0.15)', unknown: 'rgba(148,163,184,0.15)' },
    status: { 'Pending': '#f59e0b', 'In Progress': '#3b82f6', 'Resolved': '#22c55e' },
    statusBg: { 'Pending': 'rgba(245,158,11,0.15)', 'In Progress': 'rgba(59,130,246,0.15)', 'Resolved': 'rgba(34,197,94,0.15)' },
    priority: { 'Low': '#94a3b8', 'Moderate': '#f59e0b', 'High': '#f97316', 'Urgent': '#ef4444' }
};

// Category Doughnut
const catLabels = <?= json_encode(array_column($categoryData, 'category')) ?>;
const catData = <?= json_encode(array_map('intval', array_column($categoryData, 'cnt'))) ?>;
const catTotal = catData.reduce((a,b) => a+b, 0);

new Chart(document.getElementById('categoryChart'), {
    type: 'doughnut',
    plugins: [{
        id: 'centerText',
        afterDraw(chart) {
            if (chart.config.type !== 'doughnut') return;
            const { ctx, chartArea: {top, bottom, left, right} } = chart;
            const cx = (left + right) / 2, cy = (top + bottom) / 2;
            ctx.save();
            ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
            ctx.font = 'bold 28px Inter, sans-serif'; ctx.fillStyle = '#1e293b';
            ctx.fillText(catTotal, cx, cy - 8);
            ctx.font = '500 11px Inter, sans-serif'; ctx.fillStyle = '#94a3b8';
            ctx.fillText('Total', cx, cy + 14);
            ctx.restore();
        }
    }],
    data: {
        labels: catLabels,
        datasets: [{ data: catData, backgroundColor: chartColors.palette.slice(0, catLabels.length), borderWidth: 2, borderColor: '#fff', spacing: 2, borderRadius: 4 }]
    },
    options: {
        responsive: true, maintainAspectRatio: true, cutout: '62%',
        animation: { animateRotate: true, duration: 800 },
        plugins: {
            legend: { position: 'bottom', labels: { padding: 14, usePointStyle: true, pointStyle: 'rectRounded', font: { size: 11, family: 'Inter', weight: '500' },
                generateLabels: chart => chart.data.labels.map((l, i) => ({ text: `${l} (${catTotal > 0 ? Math.round(chart.data.datasets[0].data[i]/catTotal*100) : 0}%)`, fillStyle: chart.data.datasets[0].backgroundColor[i], strokeStyle: 'transparent', lineWidth: 0, index: i }))
            }},
            tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10, displayColors: true, boxPadding: 4,
                callbacks: { label: ctx => ` ${ctx.label}: ${ctx.parsed} (${catTotal > 0 ? ((ctx.parsed/catTotal)*100).toFixed(1) : 0}%)` }
            }
        }
    }
});

// Status Doughnut
const statusLabels = <?= json_encode(array_column($statusDistData, 'status')) ?>;
const statusData = <?= json_encode(array_map('intval', array_column($statusDistData, 'cnt'))) ?>;

new Chart(document.getElementById('statusChart'), {
    type: 'doughnut',
    plugins: [{
        id: 'statusCenter',
        afterDraw(chart) {
            const { ctx, chartArea: {top, bottom, left, right} } = chart;
            const cx = (left + right) / 2, cy = (top + bottom) / 2;
            ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'middle';
            ctx.font = 'bold 24px Inter, sans-serif'; ctx.fillStyle = '#22c55e';
            ctx.fillText('<?= $resRate ?>%', cx, cy - 6);
            ctx.font = '500 10px Inter, sans-serif'; ctx.fillStyle = '#94a3b8';
            ctx.fillText('Resolved', cx, cy + 12);
            ctx.restore();
        }
    }],
    data: {
        labels: statusLabels,
        datasets: [{ data: statusData, backgroundColor: statusLabels.map(s => chartColors.status[s] || '#94a3b8'), borderWidth: 2, borderColor: '#fff', spacing: 2, borderRadius: 4 }]
    },
    options: {
        responsive: true, maintainAspectRatio: true, cutout: '65%',
        animation: { duration: 800 },
        plugins: {
            legend: { position: 'bottom', labels: { padding: 14, usePointStyle: true, pointStyle: 'rectRounded', font: { size: 11, family: 'Inter', weight: '500' } } },
            tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10 }
        }
    }
});

// Priority Bar Chart
const prioLabels = <?= json_encode(array_column($priorityDistData, 'priority')) ?>;
const prioData = <?= json_encode(array_map('intval', array_column($priorityDistData, 'cnt'))) ?>;

new Chart(document.getElementById('priorityChart'), {
    type: 'bar',
    data: {
        labels: prioLabels,
        datasets: [{
            label: 'Incidents',
            data: prioData,
            backgroundColor: prioLabels.map(p => chartColors.priority[p] || '#94a3b8'),
            borderColor: prioLabels.map(p => chartColors.priority[p] || '#94a3b8'),
            borderWidth: 1.5, borderRadius: 8, borderSkipped: false, barPercentage: 0.55
        }]
    },
    options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: true,
        animation: { duration: 800 },
        plugins: { legend: { display: false }, tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10 } },
        scales: {
            x: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)' }, border: { display: false } },
            y: { ticks: { font: { size: 12, weight: '500' }, color: '#334155', padding: 8 }, grid: { display: false }, border: { display: false } }
        }
    },
    plugins: [{
        id: 'prioBarLabels',
        afterDatasetsDraw(chart) {
            chart.data.datasets.forEach((ds, di) => {
                chart.getDatasetMeta(di).data.forEach((bar, i) => {
                    if (ds.data[i] > 0) {
                        const { ctx } = chart;
                        ctx.save(); ctx.textAlign = 'left'; ctx.textBaseline = 'middle';
                        ctx.font = 'bold 12px Inter, sans-serif'; ctx.fillStyle = '#334155';
                        ctx.fillText(ds.data[i], bar.x + 8, bar.y);
                        ctx.restore();
                    }
                });
            });
        }
    }]
});

// Zone Risk Bar Chart
const riskLabels = <?= json_encode(array_map(fn($r) => ucfirst($r['risk']) . ' Risk', $zoneRiskSummary)) ?>;
const riskData = <?= json_encode(array_map('intval', array_column($zoneRiskSummary, 'cnt'))) ?>;
const riskKeys = <?= json_encode(array_column($zoneRiskSummary, 'risk')) ?>;

const riskCtx = document.getElementById('riskChart').getContext('2d');
const riskGradients = riskKeys.map(key => {
    const g = riskCtx.createLinearGradient(0, 0, 0, 300);
    g.addColorStop(0, chartColors.risk[key] || chartColors.risk.unknown);
    g.addColorStop(1, chartColors.riskBg[key] || chartColors.riskBg.unknown);
    return g;
});

new Chart(riskCtx, {
    type: 'bar',
    data: {
        labels: riskLabels,
        datasets: [{ label: 'Zones', data: riskData, backgroundColor: riskGradients, borderColor: riskKeys.map(k => chartColors.risk[k] || '#94a3b8'), borderWidth: 1.5, borderRadius: 8, borderSkipped: false, barPercentage: 0.55 }]
    },
    options: {
        responsive: true, maintainAspectRatio: true,
        animation: { duration: 800 }, layout: { padding: { top: 20 } },
        plugins: { legend: { display: false }, tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10, callbacks: { label: ctx => ` ${ctx.parsed.y} zone${ctx.parsed.y !== 1 ? 's' : ''}` } } },
        scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)' }, border: { display: false } },
            x: { ticks: { font: { size: 11, weight: '500' }, color: '#64748b' }, grid: { display: false }, border: { display: false } }
        }
    },
    plugins: [{ id: 'riskBarLabels', afterDatasetsDraw(chart) { chart.data.datasets.forEach((ds, di) => { chart.getDatasetMeta(di).data.forEach((bar, i) => { if (ds.data[i] > 0) { const ctx = chart.ctx; ctx.save(); ctx.textAlign = 'center'; ctx.textBaseline = 'bottom'; ctx.font = 'bold 13px Inter'; ctx.fillStyle = '#334155'; ctx.fillText(ds.data[i], bar.x, bar.y - 6); ctx.restore(); } }); }); } }]
});
</script>
<?php endif; ?>

<?php if ($reportType === 'tanod'): ?>
<!-- Tanod Performance -->
<?php
    $tanodNames = array_column($tanodPerfData, 'name');
    $tanodPatrols = array_column($tanodPerfData, 'patrol_count');
    $tanodResolved = array_column($tanodPerfData, 'resolved_count');
    $tanodScores = array_map(fn($tp) => $tp['patrol_count'] + ($tp['resolved_count'] * 2), $tanodPerfData);
?>

<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
    <div class="flex items-center justify-between mb-4">
        <h3 class="text-sm font-semibold text-dark-800">Tanod Activity Overview</h3>
        <span class="text-xs text-dark-400"><?= $monthName ?> <?= $year ?></span>
    </div>
    <div style="position:relative; min-height:<?= max(180, count($tanodPerfData) * 36) ?>px;">
        <canvas id="tanodChart"></canvas>
    </div>
    <div class="flex items-center justify-center gap-6 mt-4 text-xs">
        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:#6366f1"></span> Patrols</span>
        <span class="flex items-center gap-1.5"><span class="w-3 h-3 rounded-sm" style="background:#10b981"></span> Resolved</span>
    </div>
</div>

<div class="mb-6">
    <?php if (empty($tanodPerfData)): ?>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden mb-6">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-dark-800">Tanod Performance Details</h3>
        </div>
        <div class="px-5 py-8 text-center text-dark-400">No data for this period</div>
    </div>
    <?php else:
        $ranked = $tanodPerfData;
        usort($ranked, fn($a, $b) => ($b['patrol_count'] + $b['resolved_count']*2) <=> ($a['patrol_count'] + $a['resolved_count']*2));
        $top3 = array_slice($ranked, 0, 3);
        $rest = array_slice($ranked, 3);
    ?>
    <!-- Top 3 Performers Card Grid -->
    <div class="mb-6">
        <div class="flex items-center justify-between mb-4 mt-2">
            <h3 class="text-sm font-semibold text-dark-800">Top Performing Tanods</h3>
            <span class="text-xs text-dark-400 text-right">Ranked by points</span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-5">
            <?php foreach ($top3 as $rank => $tp):
                $score = $tp['patrol_count'] + ($tp['resolved_count'] * 2);
                $rankNum = $rank + 1;
                
                // Layout styling for 1st, 2nd, 3rd
                $bgGradient = 'from-gray-50 to-white';
                $borderColor = 'border-gray-200';
                $badgeColor = 'bg-gray-100 text-gray-700 border-gray-300';
                $iconColor = 'text-gray-400';
                $titleColor = 'text-dark-800';
                
                if ($rankNum === 1) {
                    $bgGradient = 'from-amber-50 to-orange-50';
                    $borderColor = 'border-amber-200 shadow-amber-100';
                    $badgeColor = 'bg-amber-100 text-amber-800 border-amber-300';
                    $iconColor = 'text-amber-500';
                    $titleColor = 'text-amber-900';
                } elseif ($rankNum === 2) {
                    $bgGradient = 'from-slate-50 to-gray-100';
                    $borderColor = 'border-slate-300 shadow-slate-100';
                    $badgeColor = 'bg-slate-200 text-slate-800 border-slate-400';
                    $iconColor = 'text-slate-500';
                } elseif ($rankNum === 3) {
                    $bgGradient = 'from-orange-50 to-amber-50/50';
                    $borderColor = 'border-orange-200 shadow-orange-100';
                    $badgeColor = 'bg-orange-100 text-orange-800 border-orange-300';
                    $iconColor = 'text-orange-500';
                }
            ?>
            <div class="relative bg-gradient-to-br <?= $bgGradient ?> rounded-xl border <?= $borderColor ?> shadow-sm p-5 flex flex-col items-center text-center overflow-hidden transition-transform hover:-translate-y-1 hover:shadow-md">
                <?php if ($rankNum === 1): ?>
                    <div class="absolute -top-6 -right-6 w-24 h-24 bg-amber-200 rounded-full blur-2xl opacity-50"></div>
                    <div class="absolute -bottom-6 -left-6 w-24 h-24 bg-orange-200 rounded-full blur-2xl opacity-50"></div>
                <?php endif; ?>
                
                <!-- Rank Badge -->
                <div class="absolute top-3 left-3 px-2 py-0.5 rounded-md border text-[10px] font-bold uppercase tracking-wider <?= $badgeColor ?>">
                    Top <?= $rankNum ?>
                </div>
                
                <!-- Avatar / Icon -->
                <div class="w-16 h-16 rounded-full bg-white border-2 <?= $borderColor ?> shadow-sm flex items-center justify-center mb-3 z-10">
                    <svg class="w-8 h-8 <?= $iconColor ?>" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.5" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path></svg>
                </div>
                
                <!-- Details -->
                <h4 class="text-sm font-bold <?= $titleColor ?> mb-1 z-10"><?= h($tp['name']) ?></h4>
                <div class="flex items-center justify-center gap-4 text-xs mt-2 w-full z-10">
                    <div class="flex flex-col">
                        <span class="text-dark-500">Patrols</span>
                        <span class="font-semibold text-dark-800"><?= $tp['patrol_count'] ?></span>
                    </div>
                    <div class="w-px h-6 bg-gray-200"></div>
                    <div class="flex flex-col">
                        <span class="text-dark-500">Resolved</span>
                        <span class="font-semibold text-dark-800"><?= $tp['resolved_count'] ?></span>
                    </div>
                </div>
                
                <!-- Score -->
                <div class="mt-4 pt-4 border-t border-gray-200/50 w-full z-10">
                    <div class="inline-flex items-center justify-center gap-1.5 px-3 py-1 rounded-full bg-white/80 border <?= $borderColor ?> shadow-sm">
                        <svg class="w-3.5 h-3.5 <?= $iconColor ?>" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M11.3 1.046A1 1 0 0112 2v5h4a1 1 0 01.82 1.573l-7 10A1 1 0 018 18v-5H4a1 1 0 01-.82-1.573l7-10a1 1 0 011.12-.38z" clip-rule="evenodd" /></svg>
                        <span class="font-bold text-dark-900 text-xs"><?= $score ?> pts</span>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (!empty($rest)): ?>
    <!-- Other Tanods Table -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden mb-6">
        <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-dark-800">Other Tanods</h3>
            <span class="text-xs text-dark-400"><?= count($rest) ?> more</span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                        <th class="px-5 py-3 w-16">Rank</th>
                        <th class="px-5 py-3">Tanod Name</th>
                        <th class="px-5 py-3">Patrols Completed</th>
                        <th class="px-5 py-3">Incidents Resolved</th>
                        <th class="px-5 py-3 text-right">Score</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach ($rest as $idx => $tp):
                        $score = $tp['patrol_count'] + ($tp['resolved_count'] * 2);
                        $rankNum = $idx + 4; // Start from 4
                    ?>
                    <tr class="hover:bg-gray-50 transition-colors">
                        <td class="px-5 py-3 font-medium text-dark-400">#<?= $rankNum ?></td>
                        <td class="px-5 py-3 font-medium text-dark-800"><?= h($tp['name']) ?></td>
                        <td class="px-5 py-3 text-dark-700">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-indigo-400"></span><?= $tp['patrol_count'] ?>
                            </span>
                        </td>
                        <td class="px-5 py-3 text-dark-700">
                            <span class="inline-flex items-center gap-1.5">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span><?= $tp['resolved_count'] ?>
                            </span>
                        </td>
                        <td class="px-5 py-3 text-right">
                            <span class="font-bold text-dark-700"><?= $score ?> pts</span>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
new Chart(document.getElementById('tanodChart').getContext('2d'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($tanodNames) ?>,
        datasets: [
            { label: 'Patrols', data: <?= json_encode(array_map('intval', $tanodPatrols)) ?>, backgroundColor: 'rgba(99,102,241,0.75)', borderColor: '#6366f1', borderWidth: 1, borderRadius: 4, borderSkipped: false, barPercentage: 0.7, categoryPercentage: 0.8 },
            { label: 'Resolved', data: <?= json_encode(array_map('intval', $tanodResolved)) ?>, backgroundColor: 'rgba(16,185,129,0.75)', borderColor: '#10b981', borderWidth: 1, borderRadius: 4, borderSkipped: false, barPercentage: 0.7, categoryPercentage: 0.8 }
        ]
    },
    options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        animation: { duration: 800 }, layout: { padding: { right: 20 } },
        plugins: { legend: { display: false }, tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10, displayColors: true, boxPadding: 4 } },
        scales: {
            x: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)' }, border: { display: false } },
            y: { ticks: { font: { size: 11, weight: '500' }, color: '#334155', padding: 8 }, grid: { display: false }, border: { display: false } }
        }
    }
});
</script>
<?php endif; ?>

<?php if ($reportType === 'trend'): ?>
<!-- Incident Trend -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
    <div class="flex items-center justify-between mb-4">
        <h3 class="text-sm font-semibold text-dark-800">Daily Incident Trend</h3>
        <span class="text-xs text-dark-400"><?= $monthName ?> <?= $year ?></span>
    </div>
    <?php if (empty($dailyTrend)): ?>
        <div class="text-center py-12 text-dark-400 text-sm">No incidents recorded for this month.</div>
    <?php else: ?>
    <div style="position:relative; height:300px;">
        <canvas id="trendChart"></canvas>
    </div>
    <?php
        $maxDay = null; $maxCnt = 0; $totalTrend = 0;
        foreach ($dailyTrend as $dt) { $totalTrend += $dt['cnt']; if ($dt['cnt'] > $maxCnt) { $maxCnt = $dt['cnt']; $maxDay = $dt['dt']; } }
        $avgPerDay = count($dailyTrend) > 0 ? round($totalTrend / count($dailyTrend), 1) : 0;
    ?>
    <div class="grid grid-cols-3 gap-4 mt-4 pt-4 border-t border-gray-100">
        <div class="text-center">
            <p class="text-lg font-bold text-dark-800"><?= $totalTrend ?></p>
            <p class="text-xs text-dark-400" data-i18n="report.total_incidents">Total Incidents</p>
        </div>
        <div class="text-center">
            <p class="text-lg font-bold text-dark-800"><?= $avgPerDay ?></p>
            <p class="text-xs text-dark-400">Avg / Day</p>
        </div>
        <div class="text-center">
            <p class="text-lg font-bold text-dark-800"><?= $maxCnt ?></p>
            <p class="text-xs text-dark-400">Peak Day<?= $maxDay ? ' (' . date('M d', strtotime($maxDay)) . ')' : '' ?></p>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if (!empty($dailyTrend)): ?>
<script>
const trendCtx = document.getElementById('trendChart').getContext('2d');
const gradient = trendCtx.createLinearGradient(0, 0, 0, 300);
gradient.addColorStop(0, 'rgba(99,102,241,0.25)');
gradient.addColorStop(0.5, 'rgba(99,102,241,0.08)');
gradient.addColorStop(1, 'rgba(99,102,241,0.01)');

new Chart(trendCtx, {
    type: 'line',
    data: {
        labels: <?= json_encode(array_map(fn($d) => date('M d', strtotime($d['dt'])), $dailyTrend)) ?>,
        datasets: [{
            label: 'Incidents', data: <?= json_encode(array_map('intval', array_column($dailyTrend, 'cnt'))) ?>,
            borderColor: '#6366f1', backgroundColor: gradient, fill: true, tension: 0.35, borderWidth: 2.5,
            pointRadius: 4, pointHoverRadius: 7, pointBackgroundColor: '#fff', pointBorderColor: '#6366f1',
            pointBorderWidth: 2, pointHoverBackgroundColor: '#6366f1', pointHoverBorderColor: '#fff', pointHoverBorderWidth: 3
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        animation: { duration: 1000 }, interaction: { intersect: false, mode: 'index' },
        plugins: {
            legend: { display: false },
            tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 12, displayColors: false,
                callbacks: {
                    title: items => { const d = <?= json_encode(array_column($dailyTrend, 'dt')) ?>; const idx = items[0].dataIndex; return d[idx] ? new Date(d[idx]+'T00:00:00').toLocaleDateString('en-US',{weekday:'long',month:'long',day:'numeric',year:'numeric'}) : items[0].label; },
                    label: ctx => `${ctx.parsed.y} incident${ctx.parsed.y !== 1 ? 's' : ''} reported`
                }
            }
        },
        scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)', borderDash: [4,4] }, border: { display: false } },
            x: { ticks: { font: { size: 10 }, color: '#94a3b8', maxRotation: 45 }, grid: { display: false }, border: { display: false } }
        }
    }
});
</script>
<?php endif; ?>
<?php endif; ?>

<?php if ($reportType === 'yearly' && !empty($yearlyData)):
    extract($yearlyData);
?>
<!-- Yearly Report -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-blue-400 to-blue-600"></div>
        <p class="text-3xl font-bold text-blue-600"><?= $yearlyTotal ?></p>
        <p class="text-sm text-dark-400 mt-1">Total Incidents (<?= $year ?>)</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-emerald-400 to-emerald-600"></div>
        <p class="text-3xl font-bold text-emerald-600"><?= $yearlyResolved ?></p>
        <p class="text-sm text-dark-400 mt-1">Resolved (<?= $yearlyResRate ?>%)</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r from-gray-400 to-gray-600"></div>
        <p class="text-3xl font-bold text-gray-600"><?= $prevYearTotal ?></p>
        <p class="text-sm text-dark-400 mt-1">Previous Year (<?= $year - 1 ?>)</p>
    </div>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 text-center relative overflow-hidden">
        <div class="absolute top-0 left-0 right-0 h-1 bg-gradient-to-r <?= $yoyChange > 0 ? 'from-red-400 to-red-600' : ($yoyChange < 0 ? 'from-green-400 to-green-600' : 'from-gray-400 to-gray-600') ?>"></div>
        <p class="text-3xl font-bold <?= $yoyChange > 0 ? 'text-red-600' : ($yoyChange < 0 ? 'text-green-600' : 'text-gray-600') ?>"><?= ($yoyChange > 0 ? '+' : '') . $yoyChange ?>%</p>
        <p class="text-sm text-dark-400 mt-1">Year-over-Year Change</p>
    </div>
</div>

<!-- Monthly Trend Bar Chart -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
    <h3 class="text-sm font-semibold text-dark-800 mb-4">Monthly Incidents â€” <?= $year ?></h3>
    <div style="position:relative; height:300px;">
        <canvas id="yearlyChart"></canvas>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <!-- Category Breakdown -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <h3 class="text-sm font-semibold text-dark-800 mb-3">Category Breakdown</h3>
        <?php if (empty($yearlyCategoryData)): ?>
            <p class="text-center text-sm text-dark-400 py-6">No data for this year.</p>
        <?php else: ?>
        <div class="space-y-2">
            <?php foreach ($yearlyCategoryData as $cat):
                $pct = $yearlyTotal > 0 ? round(($cat['cnt'] / $yearlyTotal) * 100, 1) : 0;
            ?>
            <div class="flex items-center gap-3">
                <span class="text-xs text-dark-600 w-28 truncate"><?= h($cat['category']) ?></span>
                <div class="flex-1 bg-gray-100 rounded-full h-2.5 overflow-hidden">
                    <div class="bg-blue-500 h-2.5 rounded-full transition-all" style="width:<?= $pct ?>%"></div>
                </div>
                <span class="text-xs text-dark-500 font-medium w-12 text-right"><?= $cat['cnt'] ?></span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Priority Distribution -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
        <h3 class="text-sm font-semibold text-dark-800 mb-3">Priority Distribution</h3>
        <?php if (empty($yearlyPriorityData)): ?>
            <p class="text-center text-sm text-dark-400 py-6">No data for this year.</p>
        <?php else: ?>
        <div class="space-y-3">
            <?php
            $priorityColors = ['Low' => 'bg-green-500', 'Moderate' => 'bg-amber-500', 'High' => 'bg-orange-500', 'Urgent' => 'bg-red-500'];
            foreach ($yearlyPriorityData as $p):
                $pct = $yearlyTotal > 0 ? round(($p['cnt'] / $yearlyTotal) * 100, 1) : 0;
                $color = $priorityColors[$p['priority']] ?? 'bg-gray-400';
            ?>
            <div class="flex items-center gap-3">
                <span class="text-xs text-dark-600 w-20"><?= h($p['priority']) ?></span>
                <div class="flex-1 bg-gray-100 rounded-full h-2.5 overflow-hidden">
                    <div class="<?= $color ?> h-2.5 rounded-full" style="width:<?= $pct ?>%"></div>
                </div>
                <span class="text-xs text-dark-500 font-medium w-16 text-right"><?= $p['cnt'] ?> (<?= $pct ?>%)</span>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
new Chart(document.getElementById('yearlyChart').getContext('2d'), {
    type: 'bar',
    data: {
        labels: ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'],
        datasets: [{
            label: 'Incidents',
            data: <?= json_encode(array_values($yearlyMonthlyData)) ?>,
            backgroundColor: 'rgba(99,102,241,0.75)',
            borderColor: '#6366f1',
            borderWidth: 1,
            borderRadius: 6,
            borderSkipped: false,
            barPercentage: 0.65
        }]
    },
    options: {
        responsive: true, maintainAspectRatio: false,
        animation: { duration: 800 },
        plugins: { legend: { display: false }, tooltip: { backgroundColor: 'rgba(15,23,42,0.92)', cornerRadius: 8, padding: 10 } },
        scales: {
            y: { beginAtZero: true, ticks: { stepSize: 1, font: { size: 11 }, color: '#94a3b8' }, grid: { color: 'rgba(148,163,184,0.12)' }, border: { display: false } },
            x: { ticks: { font: { size: 11 }, color: '#94a3b8' }, grid: { display: false }, border: { display: false } }
        }
    }
});
</script>
<?php endif; ?>



<!-- Month Selector Toggle Script -->
<script>
(function() {
    const typeSelect = document.getElementById('reportTypeSelect');
    const monthSel = document.getElementById('monthSelector');
    if (!typeSelect || !monthSel) return;
    function toggleMonth() {
        const val = typeSelect.value;
        monthSel.style.display = (val === 'yearly') ? 'none' : '';
    }
    toggleMonth();
    typeSelect.addEventListener('change', toggleMonth);
})();
</script>

<!-- Report Preview Modal -->
<div id="reportPreviewModal" class="fixed inset-0 z-[9999] hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" onclick="closeReportPreview()"></div>
    <div class="absolute inset-4 sm:inset-8 lg:inset-12 bg-white rounded-2xl shadow-2xl flex flex-col overflow-hidden z-10">
        <!-- Modal Header -->
        <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 bg-gray-50 no-print">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-emerald-100 rounded-xl flex items-center justify-center">
                    <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                </div>
                <div>
                    <h3 class="text-lg font-semibold text-gray-800">Report Preview</h3>
                    <p class="text-xs text-gray-500"><?= h($barangayName) ?> · <?= $reportType === 'yearly' ? 'Year ' . $year : $monthName . ' ' . $year ?></p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button onclick="printReportPreview()" class="inline-flex items-center gap-2 px-4 py-2 bg-gray-700 text-white rounded-lg text-sm font-medium hover:bg-gray-800 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                    Print
                </button>
                <a href="?type=<?= $reportType ?>&month=<?= $month ?>&year=<?= $year ?><?= isSuperAdmin() && $filterBarangayId ? '&barangay_id=' . $filterBarangayId : '' ?>&export=docx"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    Export DOCX
                </a>
                <button onclick="closeReportPreview()" class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>
        <!-- Modal Body — Formal Government-Style Report -->
        <div class="flex-1 overflow-y-auto p-6 bg-gray-100" id="reportPreviewBody">
            <div class="max-w-[750px] mx-auto bg-white shadow-lg border border-gray-200 printable-report" style="padding: 56px 64px; font-family: 'Times New Roman', serif; min-height: 900px;">

                <!-- Letterhead -->
                <div class="flex items-start gap-3 mb-1">
                    <?php if ($barangayLogoUrl): ?>
                    <img src="<?= h($barangayLogoUrl) ?>" alt="Logo" class="w-16 h-16 rounded object-cover border border-gray-200 flex-shrink-0">
                    <?php else: ?>
                    <div class="w-16 h-16 bg-gray-100 rounded flex items-center justify-center flex-shrink-0">
                        <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                    </div>
                    <?php endif; ?>
                    <div class="text-center flex-1">
                        <p class="text-xs text-gray-500 tracking-wider">Republic of the Philippines</p>
                        <p class="text-xs text-gray-500">Province of Quezon</p>
                        <p class="text-xs text-gray-500">Municipality of Candelaria</p>
                        <p class="text-sm font-bold text-gray-900 mt-1"><?= $effectiveBarangayId ? 'Barangay ' . h($barangayName) : h($barangayName) ?></p>
                        <p class="text-xs text-gray-500 italic">Office of the Punong Barangay</p>
                    </div>
                </div>

                <!-- Divider -->
                <div class="border-t-2 border-b border-gray-800 mt-3 mb-5" style="border-bottom-width: 1px; border-bottom-color: #555; padding-top: 2px;"></div>

                <!-- Date -->
                <p class="text-right text-sm text-gray-700 mb-5"><?= date('F j, Y') ?></p>

                <!-- Title -->
                <?php
                    $previewTitleMap = ['monthly' => 'MONTHLY SUMMARY REPORT', 'yearly' => 'YEARLY SUMMARY REPORT', 'tanod' => 'TANOD PERFORMANCE REPORT', 'trend' => 'INCIDENT TREND REPORT'];
                    $previewTitle = $previewTitleMap[$reportType] ?? 'REPORT';
                    $previewPeriod = $reportType === 'yearly' ? 'Year ' . $year : $monthName . ' ' . $year;
                ?>
                <h1 class="text-center text-lg font-bold text-gray-900 mb-0 tracking-wide"><?= $previewTitle ?></h1>
                <p class="text-center text-xs text-gray-500 mb-6"><?= $previewPeriod ?></p>

                <!-- Report Content -->
                <?php if ($reportType === 'monthly'): ?>
                <!-- Summary Stats -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Summary Statistics</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Metric</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Value</th></tr></thead>
                        <tbody>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Total Incidents</td><td class="px-3 py-1.5 text-gray-800"><?= $totalIncidents ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Resolved</td><td class="px-3 py-1.5 text-gray-800"><?= $resolvedIncidents ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Pending</td><td class="px-3 py-1.5 text-gray-800"><?= $pendingIncidents ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">In Progress</td><td class="px-3 py-1.5 text-gray-800"><?= $inProgressIncidents ?></td></tr>
                            <tr><td class="px-3 py-1.5 font-medium text-gray-600">Resolution Rate</td><td class="px-3 py-1.5 text-gray-800 font-semibold"><?= $resRate ?>%</td></tr>
                        </tbody>
                    </table>
                </div>
                <!-- Category Breakdown -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Category Breakdown</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Category</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Count</th></tr></thead>
                        <tbody>
                            <?php if (empty($categoryData)): ?>
                            <tr><td colspan="2" class="px-3 py-2 text-center text-gray-400 italic">No incidents recorded</td></tr>
                            <?php else: foreach ($categoryData as $cat): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= h($cat['category'] ?? 'Unknown') ?></td><td class="px-3 py-1.5 text-gray-800"><?= $cat['cnt'] ?></td></tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
                <!-- Status Distribution -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Status Distribution</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Status</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Count</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">%</th></tr></thead>
                        <tbody>
                            <?php foreach ($statusDistData as $sd): $pct = $totalIncidents > 0 ? round(($sd['cnt']/$totalIncidents)*100,1) : 0; ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= h($sd['status']) ?></td><td class="px-3 py-1.5 text-gray-800"><?= $sd['cnt'] ?></td><td class="px-3 py-1.5 text-gray-800"><?= $pct ?>%</td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <!-- Priority Breakdown -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Priority Breakdown</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Priority</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Count</th></tr></thead>
                        <tbody>
                            <?php foreach ($priorityDistData as $pd): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= h($pd['priority']) ?></td><td class="px-3 py-1.5 text-gray-800"><?= $pd['cnt'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <!-- Zone Risk Summary -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Zone Risk Summary</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Risk Level</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Zone Count</th></tr></thead>
                        <tbody>
                            <?php foreach ($zoneRiskSummary as $zr): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= ucfirst(h($zr['risk'])) ?> Risk</td><td class="px-3 py-1.5 text-gray-800"><?= $zr['cnt'] ?> zone<?= $zr['cnt'] != 1 ? 's' : '' ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <!-- Key Insights -->
                <div class="bg-blue-50 border-l-4 border-blue-500 px-4 py-3 rounded-r mb-5">
                    <p class="text-sm font-bold text-blue-900 mb-1">Key Insights</p>
                    <p class="text-xs text-gray-700">In <?= $monthName ?> <?= $year ?>, <?= $effectiveBarangayId ? 'Barangay ' : '' ?><?= h($barangayName) ?> recorded <?= $totalIncidents ?> incidents. <?= $resRate ?>% were resolved.</p>
                    <?php if ($topCategory !== 'N/A'): ?>
                    <p class="text-xs text-gray-700 mt-1">Top category: <?= h($topCategory) ?> (<?= $topCategoryCnt ?> reports)<?= $topTanod ? ' | Top tanod: ' . h($topTanod) . ' (' . $topTanodScore . ' pts)' : '' ?></p>
                    <?php endif; ?>
                </div>

                <?php elseif ($reportType === 'yearly' && !empty($yearlyData)): ?>
                <!-- Yearly: Monthly Breakdown -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Monthly Incident Breakdown</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Month</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Incidents</th></tr></thead>
                        <tbody>
                            <?php $monthNames = ['','January','February','March','April','May','June','July','August','September','October','November','December'];
                            foreach ($yearlyData['yearlyMonthlyData'] as $mi => $cnt): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= $monthNames[$mi] ?></td><td class="px-3 py-1.5 text-gray-800"><?= $cnt ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <!-- Yearly Summary -->
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Yearly Summary</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Metric</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Value</th></tr></thead>
                        <tbody>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Total Incidents</td><td class="px-3 py-1.5 text-gray-800"><?= $yearlyData['yearlyTotal'] ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Resolved</td><td class="px-3 py-1.5 text-gray-800"><?= $yearlyData['yearlyResolved'] ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Resolution Rate</td><td class="px-3 py-1.5 text-gray-800"><?= $yearlyData['yearlyResRate'] ?>%</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 font-medium text-gray-600">Previous Year Total</td><td class="px-3 py-1.5 text-gray-800"><?= $yearlyData['prevYearTotal'] ?></td></tr>
                            <?php $sign = $yearlyData['yoyChange'] >= 0 ? '+' : ''; ?>
                            <tr><td class="px-3 py-1.5 font-medium text-gray-600">Year-over-Year Change</td><td class="px-3 py-1.5 text-gray-800 font-semibold"><?= $sign . $yearlyData['yoyChange'] ?>%</td></tr>
                        </tbody>
                    </table>
                </div>
                <?php if (!empty($yearlyData['yearlyCategoryData'])): ?>
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Category Breakdown</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Category</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Count</th></tr></thead>
                        <tbody>
                            <?php foreach ($yearlyData['yearlyCategoryData'] as $cat): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= h($cat['category'] ?? 'Unknown') ?></td><td class="px-3 py-1.5 text-gray-800"><?= $cat['cnt'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
                <?php if (!empty($yearlyData['yearlyPriorityData'])): ?>
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Priority Breakdown</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300 w-2/5">Priority</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Count</th></tr></thead>
                        <tbody>
                            <?php foreach ($yearlyData['yearlyPriorityData'] as $pd): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= h($pd['priority']) ?></td><td class="px-3 py-1.5 text-gray-800"><?= $pd['cnt'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>

                <?php elseif ($reportType === 'tanod'): ?>
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Tanod Performance</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Rank</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Name</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Patrols</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Resolved</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Score</th></tr></thead>
                        <tbody>
                            <?php if (empty($tanodPerfData)): ?>
                            <tr><td colspan="5" class="px-3 py-2 text-center text-gray-400 italic">No tanod data for this period.</td></tr>
                            <?php else:
                            $ranked = $tanodPerfData;
                            usort($ranked, fn($a, $b) => ($b['patrol_count'] + $b['resolved_count']*2) <=> ($a['patrol_count'] + $a['resolved_count']*2));
                            foreach ($ranked as $ri => $tp): $score = $tp['patrol_count'] + ($tp['resolved_count'] * 2); ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= $ri + 1 ?></td><td class="px-3 py-1.5 text-gray-800 font-medium"><?= h($tp['name']) ?></td><td class="px-3 py-1.5 text-gray-700"><?= $tp['patrol_count'] ?></td><td class="px-3 py-1.5 text-gray-700"><?= $tp['resolved_count'] ?></td><td class="px-3 py-1.5 text-gray-800 font-semibold"><?= $score ?> pts</td></tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php elseif ($reportType === 'trend'): ?>
                <div class="mb-5">
                    <div class="bg-blue-600 text-white text-xs font-bold px-3 py-1.5 uppercase tracking-wide rounded-t">Daily Incident Trend</div>
                    <table class="w-full text-sm border border-gray-300">
                        <thead><tr><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Date</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Day</th><th class="px-3 py-2 text-left bg-gray-50 font-semibold text-gray-700 border-b border-gray-300">Incidents</th></tr></thead>
                        <tbody>
                            <?php if (empty($dailyTrend)): ?>
                            <tr><td colspan="3" class="px-3 py-2 text-center text-gray-400 italic">No incidents recorded for this month.</td></tr>
                            <?php else: foreach ($dailyTrend as $dt): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-1.5 text-gray-700"><?= date('F j, Y', strtotime($dt['dt'])) ?></td><td class="px-3 py-1.5 text-gray-700"><?= date('l', strtotime($dt['dt'])) ?></td><td class="px-3 py-1.5 text-gray-800"><?= $dt['cnt'] ?></td></tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (!empty($dailyTrend)):
                    $trendTotal = array_sum(array_column($dailyTrend, 'cnt'));
                    $avgDay = count($dailyTrend) > 0 ? round($trendTotal / count($dailyTrend), 1) : 0;
                ?>
                <div class="bg-blue-50 border-l-4 border-blue-500 px-4 py-3 rounded-r mb-5">
                    <p class="text-xs text-gray-700">Total: <?= $trendTotal ?> incidents | Avg/Day: <?= $avgDay ?><?= $peakDay ? ' | Peak: ' . date('M d', strtotime($peakDay)) . ' (' . $peakDayCnt . ')' : '' ?></p>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <!-- Footer -->
                <div class="border-t border-gray-200 pt-2 mt-8 text-center">
                    <p class="text-[9px] text-gray-400">Generated by SmartTanod — Barangay Incident Monitoring System · <?= date('Y') ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Print CSS -->
<style>
@media print {
    /* Hide everything except the printable report */
    body * { visibility: hidden !important; }
    .printable-report, .printable-report * { visibility: visible !important; }
    .printable-report {
        position: absolute !important;
        left: 0 !important; top: 0 !important;
        width: 100% !important;
        max-width: 100% !important;
        margin: 0 !important;
        padding: 40px 50px !important;
        border: none !important;
        box-shadow: none !important;
        background: white !important;
    }
    #reportPreviewBody {
        overflow: visible !important;
        padding: 0 !important;
        background: white !important;
    }
    #reportPreviewModal {
        position: absolute !important;
        inset: 0 !important;
        background: white !important;
    }
    #reportPreviewModal > div:first-child { display: none !important; } /* backdrop */
    #reportPreviewModal > div:last-child {
        position: absolute !important;
        inset: 0 !important;
        border-radius: 0 !important;
        box-shadow: none !important;
    }
    .no-print, header, nav, .sidebar, #sidebar, .bg-black\/50 { display: none !important; }
    @page { margin: 15mm; size: A4; }
    table { page-break-inside: auto; }
    tr { page-break-inside: avoid; }
}
</style>

<script>
function openReportPreview(autoPrint) {
    document.getElementById('reportPreviewModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    if (autoPrint) {
        setTimeout(function() { printReportPreview(); }, 300);
    }
}
function closeReportPreview() {
    document.getElementById('reportPreviewModal').classList.add('hidden');
    document.body.style.overflow = '';
}
function printReportPreview() {
    const content = document.getElementById('reportPreviewBody').innerHTML;
    let frame = document.getElementById('smarttanod-report-print-frame');
    if (!frame) {
        frame = document.createElement('iframe');
        frame.id = 'smarttanod-report-print-frame';
        frame.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:0;height:0;border:none;';
        document.body.appendChild(frame);
    }
    const doc = frame.contentDocument || frame.contentWindow.document;
    doc.open();
    doc.write('<!DOCTYPE html><html><head><title>SmartTanod - Report Print</title>');
    doc.write('<style>');
    doc.write('@page { margin: 15mm; size: A4; }');
    doc.write('body { margin: 0; padding: 0; font-family: "Times New Roman", serif; background: white; color: black; }');
    doc.write('* { box-sizing: border-box; }');
    doc.write('.max-w-\\[750px\\] { max-width: 100% !important; margin: 0; border: none; box-shadow: none; }');
    doc.write('table { width: 100%; border-collapse: collapse; margin-bottom: 20px; page-break-inside: auto; }');
    doc.write('tr { page-break-inside: avoid; }');
    doc.write('th, td { border: 1px solid #d1d5db; padding: 6px 12px; text-align: left; }');
    doc.write('th { background-color: #f9fafb !important; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }');
    doc.write('.bg-blue-600 { background-color: #2563eb !important; color: white !important; font-weight: bold; text-transform: uppercase; padding: 6px 12px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }');
    doc.write('.bg-blue-50 { background-color: #eff6ff !important; border-left: 4px solid #3b82f6 !important; padding: 12px 16px; margin-bottom: 20px; -webkit-print-color-adjust: exact; print-color-adjust: exact; }');
    doc.write('.flex { display: flex; } .items-start { align-items: flex-start; } .gap-3 { gap: 12px; } .mb-1 { margin-bottom: 4px; }');
    doc.write('.text-center { text-align: center; } .flex-1 { flex: 1; }');
    doc.write('.text-xs { font-size: 12px; } .text-sm { font-size: 14px; } .text-lg { font-size: 18px; }');
    doc.write('.text-gray-500 { color: #6b7280; } .text-gray-700 { color: #374151; } .text-gray-800 { color: #1f2937; } .text-gray-900 { color: #111827; }');
    doc.write('.font-bold { font-weight: 700; } .font-semibold { font-weight: 600; } .font-medium { font-weight: 500; }');
    doc.write('.italic { font-style: italic; } .tracking-wider { letter-spacing: 0.05em; } .tracking-wide { letter-spacing: 0.025em; }');
    doc.write('.mt-1 { margin-top: 4px; } .mt-3 { margin-top: 12px; } .mt-8 { margin-top: 32px; }');
    doc.write('.mb-5 { margin-bottom: 20px; } .mb-6 { margin-bottom: 24px; }');
    doc.write('.border-t-2 { border-top-width: 2px; } .border-b { border-bottom-width: 1px; } .border-gray-800 { border-color: #1f2937; }');
    doc.write('.border-t { border-top-width: 1px; } .border-gray-200 { border-color: #e5e7eb; }');
    doc.write('.pt-2 { padding-top: 8px; }');
    doc.write('.w-16 { width: 64px; } .h-16 { height: 64px; } .rounded { border-radius: 4px; }');
    doc.write('.text-\\[9px\\] { font-size: 9px; }');
    doc.write('.w-2\\/5 { width: 40%; } .text-right { text-align: right; }');
    doc.write('</style>');
    doc.write('</head><body>');
    doc.write(content);
    doc.write('</body></html>');
    doc.close();
    setTimeout(function() { frame.contentWindow.print(); }, 200);
}
document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeReportPreview();
});
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
