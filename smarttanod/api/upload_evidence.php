<?php
/**
 * SmartTanod - AJAX Evidence Upload API
 * Accepts multipart POST with incident_id + evidence_file
 * Generates thumbnails for images, returns JSON response
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

header('Content-Type: application/json');

if (!isLoggedIn()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Not authenticated']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

$incident_id = intval($_POST['incident_id'] ?? 0);
$admin = isAdmin();
$barangayId = $_SESSION['barangay_id'] ?? 0;

// Validate incident exists
if (!$incident_id) {
    echo json_encode(['success' => false, 'error' => 'Please select an incident.']);
    exit;
}

// Check incident exists and belongs to user's barangay (non-admin)
$incStmt = $pdo->prepare("SELECT i.id, i.incident_id as inc_id, b.name as barangay_name
    FROM incidents i
    LEFT JOIN zones z ON i.zone_id = z.id
    LEFT JOIN barangays b ON z.barangay_id = b.id
    WHERE i.id = ?");
$incStmt->execute([$incident_id]);
$incident = $incStmt->fetch();

if (!$incident) {
    echo json_encode(['success' => false, 'error' => 'Incident not found.']);
    exit;
}

if (!$admin && $barangayId) {
    $checkStmt = $pdo->prepare("SELECT i.id FROM incidents i JOIN zones z ON i.zone_id = z.id WHERE i.id = ? AND z.barangay_id = ?");
    $checkStmt->execute([$incident_id, $barangayId]);
    if (!$checkStmt->fetch()) {
        echo json_encode(['success' => false, 'error' => 'You can only upload evidence for incidents in your barangay.']);
        exit;
    }
}

// Validate file
if (empty($_FILES['evidence_file']) || $_FILES['evidence_file']['error'] === UPLOAD_ERR_NO_FILE) {
    echo json_encode(['success' => false, 'error' => 'No file selected.']);
    exit;
}

$fileErrors = validateFileUpload($_FILES['evidence_file']);
if (!empty($fileErrors)) {
    echo json_encode(['success' => false, 'error' => implode(' ', $fileErrors)]);
    exit;
}

// Create uploads dir if not exists
if (!is_dir(UPLOAD_DIR)) {
    mkdir(UPLOAD_DIR, 0755, true);
}

// Create thumbnails dir
$thumbDir = UPLOAD_DIR . 'thumbs/';
if (!is_dir($thumbDir)) {
    mkdir($thumbDir, 0755, true);
}

$file = $_FILES['evidence_file'];
$ext = getFileExtension($file['name']);
$filename = 'ev_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
$destination = UPLOAD_DIR . $filename;

if (!move_uploaded_file($file['tmp_name'], $destination)) {
    echo json_encode(['success' => false, 'error' => 'Failed to save file.']);
    exit;
}

// Determine proper MIME type for display
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mimeType = finfo_file($finfo, $destination);
finfo_close($finfo);

// Generate thumbnail for images
$thumbnailPath = null;
if (strpos($mimeType, 'image') === 0 && function_exists('imagecreatefromjpeg')) {
    try {
        $thumbFilename = 'thumb_' . $filename;
        // Keep extension as jpg for thumbnails
        $thumbFilename = pathinfo($thumbFilename, PATHINFO_FILENAME) . '.jpg';
        $thumbDest = $thumbDir . $thumbFilename;

        $sourceImage = null;
        switch ($mimeType) {
            case 'image/jpeg':
                $sourceImage = @imagecreatefromjpeg($destination);
                break;
            case 'image/png':
                $sourceImage = @imagecreatefrompng($destination);
                break;
            case 'image/gif':
                $sourceImage = @imagecreatefromgif($destination);
                break;
            case 'image/webp':
                if (function_exists('imagecreatefromwebp')) {
                    $sourceImage = @imagecreatefromwebp($destination);
                }
                break;
        }

        if ($sourceImage) {
            $origWidth = imagesx($sourceImage);
            $origHeight = imagesy($sourceImage);
            $thumbWidth = 300;
            $thumbHeight = intval(($thumbWidth / $origWidth) * $origHeight);

            $thumbImage = imagecreatetruecolor($thumbWidth, $thumbHeight);

            // Preserve transparency for PNG
            if ($mimeType === 'image/png') {
                imagealphablending($thumbImage, false);
                imagesavealpha($thumbImage, true);
            }

            imagecopyresampled($thumbImage, $sourceImage, 0, 0, 0, 0, $thumbWidth, $thumbHeight, $origWidth, $origHeight);
            imagejpeg($thumbImage, $thumbDest, 75);
            imagedestroy($sourceImage);
            imagedestroy($thumbImage);

            $thumbnailPath = 'thumbs/' . $thumbFilename;
        }
    } catch (Exception $e) {
        // Thumbnail generation failed — not critical, continue without
        $thumbnailPath = null;
    }
}

$stmt = $pdo->prepare("INSERT INTO evidence (incident_id, file_path, file_type, thumbnail_path, uploaded_by) VALUES (?, ?, ?, ?, ?)");
$stmt->execute([$incident_id, $filename, $mimeType, $thumbnailPath, $_SESSION['user_id']]);
$newId = $pdo->lastInsertId();

echo json_encode([
    'success' => true,
    'evidence' => [
        'id' => $newId,
        'file_path' => $filename,
        'file_type' => $mimeType,
        'file_url' => APP_URL . '/uploads/' . $filename,
        'thumb_url' => $thumbnailPath ? APP_URL . '/uploads/' . $thumbnailPath : null,
        'uploader_name' => $_SESSION['name'] ?? 'Unknown',
        'created_at' => date('M d, Y'),
        'inc_id' => $incident['inc_id'] ?? '',
        'barangay_name' => $incident['barangay_name'] ?? ''
    ]
]);
