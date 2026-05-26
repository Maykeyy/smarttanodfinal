<?php
/**
 * SmartTanod — Single Incident/Blotter Export API
 * Generates a formal letter-style report for ONE incident/blotter as DOCX.
 * Layout matches the preview modal shown in incidents/index.php.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

$format = 'docx'; // DOCX-only export

$incId = intval($_GET['id'] ?? 0);
if (!$incId) {
    http_response_code(400);
    die('Missing incident ID.');
}

// Fetch the incident with all joins
$stmt = $pdo->prepare(
    "SELECT i.*, z.name as zone_name, z.direction as zone_direction,
            t.name as tanod_name, b.name as barangay_name, b.id as barangay_id
     FROM incidents i
     LEFT JOIN zones z ON i.zone_id = z.id
     LEFT JOIN tanods t ON i.assigned_tanod_id = t.id
     LEFT JOIN barangays b ON z.barangay_id = b.id
     WHERE i.id = ?"
);
$stmt->execute([$incId]);
$incident = $stmt->fetch();

if (!$incident) {
    http_response_code(404);
    die('Incident not found.');
}

// ── Data Privacy: Decrypt fields for export (full unmasked data) ──
$incident = decryptIncidentFields($incident);

// Barangay scope check for non-super-admin
if (!isSuperAdmin()) {
    $userBrgy = $_SESSION['barangay_id'] ?? 0;
    if ($userBrgy && $incident['barangay_id'] != $userBrgy) {
        http_response_code(403);
        die('Access denied.');
    }
}

// Barangay info + logo + captain name
$brgyName = $incident['barangay_name'] ?? 'Municipality of Candelaria';
$brgyLogo = null;
$captainName = '';

if ($incident['barangay_id']) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path, captain_name FROM barangays WHERE id = ?");
    $brgyStmt->execute([$incident['barangay_id']]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $brgyName = $brgyInfo['name'];
        // Use snapshot if available (data integrity), fallback to live setting
        $captainName = !empty($incident['captain_name_snapshot']) ? $incident['captain_name_snapshot'] : ($brgyInfo['captain_name'] ?? '');
        if ($brgyInfo['logo_path'] && file_exists(LOGO_DIR . $brgyInfo['logo_path'])) {
            $brgyLogo = LOGO_DIR . $brgyInfo['logo_path'];
        }
    }
}

$isBlotter = ($incident['report_type'] ?? 'incident') === 'blotter';
$reportTypeLabel = $isBlotter ? 'BLOTTER REPORT' : 'INCIDENT REPORT';
$reportTypeWord = $isBlotter ? 'blotter complaint' : 'incident report';
$reportTypeSuffix = $isBlotter
    ? 'any legal action or proceedings arising from the subject matter herein.'
    : 'any investigation or proceedings arising from the subject matter herein.';
$incidentId = $incident['incident_id'] ?? '';
$dateGenerated = date('F j, Y');

// Body paragraphs (matching preview modal JS)
$body1 = "This is to certify that " . ($isBlotter ? "a blotter complaint" : "an incident report") . " (Record No. {$incidentId}) has been filed and recorded at the Office of Barangay {$brgyName}, Municipality of Candelaria, Province of Quezon. The details of said " . ($isBlotter ? "complaint" : "incident") . " are as follows:";
$body2 = "This " . ($isBlotter ? "blotter report" : "incident report") . " is issued for record and reference purposes, and may be used in connection with {$reportTypeSuffix}";

// Detail fields for the table (matching preview modal)
$detailFields = [
    ['Record No.', $incidentId],
    ['Title', $incident['title'] ?? '—'],
    ['Category', $incident['category'] ?? '—'],
    ['Priority', $incident['priority'] ?? '—'],
    ['Status', $incident['status'] ?? '—'],
    ['Date of Incident', ($incident['incident_date'] ? date('F j, Y', strtotime($incident['incident_date'])) : '—') . (!empty($incident['incident_time']) ? ' at ' . date('g:i A', strtotime($incident['incident_time'])) : '')],
    ['Location (Zone)', $incident['zone_name'] ?? '—'],
    ['Street / Address', $incident['street'] ?? '—'],
    ['Barangay', $brgyName],
];

// Add complainant/respondent for blotters
if ($isBlotter) {
    if (!empty($incident['complainant_name'])) {
        $detailFields[] = ['Complainant', $incident['complainant_name']];
    }
    if (!empty($incident['respondent_name'])) {
        $detailFields[] = ['Respondent', $incident['respondent_name']];
    }
}

$description = $incident['description'] ?? '';


// ═══════════════════════════════════════════
//  DOCX EXPORT — Formal Letter Layout
// ═══════════════════════════════════════════
if ($format === 'docx') {

    function docxEsc($text) {
        return htmlspecialchars($text ?? '', ENT_XML1, 'UTF-8');
    }

    // ─── Prepare logo for DOCX embedding ───
    $docxLogoData = null;
    $docxLogoExt = '';
    $docxLogoMime = '';
    $docxLogoCx = 0; // width in EMUs
    $docxLogoCy = 0; // height in EMUs
    $hasDocxLogo = false;

    if ($brgyLogo && file_exists($brgyLogo)) {
        $imgInfo = @getimagesize($brgyLogo);
        if ($imgInfo) {
            $docxLogoData = file_get_contents($brgyLogo);
            $mime = $imgInfo['mime'] ?? '';
            // Convert non-JPEG to JPEG for maximum compatibility
            if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
                $docxLogoExt = 'jpeg';
                $docxLogoMime = 'image/jpeg';
            } elseif ($mime === 'image/png') {
                $docxLogoExt = 'png';
                $docxLogoMime = 'image/png';
            } else {
                // Convert other formats (GIF, BMP, WEBP) to JPEG via GD
                $src = null;
                switch ($mime) {
                    case 'image/gif': $src = @imagecreatefromgif($brgyLogo); break;
                    case 'image/bmp': case 'image/x-ms-bmp':
                        if (function_exists('imagecreatefrombmp')) $src = @imagecreatefrombmp($brgyLogo); break;
                    case 'image/webp':
                        if (function_exists('imagecreatefromwebp')) $src = @imagecreatefromwebp($brgyLogo); break;
                }
                if ($src) {
                    $w = imagesx($src); $h = imagesy($src);
                    $dst = imagecreatetruecolor($w, $h);
                    $white = imagecolorallocate($dst, 255, 255, 255);
                    imagefill($dst, 0, 0, $white);
                    imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
                    ob_start(); imagejpeg($dst, null, 90); $jpegData = ob_get_clean();
                    imagedestroy($src); imagedestroy($dst);
                    $docxLogoData = $jpegData;
                    $docxLogoExt = 'jpeg';
                    $docxLogoMime = 'image/jpeg';
                    $imgInfo[0] = $w; $imgInfo[1] = $h;
                }
            }
            if ($docxLogoData && $docxLogoExt) {
                $hasDocxLogo = true;
                // Logo display: 64px ≈ 48pt ≈ 609600 EMUs (1 inch = 914400 EMUs, 48pt = 2/3 inch)
                $displaySize = 609600; // 48pt in EMUs
                $docxLogoCx = $displaySize;
                $docxLogoCy = $displaySize;
                // Maintain aspect ratio
                if ($imgInfo[0] > 0 && $imgInfo[1] > 0) {
                    $ratio = $imgInfo[0] / $imgInfo[1];
                    if ($ratio > 1) {
                        $docxLogoCy = intval($displaySize / $ratio);
                    } else {
                        $docxLogoCx = intval($displaySize * $ratio);
                    }
                }
            }
        }
    }

    // ─── Logo DrawingML XML (inline) for table cell ───
    $logoInlineXml = '';
    if ($hasDocxLogo) {
        $logoInlineXml = '<w:r><w:rPr></w:rPr>'
            . '<w:drawing>'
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
            . '</pic:pic>'
            . '</a:graphicData>'
            . '</a:graphic>'
            . '</wp:inline>'
            . '</w:drawing>'
            . '</w:r>';
    }

    // ─── Build letterhead: Logo LEFT, Header text CENTER via table ───
    $letterheadXml = '';
    if ($hasDocxLogo) {
        // Two-column borderless table: left = logo, right = centered header text
        $letterheadXml = '
<w:tbl>
<w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:left w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:bottom w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:right w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:insideH w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:insideV w:val="none" w:sz="0" w:space="0" w:color="auto"/>
</w:tblBorders><w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/></w:tblCellMar></w:tblPr>
<w:tblGrid><w:gridCol w:w="1600"/><w:gridCol w:w="7900"/></w:tblGrid>
<w:tr>
<w:tc><w:tcPr><w:tcW w:w="1600" w:type="dxa"/><w:vAlign w:val="center"/></w:tcPr>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>' . $logoInlineXml . '</w:p>
</w:tc>
<w:tc><w:tcPr><w:tcW w:w="7900" w:type="dxa"/><w:vAlign w:val="center"/></w:tcPr>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Republic of the Philippines</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Province of Quezon</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Municipality of Candelaria</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="40" w:after="0"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Barangay ' . docxEsc($brgyName) . '</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:i/><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Office of the Punong Barangay</w:t></w:r></w:p>
</w:tc>
</w:tr>
</w:tbl>';
    } else {
        // No logo — plain centered header
        $letterheadXml = '
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Republic of the Philippines</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Province of Quezon</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Municipality of Candelaria</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="40" w:after="0"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Barangay ' . docxEsc($brgyName) . '</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:i/><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Office of the Punong Barangay</w:t></w:r></w:p>';
    }

    // Build detail table rows
    $detailRows = '';
    foreach ($detailFields as $f) {
        $detailRows .= '<w:tr>';
        // Label cell — bold, slight gray background
        $detailRows .= '<w:tc><w:tcPr><w:tcW w:w="2800" w:type="dxa"/><w:tcBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '</w:tcBorders></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
            . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
            . '<w:t>' . docxEsc($f[0]) . '</w:t></w:r></w:p></w:tc>';
        // Value cell
        $detailRows .= '<w:tc><w:tcPr><w:tcW w:w="6700" w:type="dxa"/><w:tcBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '</w:tcBorders></w:tcPr>'
            . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
            . '<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
            . '<w:t xml:space="preserve">' . docxEsc($f[1]) . '</w:t></w:r></w:p></w:tc>';
        $detailRows .= '</w:tr>';
    }

    // Description — heading + single bordered box
    $descParagraphs = '';
    if (!empty($description)) {
        $descParagraphs .= '<w:p><w:pPr><w:spacing w:before="200" w:after="80"/></w:pPr>'
            . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
            . '<w:t>Details / Description:</w:t></w:r></w:p>';

        // Single bordered box using a 1-cell table
        $descParagraphs .= '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'
            . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
            . '</w:tblBorders></w:tblPr>'
            . '<w:tblGrid><w:gridCol w:w="9500"/></w:tblGrid>'
            . '<w:tr><w:tc><w:tcPr><w:tcW w:w="9500" w:type="dxa"/></w:tcPr>';

        $descLines = explode("\n", $description);
        foreach ($descLines as $idx => $dl) {
            $afterSpacing = ($idx < count($descLines) - 1) ? '60' : '0';
            $descParagraphs .= '<w:p><w:pPr><w:spacing w:after="' . $afterSpacing . '"/></w:pPr>'
                . '<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
                . '<w:t xml:space="preserve">' . docxEsc($dl) . '</w:t></w:r></w:p>';
        }

        $descParagraphs .= '</w:tc></w:tr></w:tbl>';
    }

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

' . $letterheadXml . '

<!-- Divider line -->
<w:p><w:pPr><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="333333"/></w:pBdr><w:spacing w:before="100" w:after="200"/></w:pPr></w:p>

<!-- Date (right-aligned) -->
<w:p><w:pPr><w:jc w:val="right"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($dateGenerated) . '</w:t></w:r></w:p>

<!-- Report Title -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="20"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="000000"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($reportTypeLabel) . '</w:t></w:r></w:p>

<!-- Reference Number -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Ref. No.: ' . docxEsc($incidentId) . '</w:t></w:r></w:p>

<!-- Body Paragraph 1 -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body1) . '</w:t></w:r></w:p>

<!-- Details Table -->
<w:tbl>
<w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideH w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideV w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
</w:tblBorders></w:tblPr>
<w:tblGrid><w:gridCol w:w="2800"/><w:gridCol w:w="6700"/></w:tblGrid>
' . $detailRows . '
</w:tbl>

' . $descParagraphs . '

<!-- Body Paragraph 2 (closing) -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:before="200" w:after="400"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body2) . '</w:t></w:r></w:p>

<!-- Signatory — Dual Column Signature Table -->
<w:p><w:pPr><w:spacing w:after="600"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Respectfully submitted,</w:t></w:r></w:p>

<w:tbl>
<w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:left w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:bottom w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:right w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:insideH w:val="none" w:sz="0" w:space="0" w:color="auto"/>
<w:insideV w:val="none" w:sz="0" w:space="0" w:color="auto"/>
</w:tblBorders></w:tblPr>
<w:tblGrid><w:gridCol w:w="4750"/><w:gridCol w:w="4750"/></w:tblGrid>
<w:tr>
<w:tc><w:tcPr><w:tcW w:w="4750" w:type="dxa"/></w:tcPr>
<!-- Left: Barangay Captain Signature -->
<w:p><w:pPr><w:spacing w:before="400" w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>__________________________</w:t></w:r></w:p>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($captainName ?: 'Punong Barangay') . '</w:t></w:r></w:p>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Punong Barangay</w:t></w:r></w:p>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($brgyName . ', Candelaria, Quezon') . '</w:t></w:r></w:p>
</w:tc>
<w:tc><w:tcPr><w:tcW w:w="4750" w:type="dxa"/></w:tcPr>
<!-- Right: Complainant Signature -->
<w:p><w:pPr><w:spacing w:before="400" w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>__________________________</w:t></w:r></w:p>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc(!empty($incident['complainant_name']) ? $incident['complainant_name'] : 'Complainant') . '</w:t></w:r></w:p>
<w:p><w:pPr><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Complainant</w:t></w:r></w:p>
</w:tc>
</w:tr>
</w:tbl>

<w:p><w:pPr><w:spacing w:after="200"/></w:pPr></w:p>

<!-- Footer -->
<w:p><w:pPr><w:spacing w:before="200"/><w:jc w:val="center"/><w:pBdr><w:top w:val="single" w:sz="4" w:space="6" w:color="DDDDDD"/></w:pBdr></w:pPr>
<w:r><w:rPr><w:sz w:val="14"/><w:color w:val="AAAAAA"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Generated by SmartTanod — Barangay Incident Monitoring System · ' . date('Y') . '</w:t></w:r></w:p>

<w:sectPr>
<w:pgSz w:w="12240" w:h="15840"/>
<w:pgMar w:top="1200" w:right="1200" w:bottom="1200" w:left="1200" w:header="720" w:footer="720" w:gutter="0"/>
</w:sectPr>
</w:body></w:document>';

    // Content Types — include image type if logo exists
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>';
    if ($hasDocxLogo) {
        $contentTypes .= '<Default Extension="' . $docxLogoExt . '" ContentType="' . $docxLogoMime . '"/>';
    }
    $contentTypes .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>';

    // Relationships
    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';

    // Word relationships — include image relationship if logo exists
    $wordRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    if ($hasDocxLogo) {
        $wordRels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.' . $docxLogoExt . '"/>';
    }
    $wordRels .= '</Relationships>';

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
    // Embed logo image file
    if ($hasDocxLogo && $docxLogoData) {
        $zip->addFromString('word/media/logo.' . $docxLogoExt, $docxLogoData);
    }
    $zip->close();

    $docxContent = file_get_contents($tmpFile);
    @unlink($tmpFile);

    $filename = ($isBlotter ? 'Blotter_' : 'Incident_') . ($incident['incident_id'] ?? $incId) . '_' . date('Y-m-d') . '.docx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($docxContent));
    echo $docxContent;
    exit;
}
