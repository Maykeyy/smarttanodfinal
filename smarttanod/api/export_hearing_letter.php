<?php
/**
 * SmartTanod — Hearing Letter Export API
 * Generates a formal NOTICE OF HEARING letter as DOCX for a blotter hearing.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

$incId = intval($_GET['id'] ?? 0);
$hearingNumber = intval($_GET['hearing_number'] ?? 0);

if (!$incId || $hearingNumber < 1 || $hearingNumber > 3) {
    http_response_code(400);
    die('Missing or invalid parameters.');
}

// Fetch the incident
$stmt = $pdo->prepare(
    "SELECT i.*, z.name as zone_name, b.name as barangay_name, b.id as barangay_id
     FROM incidents i
     LEFT JOIN zones z ON i.zone_id = z.id
     LEFT JOIN barangays b ON z.barangay_id = b.id
     WHERE i.id = ? AND i.report_type = 'blotter'"
);
$stmt->execute([$incId]);
$incident = $stmt->fetch();

if (!$incident) {
    http_response_code(404);
    die('Blotter record not found.');
}

// ── Data Privacy: Decrypt fields for export ──
$incident = decryptIncidentFields($incident);

// Barangay scope check
if (!isSuperAdmin()) {
    $userBrgy = $_SESSION['barangay_id'] ?? 0;
    if ($userBrgy && $incident['barangay_id'] != $userBrgy) {
        http_response_code(403);
        die('Access denied.');
    }
}

// Fetch hearing
$hStmt = $pdo->prepare("SELECT * FROM blotter_hearings WHERE incident_id = ? AND hearing_number = ?");
$hStmt->execute([$incId, $hearingNumber]);
$hearing = $hStmt->fetch();

if (!$hearing || !$hearing['hearing_date']) {
    http_response_code(400);
    die('Hearing not found or date not set.');
}

// Fetch all hearings for escalation logic
$allHStmt = $pdo->prepare("SELECT * FROM blotter_hearings WHERE incident_id = ? ORDER BY hearing_number ASC");
$allHStmt->execute([$incId]);
$allHearings = [];
while ($ah = $allHStmt->fetch()) {
    $allHearings[$ah['hearing_number']] = $ah;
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
        // Use snapshot if available (data integrity), fallback to live setting
        $captainName = !empty($incident['captain_name_snapshot']) ? $incident['captain_name_snapshot'] : ($brgyInfo['captain_name'] ?? '');
        if ($brgyInfo['logo_path'] && file_exists(LOGO_DIR . $brgyInfo['logo_path'])) {
            $brgyLogo = LOGO_DIR . $brgyInfo['logo_path'];
        }
    }
}

$ordinals = ['1st', '2nd', '3rd'];
$ordinal = $ordinals[$hearingNumber - 1];
$incidentId = $incident['incident_id'] ?? '';
$dateGenerated = date('F j, Y');
$hearingDate = date('F j, Y', strtotime($hearing['hearing_date']));
$hearingTime = $hearing['hearing_time'] ? date('g:i A', strtotime($hearing['hearing_time'])) : '—';
$venue = $hearing['hearing_venue'] ?: 'Barangay Hall';

// Body text
$body1 = "This is to formally notify the concerned parties that a {$ordinal} hearing has been scheduled in connection with the blotter complaint (Record No. {$incidentId}) filed at the Office of Barangay {$brgyName}, Municipality of Candelaria, Province of Quezon.";
$body2 = "Both parties are hereby directed to appear before the Office of the Punong Barangay on the date and time stated above for the purpose of mediation and/or conciliation of the above-mentioned complaint. Failure to appear may result in appropriate action as provided under the Katarungang Pambarangay Law.";
$body3 = "This notice is issued for compliance and information purposes.";

// Build escalation text for 2nd/3rd hearing
$escalationText = '';
$respondentLabel = $incident['respondent_name'] ?? 'the respondent';
if ($hearingNumber >= 2) {
    $prev1 = $allHearings[1] ?? null;
    if ($prev1 && in_array($prev1['hearing_status'], ['Not Attended', 'Not Resolved'])) {
        $prev1Date = $prev1['hearing_date'] ? date('F j, Y', strtotime($prev1['hearing_date'])) : '—';
        $prev1Reason = $prev1['hearing_status'] === 'Not Resolved' ? 'the matter remained unresolved during' : 'was duly notified but failed to appear during';
        if ($hearingNumber === 2) {
            $escalationText = "Records show that the respondent, {$respondentLabel}, {$prev1Reason} the 1st Hearing scheduled on {$prev1Date}. In view of the foregoing, this office hereby issues a summons for a 2nd Hearing to afford the parties another opportunity for mediation and/or amicable settlement of the above-mentioned complaint.";
        } elseif ($hearingNumber === 3) {
            $prev2 = $allHearings[2] ?? null;
            $prev2Date = ($prev2 && $prev2['hearing_date']) ? date('F j, Y', strtotime($prev2['hearing_date'])) : '—';
            $prev2NA = $prev2 && in_array($prev2['hearing_status'], ['Not Attended', 'Not Resolved']);
            $escalationText = "Records show that the respondent, {$respondentLabel}, {$prev1Reason} the 1st Hearing scheduled on {$prev1Date}" . ($prev2NA ? " and the 2nd Hearing scheduled on {$prev2Date}" : '') . ". This constitutes the final hearing notice. Failure to appear may result in the issuance of a Certificate to File Action and endorsement of this case to the proper court for appropriate action pursuant to the Katarungang Pambarangay Law.";
        }
    }
}

// Build escalation DOCX XML
$escalationDocx = '';
if (!empty($escalationText)) {
    $escalationDocx = '
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($escalationText) . '</w:t></w:r></w:p>';
}

// Build description DOCX XML
$descriptionDocx = '';
if (!empty($incident['description'])) {
    $descLines = explode("\n", $incident['description']);
    $descRuns = '';
    foreach ($descLines as $di => $dline) {
        $dline = trim($dline);
        if ($di > 0) {
            $descRuns .= '<w:r><w:br/></w:r>';
        }
        $descRuns .= '<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr><w:t xml:space="preserve">' . docxEsc($dline) . '</w:t></w:r>';
    }
    $descriptionDocx = '
<w:p><w:pPr><w:spacing w:before="200" w:after="80"/></w:pPr>
<w:r><w:rPr><w:b/><w:sz w:val="20"/><w:color w:val="333333"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>Nature of the Complaint:</w:t></w:r></w:p>
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="160"/><w:pBdr>
<w:top w:val="single" w:sz="4" w:space="4" w:color="CCCCCC"/>
<w:left w:val="single" w:sz="4" w:space="4" w:color="CCCCCC"/>
<w:bottom w:val="single" w:sz="4" w:space="4" w:color="CCCCCC"/>
<w:right w:val="single" w:sz="4" w:space="4" w:color="CCCCCC"/>
</w:pBdr></w:pPr>' . $descRuns . '</w:p>';
}

// Detail fields
$detailFields = [
    ['Complainant', $incident['complainant_name'] ?? '—'],
    ['Respondent', $incident['respondent_name'] ?? '—'],
    ['Category', $incident['category'] ?? '—'],
    ['Record No.', $incidentId],
    ['Hearing Date', $hearingDate],
    ['Hearing Time', $hearingTime],
    ['Venue', $venue],
];

// ═══════════════════════════════════════════
//  DOCX EXPORT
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

// Build detail table rows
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
<w:t>NOTICE OF HEARING</w:t></w:r></w:p>

<!-- Subtitle -->
<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="200"/></w:pPr>
<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="555555"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t>' . docxEsc($ordinal) . ' Hearing · Ref. No.: ' . docxEsc($incidentId) . '</w:t></w:r></w:p>

<!-- Body 1 -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body1) . '</w:t></w:r></w:p>
' . $escalationDocx . '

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
' . $descriptionDocx . '

<!-- Body 2 -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:before="200" w:after="160"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body2) . '</w:t></w:r></w:p>

<!-- Body 3 -->
<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:after="400"/><w:ind w:firstLine="720"/></w:pPr>
<w:r><w:rPr><w:sz w:val="20"/><w:color w:val="222222"/><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman"/></w:rPr>
<w:t xml:space="preserve">' . docxEsc($body3) . '</w:t></w:r></w:p>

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

$filename = 'Hearing_' . $ordinal . '_' . ($incident['incident_id'] ?? $incId) . '_' . date('Y-m-d') . '.docx';
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . strlen($docxContent));
echo $docxContent;
exit;
