<?php
/**
 * SmartTanod — Letter of Endorsement Export API
 * Generates a formal Letter of Endorsement as DOCX for blotter cases
 * where the respondent failed to appear in all 3 hearings.
 * Includes barangay logo, hearing summary table, and legal citations.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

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
    die('Record not found.');
}

// ── Data Privacy: Decrypt fields for export ──
$incident = decryptIncidentFields($incident);

// Barangay scope check for non-super-admin
if (!isSuperAdmin()) {
    $userBrgy = $_SESSION['barangay_id'] ?? 0;
    if ($userBrgy && $incident['barangay_id'] != $userBrgy) {
        http_response_code(403);
        die('Access denied.');
    }
}

// Barangay info
$brgyName = $incident['barangay_name'] ?? 'Municipality of Candelaria';
$brgyLogo = null;
$captainName = '';

if ($incident['barangay_id']) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path, captain_name FROM barangays WHERE id = ?");
    $brgyStmt->execute([$incident['barangay_id']]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $brgyName = $brgyInfo['name'];
        if ($brgyInfo['logo_path'] && file_exists(LOGO_DIR . $brgyInfo['logo_path'])) {
            $brgyLogo = LOGO_DIR . $brgyInfo['logo_path'];
        }
        // Use snapshot if available (data integrity), fallback to live setting
        $captainName = !empty($incident['captain_name_snapshot']) ? $incident['captain_name_snapshot'] : ($brgyInfo['captain_name'] ?? '');
    }
}

// Fetch all 3 hearings for this blotter
$hearingStmt = $pdo->prepare("SELECT * FROM blotter_hearings WHERE incident_id = ? ORDER BY hearing_number ASC");
$hearingStmt->execute([$incId]);
$allHearings = $hearingStmt->fetchAll(PDO::FETCH_ASSOC);
$hearingsByNumber = [];
foreach ($allHearings as $h) {
    $hearingsByNumber[$h['hearing_number']] = $h;
}

// Determine report type
$isBlotter = ($incident['report_type'] ?? 'incident') === 'blotter';
$typeLabel = $isBlotter ? 'Blotter' : 'Incident';

$incidentId = $incident['incident_id'] ?? '';
$dateGenerated = date('F j, Y');
$complainantName = $incident['complainant_name'] ?? 'the complainant';
$respondentName = $incident['respondent_name'] ?? 'the respondent';
$category = $incident['category'] ?? '—';
$incidentDate = $incident['incident_date'] ? date('F j, Y', strtotime($incident['incident_date'])) : '—';

// Body text matching the preview modal content
$body1 = "This is to formally endorse the blotter complaint (Record No. {$incidentId}) filed at the Office of Barangay {$brgyName}, Municipality of Candelaria, Province of Quezon, to the Honorable Municipal Trial Court for appropriate action and resolution.";
$body2 = "The above-mentioned complaint has undergone three (3) scheduled hearings before this office under the Katarungang Pambarangay proceedings. Despite due notice and summons, the respondent {$respondentName} failed to appear in all three hearings, specifically:";
$body3 = "In view of the foregoing, and pursuant to Section 412(b) of Republic Act No. 7160 (Local Government Code of 1991) and the Revised Katarungang Pambarangay Law, this office certifies that no settlement or resolution was reached at the barangay level, and hereby endorses this case to the proper court for adjudication.";
$body4 = "This endorsement is issued upon the request of the complainant for whatever legal purpose it may serve.";

// Detail fields
$detailFields = [
    ['Complainant', $incident['complainant_name'] ?? '—'],
    ['Respondent', $incident['respondent_name'] ?? '—'],
    ['Category', $category],
    ['Date Filed', $incidentDate],
];

// ═══════════════════════════════════════════
//  DOCX EXPORT — Letter of Endorsement
// ═══════════════════════════════════════════

function docxEsc($text) {
    return htmlspecialchars($text ?? '', ENT_XML1, 'UTF-8');
}

// ─── Prepare logo for DOCX embedding ───
$docxLogoData = null;
$docxLogoExt = '';
$docxLogoMime = '';
$docxLogoCx = 0;
$docxLogoCy = 0;
$hasDocxLogo = false;

if ($brgyLogo && file_exists($brgyLogo)) {
    $imgInfo = @getimagesize($brgyLogo);
    if ($imgInfo) {
        $docxLogoData = file_get_contents($brgyLogo);
        $mime = $imgInfo['mime'] ?? '';
        if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
            $docxLogoExt = 'jpeg';
            $docxLogoMime = 'image/jpeg';
        } elseif ($mime === 'image/png') {
            $docxLogoExt = 'png';
            $docxLogoMime = 'image/png';
        } else {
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
            $displaySize = 609600;
            $docxLogoCx = $displaySize;
            $docxLogoCy = $displaySize;
            if ($imgInfo[0] > 0 && $imgInfo[1] > 0) {
                $ratio = $imgInfo[0] / $imgInfo[1];
                if ($ratio > 1) { $docxLogoCy = intval($displaySize / $ratio); }
                else { $docxLogoCx = intval($displaySize * $ratio); }
            }
        }
    }
}

// ─── Logo DrawingML XML ───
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

// ─── Letterhead XML ───
$letterheadXml = '';
if ($hasDocxLogo) {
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
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Republic of the Philippines</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Province of Quezon</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Municipality of Candelaria</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="40" w:after="0"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Barangay ' . docxEsc($brgyName) . '</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Office of the Punong Barangay</w:t></w:r></w:p>
</w:tc>
</w:tr>
</w:tbl>';
} else {
    $letterheadXml = '
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Republic of the Philippines</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Province of Quezon</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Municipality of Candelaria</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="40" w:after="0"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="24"/><w:color w:val="111111"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Barangay ' . docxEsc($brgyName) . '</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t>Office of the Punong Barangay</w:t></w:r></w:p>';
}

// ─── Build complaint detail table rows ───
$detailRows = '';
foreach ($detailFields as $f) {
    $detailRows .= '<w:tr>';
    $detailRows .= '<w:tc><w:tcPr><w:tcW w:w="2800" w:type="dxa"/><w:tcBorders>'
        . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '</w:tcBorders></w:tcPr>'
        . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
        . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
        . '<w:t>' . docxEsc($f[0]) . '</w:t></w:r></w:p></w:tc>';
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

// ─── Build hearing summary table rows ───
$hearingOrdinals = ['1st', '2nd', '3rd'];
// Header row
$hearingRows = '<w:tr>';
$hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3100" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F5F5F5"/><w:tcBorders>'
    . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '</w:tcBorders></w:tcPr>'
    . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
    . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
    . '<w:t>Hearing</w:t></w:r></w:p></w:tc>';
$hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3400" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F5F5F5"/><w:tcBorders>'
    . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '</w:tcBorders></w:tcPr>'
    . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
    . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
    . '<w:t>Date</w:t></w:r></w:p></w:tc>';
$hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3000" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="F5F5F5"/><w:tcBorders>'
    . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
    . '</w:tcBorders></w:tcPr>'
    . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
    . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
    . '<w:t>Status</w:t></w:r></w:p></w:tc>';
$hearingRows .= '</w:tr>';

// Data rows for each hearing
for ($hl = 1; $hl <= 3; $hl++) {
    $hlData = $hearingsByNumber[$hl] ?? null;
    $hlDate = ($hlData && $hlData['hearing_date']) ? date('F j, Y', strtotime($hlData['hearing_date'])) : '—';
    $borders = '<w:tcBorders>'
        . '<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/><w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
        . '</w:tcBorders>';

    $hearingRows .= '<w:tr>';
    $hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3100" w:type="dxa"/>' . $borders . '</w:tcPr>'
        . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
        . '<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
        . '<w:t>' . $hearingOrdinals[$hl - 1] . ' Hearing</w:t></w:r></w:p></w:tc>';
    $hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3400" w:type="dxa"/>' . $borders . '</w:tcPr>'
        . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
        . '<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
        . '<w:t>' . docxEsc($hlDate) . '</w:t></w:r></w:p></w:tc>';
    $hearingRows .= '<w:tc><w:tcPr><w:tcW w:w="3000" w:type="dxa"/>' . $borders . '</w:tcPr>'
        . '<w:p><w:pPr><w:spacing w:after="0" w:line="280" w:lineRule="exact"/></w:pPr>'
        . '<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="B91C1C"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>'
        . '<w:t>Not Attended</w:t></w:r></w:p></w:tc>';
    $hearingRows .= '</w:tr>';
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

<!-- Date -->
<w:p><w:pPr><w:jc w:val="right"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($dateGenerated) . '</w:t></w:r></w:p>

<!-- Title -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="20"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="28"/><w:color w:val="000000"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>LETTER OF ENDORSEMENT</w:t></w:r></w:p>

<!-- Subtitle: To MTC -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="0"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>To the Municipal Trial Court · Candelaria, Quezon</w:t></w:r></w:p>

<!-- Subtitle: Ref No -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Ref. No.: ' . docxEsc($incidentId) . '</w:t></w:r></w:p>

<!-- TO WHOM IT MAY CONCERN -->
<w:p><w:pPr><w:spacing w:after="160"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>TO WHOM IT MAY CONCERN:</w:t></w:r></w:p>

<!-- Body 1 -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body1) . '</w:t></w:r></w:p>

<!-- Complaint Details Table -->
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

<!-- Body 2: Hearing summary intro -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:before="200" w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body2) . '</w:t></w:r></w:p>

<!-- Hearing Summary Table -->
<w:tbl>
<w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>
<w:top w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:left w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:bottom w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:right w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideH w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
<w:insideV w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>
</w:tblBorders></w:tblPr>
<w:tblGrid><w:gridCol w:w="3100"/><w:gridCol w:w="3400"/><w:gridCol w:w="3000"/></w:tblGrid>
' . $hearingRows . '
</w:tbl>

<!-- Body 3: Legal citation -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:before="200" w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body3) . '</w:t></w:r></w:p>

<!-- Body 4: Closing statement -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="400"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body4) . '</w:t></w:r></w:p>

<!-- Signatory -->
<w:p><w:pPr><w:spacing w:after="600"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Respectfully,</w:t></w:r></w:p>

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

// Content Types
$contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
<Default Extension="xml" ContentType="application/xml"/>';
if ($hasDocxLogo) {
    $contentTypes .= '<Default Extension="' . $docxLogoExt . '" ContentType="' . $docxLogoMime . '"/>';
}
$contentTypes .= '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>';

$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';

$wordRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
if ($hasDocxLogo) {
    $wordRels .= '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/logo.' . $docxLogoExt . '"/>';
}
$wordRels .= '</Relationships>';

// Create DOCX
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
if ($hasDocxLogo && $docxLogoData) {
    $zip->addFromString('word/media/logo.' . $docxLogoExt, $docxLogoData);
}
$zip->close();

$docxContent = file_get_contents($tmpFile);
@unlink($tmpFile);

$filename = 'Endorsement_' . ($incident['incident_id'] ?? $incId) . '_' . date('Y-m-d') . '.docx';
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($docxContent));
echo $docxContent;
exit;
