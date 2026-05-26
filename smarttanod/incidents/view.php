<?php
/**
 * SmartTanod - View Incident
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

// Prevent browser caching — ensures fresh data after edits
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$id = intval($_GET['id'] ?? 0);
if (!$id) {
    redirect('incidents/index.php');
}

$stmt = $pdo->prepare("SELECT i.*, z.name as zone_name, z.direction as zone_direction, t.name as tanod_name FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id LEFT JOIN tanods t ON i.assigned_tanod_id = t.id WHERE i.id = ?");
$stmt->execute([$id]);
$incident = $stmt->fetch();

if (!$incident) {
    setFlash('error', 'Incident not found.');
    redirect('incidents/index.php');
}

// ── Data Privacy: Decrypt fields, keep full copy for export ──
$incident = decryptIncidentFields($incident);
$incidentFull = $incident; // Full unmasked data for PDF/print
$incident = maskIncidentFields($incident); // Masked for website display

// Determine report type early for redirects (before potential deletion)
$preDeleteType = 'incident';
$preTypeStmt = $pdo->prepare("SELECT report_type FROM incidents WHERE id = ?");
$preTypeStmt->execute([$id]);
$preTypeRow = $preTypeStmt->fetch();
if ($preTypeRow) $preDeleteType = $preTypeRow['report_type'] ?? 'incident';

// Handle admin-level direct delete (immediate)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_incident'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    if (isAdminLevel()) {
        // Barangay Admin: verify incident belongs to their barangay
        if (!isSuperAdmin()) {
            $checkStmt = $pdo->prepare("SELECT i.id FROM incidents i JOIN zones z ON i.zone_id = z.id WHERE i.id = ? AND z.barangay_id = ?");
            $checkStmt->execute([$id, $_SESSION['barangay_id'] ?? 0]);
            if (!$checkStmt->fetch()) {
                setFlash('error', 'Access denied. You can only delete records from your barangay.');
                redirect('incidents/index.php?type=' . $preDeleteType);
            }
        }
        // Delete related evidence files from disk
        $evStmt = $pdo->prepare("SELECT file_path FROM evidence WHERE incident_id = ?");
        $evStmt->execute([$id]);
        while ($ev = $evStmt->fetch()) {
            $filePath = UPLOAD_DIR . $ev['file_path'];
            if (file_exists($filePath)) @unlink($filePath);
        }
        $pdo->prepare("DELETE FROM evidence WHERE incident_id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$id]);
        $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'incident' AND entity_id = ?")->execute([$id]);
        $typeWord = $preDeleteType === 'blotter' ? 'Blotter' : 'Incident';
        setFlash('success', $typeWord . ' deleted successfully.');
        redirect('incidents/index.php?type=' . $preDeleteType);
    }
}

// Handle clerk deletion request (creates approval request)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_deletion'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    // Fetch incident info for request_data
    $incStmt = $pdo->prepare("SELECT i.incident_id, i.category, i.description, z.barangay_id FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id WHERE i.id = ?");
    $incStmt->execute([$id]);
    $incInfo = $incStmt->fetch();
    if ($incInfo) {
        $requestData = json_encode([
            'incident_id' => $incInfo['incident_id'],
            'category' => $incInfo['category'],
            'description' => substr($incInfo['description'] ?? '', 0, 200)
        ]);
        $pdo->prepare(
            "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('incident', ?, 'delete', ?, ?, 'pending', ?)"
        )->execute([$id, $_SESSION['user_id'] ?? 0, $requestData, $incInfo['barangay_id'] ?? 0]);
        $pdo->prepare("UPDATE incidents SET deletion_requested = 1 WHERE id = ?")->execute([$id]);
        setFlash('success', 'Deletion request submitted for approval.');
    }
    redirect("incidents/view.php?id=$id");
}

// Handle hearing save/update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_hearing'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $hearingNumber = intval($_POST['hearing_number'] ?? 0);
    $hearingDate = $_POST['hearing_date'] ?? null;
    $hearingTime = $_POST['hearing_time'] ?? null;
    $hearingVenue = trim($_POST['hearing_venue'] ?? '');
    $hearingStatus = $_POST['hearing_status'] ?? 'Scheduled';
    $hearingNotes = trim($_POST['hearing_notes'] ?? '');
    $hearingId = intval($_POST['hearing_id'] ?? 0);

    if ($hearingNumber >= 1 && $hearingNumber <= 3) {
        if ($hearingId) {
            // Update existing hearing
            $pdo->prepare("UPDATE blotter_hearings SET hearing_date = ?, hearing_time = ?, hearing_venue = ?, hearing_status = ?, notes = ? WHERE id = ? AND incident_id = ?")
                ->execute([$hearingDate ?: null, $hearingTime ?: null, $hearingVenue, $hearingStatus, $hearingNotes, $hearingId, $id]);
        } else {
            // Insert new hearing
            $pdo->prepare("INSERT INTO blotter_hearings (incident_id, hearing_number, hearing_date, hearing_time, hearing_venue, hearing_status, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$id, $hearingNumber, $hearingDate ?: null, $hearingTime ?: null, $hearingVenue, $hearingStatus, $hearingNotes, $_SESSION['user_id'] ?? 0]);
        }

        // ── Auto-escalation: "Not Resolved" triggers next hearing creation ──
        if ($hearingStatus === 'Not Resolved' && $hearingNumber < 3) {
            $nextNum = $hearingNumber + 1;
            // Check if next hearing already exists
            $existsStmt = $pdo->prepare("SELECT id FROM blotter_hearings WHERE incident_id = ? AND hearing_number = ?");
            $existsStmt->execute([$id, $nextNum]);
            if (!$existsStmt->fetch()) {
                $pdo->prepare("INSERT INTO blotter_hearings (incident_id, hearing_number, hearing_status, hearing_venue, notes, created_by) VALUES (?, ?, 'Scheduled', ?, ?, ?)")
                    ->execute([$id, $nextNum, $hearingVenue ?: 'Barangay Hall', 'Auto-created: Previous hearing not resolved.', $_SESSION['user_id'] ?? 0]);
            }
        }

        setFlash('success', "Hearing #{$hearingNumber} saved successfully.");
    }
    redirect("incidents/view.php?id=$id");
}

$pageTitle = $incident['incident_id'];
$reportType = $incident['report_type'] ?? 'incident';
$typeLabel = $reportType === 'blotter' ? 'Blotter' : 'Incident';
$conversionHistory = json_decode($incident['conversion_history'] ?? '[]', true) ?: [];

// Fetch evidence
$evidenceStmt = $pdo->prepare("SELECT e.*, u.name as uploader_name FROM evidence e LEFT JOIN users u ON e.uploaded_by = u.id WHERE e.incident_id = ? ORDER BY e.created_at DESC");
$evidenceStmt->execute([$id]);
$evidenceList = $evidenceStmt->fetchAll();

// Fetch hearings for blotter records
$hearingsList = [];
if ($reportType === 'blotter') {
    $hearingsStmt = $pdo->prepare("SELECT * FROM blotter_hearings WHERE incident_id = ? ORDER BY hearing_number ASC");
    $hearingsStmt->execute([$id]);
    $hearingsList = $hearingsStmt->fetchAll(PDO::FETCH_ASSOC);
}
// Index hearings by number for easy lookup
$hearingsByNumber = [];
foreach ($hearingsList as $h) {
    $hearingsByNumber[$h['hearing_number']] = $h;
}

// ─── Fetch boundary + zones for the incident's barangay (map upgrade) ───
$viewBoundaryGeoJson = null;
$viewZonesData = [];
$incidentBarangayId = 0;
if ($incident['zone_id']) {
    $bStmt = $pdo->prepare("SELECT barangay_id FROM zones WHERE id = ?");
    $bStmt->execute([$incident['zone_id']]);
    $bRow = $bStmt->fetch();
    if ($bRow) $incidentBarangayId = (int)$bRow['barangay_id'];
}
if ($incidentBarangayId) {
    $bndStmt = $pdo->prepare("SELECT boundary_geojson FROM barangays WHERE id = ?");
    $bndStmt->execute([$incidentBarangayId]);
    $bndRow = $bndStmt->fetch();
    if ($bndRow && $bndRow['boundary_geojson']) {
        $viewBoundaryGeoJson = $bndRow['boundary_geojson'];
    }
    $zStmt = $pdo->prepare("SELECT z.id, z.name, z.geojson, z.direction, COALESCE(z.risk_override, z.risk_level) AS effective_risk FROM zones z WHERE z.barangay_id = ?");
    $zStmt->execute([$incidentBarangayId]);
    $viewZonesData = $zStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch barangay info for preview modal (name, logo, captain)
$previewBarangayName = 'Municipality of Candelaria';
$previewBarangayLogoUrl = '';
$previewCaptainName = '';
if ($incidentBarangayId) {
    $brgyInfoStmt = $pdo->prepare("SELECT name, logo_path, captain_name FROM barangays WHERE id = ?");
    $brgyInfoStmt->execute([$incidentBarangayId]);
    $brgyInfoRow = $brgyInfoStmt->fetch();
    if ($brgyInfoRow) {
        $previewBarangayName = $brgyInfoRow['name'];
        // Use snapshot if available (data integrity), fallback to live setting for older records
        $previewCaptainName = !empty($incident['captain_name_snapshot']) ? $incident['captain_name_snapshot'] : ($brgyInfoRow['captain_name'] ?? '');
        if ($brgyInfoRow['logo_path'] && file_exists(LOGO_DIR . $brgyInfoRow['logo_path'])) {
            $previewBarangayLogoUrl = APP_URL . '/uploads/logos/' . $brgyInfoRow['logo_path'];
        }
    }
}

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="max-w-4xl">
    <!-- Header -->
    <div class="flex items-center justify-between mb-6">
        <div class="flex items-center gap-3">
            <a href="<?= APP_URL ?>/incidents/index.php?type=<?= h($reportType) ?>"
                class="p-2 text-dark-400 hover:text-dark-600 hover:bg-gray-100 rounded-lg transition-colors">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
            </a>
            <div>
                <h1 class="text-xl font-bold text-dark-900"><?= h($incident['incident_id']) ?></h1>
                <?php if (!empty($incident['title'])): ?>
                    <p class="text-sm font-medium text-dark-600 mt-0.5"><?= h($incident['title']) ?></p>
                <?php endif; ?>
                <div class="flex items-center gap-2 mt-1">
                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?= $reportType === 'blotter' ? 'bg-amber-50 text-amber-700 border border-amber-200' : 'bg-blue-50 text-blue-700 border border-blue-200' ?>"><?= $typeLabel ?></span>
                    <span class="text-sm text-dark-400">Reported <?= formatDateTime($incident['created_at']) ?></span>
                </div>
            </div>
        </div>
        <div class="flex items-center gap-2">
            <a href="<?= APP_URL ?>/incidents/edit.php?id=<?= $incident['id'] ?>"
                class="inline-flex items-center gap-2 px-4 py-2 bg-amber-500 text-white rounded-lg text-sm font-medium hover:bg-amber-600 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z">
                    </path>
                </svg>
                Edit
            </a>
            <button type="button" onclick="openExportPrintModal()"
                class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm font-medium hover:bg-emerald-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                </svg>
                Export / Print
            </button>
            <?php if (empty($incident['deletion_requested'])): ?>
                <?php if (isAdminLevel()): ?>
                <!-- Admin: Direct delete -->
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <button type="submit" name="delete_incident" value="1"
                        onclick="event.preventDefault(); confirmAction({title:'Delete Incident', message:'Are you sure you want to permanently delete this incident? This action cannot be undone.', confirmText:'Delete', style:'danger', submitName:'delete_incident', form:this.closest('form')})"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-red-500 text-white rounded-lg text-sm font-medium hover:bg-red-600 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                        Delete
                    </button>
                </form>
                <?php else: ?>
                <!-- Clerk: Request deletion -->
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <button type="submit" name="request_deletion" value="1"
                        onclick="event.preventDefault(); confirmAction({title:'Request Deletion', message:'Request deletion of this incident? An admin must approve it before it is removed.', confirmText:'Request Deletion', style:'danger', submitName:'request_deletion', form:this.closest('form')})"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-red-500 text-white rounded-lg text-sm font-medium hover:bg-red-600 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                        Delete
                    </button>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($incident['deletion_requested'])): ?>
        <!-- Deletion Requested Banner -->
        <div class="mb-4 px-4 py-3 bg-yellow-50 border border-yellow-200 rounded-lg flex items-center justify-between">
            <div class="flex items-center gap-2 text-sm text-yellow-800">
                <svg class="w-5 h-5 text-yellow-500" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd"
                        d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                        clip-rule="evenodd" />
                </svg>
                <strong>Deletion Requested</strong> — This incident is pending admin approval for deletion.
            </div>
            <?php if (isAdminLevel()): ?>
                <div class="flex gap-2">
                    <form method="POST" class="inline">
                        <?= csrfField() ?>
                        <button type="submit" name="delete_incident" value="1"
                            onclick="event.preventDefault(); confirmAction({title:'Delete Incident', message:'Permanently delete this incident? This action cannot be undone.', confirmText:'Delete Permanently', style:'danger', submitName:'delete_incident', form:this.closest('form')})"
                            class="px-3 py-1.5 bg-red-600 text-white rounded-lg text-xs font-medium hover:bg-red-700 transition-colors">Approve
                            Delete</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
        <!-- Details -->
        <div class="lg:col-span-2 space-y-6">
            <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
                <h3 class="text-sm font-semibold text-dark-800 mb-4" data-i18n="view.incident_details">Incident Details</h3>
                <dl class="grid grid-cols-2 gap-4 text-sm">
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="th.category">Category</dt>
                        <dd class="font-medium mt-0.5"><?= h($incident['category']) ?></dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="th.priority">Priority</dt>
                        <dd class="mt-0.5">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                <?php
                                switch ($incident['priority']) {
                                    case 'Low':
                                        echo 'bg-gray-50 text-gray-600';
                                        break;
                                    case 'Moderate':
                                        echo 'bg-amber-50 text-amber-700';
                                        break;
                                    case 'High':
                                        echo 'bg-orange-50 text-orange-700';
                                        break;
                                    case 'Urgent':
                                        echo 'bg-red-50 text-red-700';
                                        break;
                                }
                                ?>">
                                <?= h($incident['priority']) ?>
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="th.status">Status</dt>
                        <dd class="mt-0.5">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                                <?php
                                switch ($incident['status']) {
                                    case 'Pending':
                                        echo 'bg-yellow-50 text-yellow-700';
                                        break;
                                    case 'In Progress':
                                        echo 'bg-blue-50 text-blue-700';
                                        break;
                                    case 'Resolved':
                                        echo 'bg-green-50 text-green-700';
                                        break;
                                }
                                ?>">
                                <?= h($incident['status']) ?>
                            </span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="th.zone">Zone</dt>
                        <dd class="font-medium mt-0.5"><?= h($incident['zone_name'] ?? '-') ?>
                            (<?= h($incident['zone_direction'] ?? '') ?>)</dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="form.street">Street</dt>
                        <dd class="font-medium mt-0.5"><?= h($incident['street'] ?: '-') ?></dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="form.date_of_incident">Date of Incident</dt>
                        <dd class="font-medium mt-0.5">
                            <?= $incident['incident_date'] ? date('F j, Y', strtotime($incident['incident_date'])) : '-' ?>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="form.time_of_incident">Time of Incident</dt>
                        <dd class="font-medium mt-0.5">
                            <?= !empty($incident['incident_time']) ? date('g:i A', strtotime($incident['incident_time'])) : '-' ?>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-dark-400 text-xs" data-i18n="form.assign_tanod">Assigned Tanod</dt>
                        <dd class="font-medium mt-0.5"><?= h($incident['tanod_name'] ?? 'Unassigned') ?></dd>
                    </div>
                </dl>

                <?php if (!empty($incident['complainant_name']) || !empty($incident['respondent_name']) || $reportType === 'blotter'): ?>
                <div class="mt-4 pt-4 border-t border-gray-100">
                    <h4 class="text-sm font-semibold text-dark-800 mb-3" data-i18n="form.parties_info"><?= $reportType === 'blotter' ? 'Blotter Information' : 'Parties Involved' ?></h4>
                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt class="text-dark-400 text-xs" data-i18n="th.complainant">Complainant</dt>
                            <dd class="font-medium mt-0.5"><?= h($incident['complainant_name'] ?? '-') ?></dd>
                        </div>
                        <div>
                            <dt class="text-dark-400 text-xs" data-i18n="th.respondent">Respondent</dt>
                            <dd class="font-medium mt-0.5"><?= h($incident['respondent_name'] ?? '-') ?></dd>
                        </div>
                    </dl>
                    <?php if (!empty($incident['settlement_details'])): ?>
                    <div class="mt-3">
                        <dt class="text-dark-400 text-xs mb-1">Settlement Details</dt>
                        <dd class="text-sm text-dark-700 leading-relaxed"><?= nl2br(h($incident['settlement_details'])) ?></dd>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="mt-4 pt-4 border-t border-gray-100">
                    <dt class="text-dark-400 text-xs mb-1" data-i18n="form.description">Description</dt>
                    <dd class="text-sm text-dark-700 leading-relaxed"><?= nl2br(h($incident['description'])) ?></dd>
                </div>
            </div>

            <!-- Evidence Section (Read-Only — upload moved to Edit page) -->
            <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
                <div class="flex items-center justify-between mb-4">
                    <h3 class="text-sm font-semibold text-dark-800" data-i18n="view.evidence">Evidence (<span id="evidenceCount"><?= count($evidenceList) ?></span>)</h3>
                    <a href="<?= APP_URL ?>/incidents/edit.php?id=<?= $incident['id'] ?>#evidence-section"
                        class="inline-flex items-center gap-1.5 text-xs text-blue-600 hover:text-blue-700 font-medium">
                        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                        Upload Evidence
                    </a>
                </div>

                <!-- Evidence Grid -->
                <div id="viewEvidenceGrid">
                <?php if (empty($evidenceList)): ?>
                    <p class="text-sm text-dark-400" id="viewEmptyEvidence">No evidence uploaded yet.</p>
                <?php else: ?>
                    <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                        <?php foreach ($evidenceList as $ev):
                            $fileUrl = APP_URL . '/uploads/' . $ev['file_path'];
                            $isImage = strpos($ev['file_type'] ?? '', 'image') === 0;
                            $isVideo = strpos($ev['file_type'] ?? '', 'video') === 0;
                        ?>
                            <div class="border border-gray-200 rounded-lg p-2 hover:border-blue-300 transition-colors">
                                <?php if ($isImage): ?>
                                    <img src="<?= h($fileUrl) ?>" alt="Evidence"
                                        class="w-full h-24 object-cover rounded cursor-pointer" loading="lazy">
                                <?php elseif ($isVideo): ?>
                                    <div class="w-full h-24 bg-gray-800 rounded flex items-center justify-center relative">
                                        <video src="<?= h($fileUrl) ?>" class="w-full h-full object-cover rounded" preload="metadata"></video>
                                        <div class="absolute inset-0 flex items-center justify-center">
                                            <div class="w-10 h-10 bg-white bg-opacity-90 rounded-full flex items-center justify-center">
                                                <svg class="w-5 h-5 text-blue-600 ml-0.5" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"></path></svg>
                                            </div>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <div class="w-full h-24 bg-gray-50 rounded flex items-center justify-center">
                                        <svg class="w-8 h-8 text-dark-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z">
                                            </path>
                                        </svg>
                                    </div>
                                <?php endif; ?>
                                <div class="mt-1.5">
                                    <p class="text-xs text-dark-500 truncate"><?= h(basename($ev['file_path'])) ?></p>
                                    <p class="text-xs text-dark-400"><?= formatDate($ev['created_at']) ?></p>
                                </div>
                                <a href="<?= h($fileUrl) ?>" download
                                    class="block mt-1 text-center text-xs text-blue-600 hover:underline">Download</a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Sidebar info & map -->
        <div class="space-y-6">
            <?php if ($incident['latitude'] && $incident['longitude']): ?>
                <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
                    <div class="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-dark-800" data-i18n="view.location">Location</h3>
                        <button type="button" id="viewTileToggle" class="text-xs px-2 py-1 rounded bg-gray-100 hover:bg-gray-200 text-dark-500 transition-colors">Satellite</button>
                    </div>
                    <div id="incidentMap" class="h-72"></div>
                    <div class="px-4 py-2 text-xs text-dark-400">
                        <?= h($incident['latitude']) ?>, <?= h($incident['longitude']) ?>
                        <?php if (!empty($incident['zone_name'])): ?>
                            — <?= h($incident['zone_name']) ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-4">
                <h3 class="text-sm font-semibold text-dark-800 mb-3" data-i18n="view.timeline">Timeline</h3>
                <div class="space-y-3 text-xs">
                    <div class="flex gap-3">
                        <div class="w-2 h-2 bg-blue-500 rounded-full mt-1 flex-shrink-0"></div>
                        <div>
                            <p class="font-medium text-dark-700">Created</p>
                            <p class="text-dark-400"><?= formatDateTime($incident['created_at']) ?></p>
                        </div>
                    </div>
                    <?php if ($incident['resolved_at']): ?>
                        <div class="flex gap-3">
                            <div class="w-2 h-2 bg-green-500 rounded-full mt-1 flex-shrink-0"></div>
                            <div>
                                <p class="font-medium text-dark-700">Resolved</p>
                                <p class="text-dark-400"><?= formatDateTime($incident['resolved_at']) ?></p>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php foreach ($conversionHistory as $conv): ?>
                        <div class="flex gap-3">
                            <div class="w-2 h-2 bg-purple-500 rounded-full mt-1 flex-shrink-0"></div>
                            <div>
                                <p class="font-medium text-dark-700">Converted <?= h(ucfirst($conv['from_type'] ?? '')) ?> → <?= h(ucfirst($conv['to_type'] ?? '')) ?></p>
                                <p class="text-dark-400">ID changed: <?= h($conv['from_id'] ?? '') ?> → <?= h($conv['to_id'] ?? '') ?></p>
                                <p class="text-dark-400"><?= !empty($conv['converted_at']) ? formatDateTime($conv['converted_at']) : '' ?></p>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($reportType === 'blotter'): ?>
    <!-- ═══════════════════════════════════════════ -->
    <!-- Blotter Hearings Section -->
    <!-- ═══════════════════════════════════════════ -->
    <div class="mt-6 bg-white rounded-xl border border-gray-100 shadow-sm p-6">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2">
                <svg class="w-5 h-5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                <h3 class="text-sm font-semibold text-dark-800">Blotter Hearings</h3>
            </div>
        </div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <?php
            // Determine escalation state for visual indicators
            $allNotAttended = true;
            for ($hn = 1; $hn <= 3; $hn++):
                $hearing = $hearingsByNumber[$hn] ?? null;
                $ordinal = ['1st', '2nd', '3rd'][$hn - 1];
                $statusClass = 'bg-gray-100 text-gray-600';
                $statusLabel = 'Not Set';
                $isEscalated = false;
                if ($hearing) {
                    $statusLabel = $hearing['hearing_status'];
                    switch ($hearing['hearing_status']) {
                        case 'Scheduled': $statusClass = 'bg-blue-100 text-blue-700'; break;
                        case 'Completed': $statusClass = 'bg-green-100 text-green-700'; break;
                        case 'Cancelled': $statusClass = 'bg-red-100 text-red-700'; break;
                        case 'Not Attended': $statusClass = 'bg-orange-100 text-orange-700'; break;
                        case 'Not Resolved': $statusClass = 'bg-purple-100 text-purple-700'; break;
                    }
                }
                if ($hn > 1) {
                    $prevHearing = $hearingsByNumber[$hn - 1] ?? null;
                    if ($prevHearing && in_array($prevHearing['hearing_status'], ['Not Attended', 'Not Resolved']) && !$hearing) {
                        $isEscalated = true;
                    }
                }
                // Track if all 3 are Not Attended or Not Resolved
                if (!$hearing || !in_array($hearing['hearing_status'], ['Not Attended', 'Not Resolved'])) {
                    $allNotAttended = false;
                }
            ?>
            <button type="button" onclick='openHearingModal(<?= $hn ?>, <?= json_encode($hearing) ?>)'
                class="group relative p-4 border-2 <?= $isEscalated ? 'border-orange-300 bg-orange-50/30' : 'border-gray-200' ?> rounded-xl hover:border-indigo-400 hover:shadow-md transition-all text-left">
                <div class="flex items-center justify-between mb-2">
                    <span class="text-sm font-bold text-dark-800"><?= $ordinal ?> Hearing</span>
                    <div class="flex items-center gap-1.5">
                        <?php if ($hn > 1 && in_array($hearingsByNumber[$hn - 1]['hearing_status'] ?? '', ['Not Attended', 'Not Resolved']) && $hearing && $hearing['hearing_date']): ?>
                            <span title="Hearing letter available" class="inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-teal-100 text-teal-700">
                                <svg class="w-3 h-3 mr-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                                Letter
                            </span>
                        <?php endif; ?>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold <?= $statusClass ?>"><?= $statusLabel ?></span>
                    </div>
                </div>
                <?php if ($hearing && $hearing['hearing_date']): ?>
                    <p class="text-xs text-dark-500"><?= date('M j, Y', strtotime($hearing['hearing_date'])) ?><?= $hearing['hearing_time'] ? ' at ' . date('g:i A', strtotime($hearing['hearing_time'])) : '' ?></p>
                    <?php if ($hearing['hearing_venue']): ?>
                        <p class="text-xs text-dark-400 truncate mt-0.5"><?= h($hearing['hearing_venue']) ?></p>
                    <?php endif; ?>
                <?php elseif ($isEscalated): ?>
                    <p class="text-xs text-orange-600 font-medium">⚠ Escalated — Schedule required</p>
                <?php else: ?>
                    <p class="text-xs text-dark-400">Click to schedule</p>
                <?php endif; ?>
                <div class="absolute top-3 right-3 opacity-0 group-hover:opacity-100 transition-opacity">
                    <svg class="w-4 h-4 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"></path></svg>
                </div>
            </button>
            <?php endfor; ?>
        </div>

        <?php
        // ─── 2nd/3rd Hearing Letter Auto-Prompt Banners ───
        for ($prompt = 2; $prompt <= 3; $prompt++):
            $prevH = $hearingsByNumber[$prompt - 1] ?? null;
            $currH = $hearingsByNumber[$prompt] ?? null;
            $prevOrd = ['1st', '2nd', '3rd'][$prompt - 2];
            $currOrd = ['1st', '2nd', '3rd'][$prompt - 1];
            if ($prevH && in_array($prevH['hearing_status'], ['Not Attended', 'Not Resolved']) && $currH && $currH['hearing_date']):
        ?>
        <div class="mt-4 p-4 bg-gradient-to-r from-amber-50 to-orange-50 border-2 border-amber-200 rounded-xl">
            <div class="flex items-center justify-between flex-wrap gap-3">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-amber-100 rounded-xl flex items-center justify-center flex-shrink-0">
                        <svg class="w-5 h-5 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    </div>
                    <div>
                        <p class="text-sm font-bold text-amber-800"><?= $prevOrd ?> Hearing Not Attended — <?= $currOrd ?> Hearing Letter Available</p>
                        <p class="text-xs text-amber-600">The respondent did not attend the <?= $prevOrd ?> Hearing. A formal <?= $currOrd ?> Hearing letter with escalation notice is ready to generate.</p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="openHearingLetterPreviewDirect(<?= $prompt ?>)"
                        class="inline-flex items-center gap-2 px-4 py-2.5 bg-amber-600 text-white rounded-xl text-sm font-semibold hover:bg-amber-700 transition-colors shadow-sm">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        Generate <?= $currOrd ?> Hearing Letter
                    </button>
                </div>
            </div>
        </div>
        <?php endif; endfor; ?>

        <?php
        // Check if all 3 hearings exist and are Not Attended → show endorsement button
        $showEndorsement = true;
        for ($ch = 1; $ch <= 3; $ch++) {
            $chk = $hearingsByNumber[$ch] ?? null;
            if (!$chk || !in_array($chk['hearing_status'], ['Not Attended', 'Not Resolved'])) { $showEndorsement = false; break; }
        }
        if ($showEndorsement): ?>
        <div class="mt-4 p-4 bg-gradient-to-r from-red-50 to-orange-50 border-2 border-red-200 rounded-xl">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-red-100 rounded-xl flex items-center justify-center">
                        <svg class="w-5 h-5 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
                    </div>
                    <div>
                        <p class="text-sm font-bold text-red-800">All Hearings Not Attended</p>
                        <p class="text-xs text-red-600">This case is eligible for endorsement to the Municipal Trial Court.</p>
                    </div>
                </div>
                <div class="flex items-center gap-2">
                    <button type="button" onclick="openEndorsementLetterPreview()"
                        class="inline-flex items-center gap-2 px-4 py-2.5 bg-red-600 text-white rounded-xl text-sm font-semibold hover:bg-red-700 transition-colors shadow-sm">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        Generate Endorsement Letter
                    </button>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($incident['latitude'] && $incident['longitude']): ?>
    <script src="https://cdn.jsdelivr.net/npm/@turf/turf@6/turf.min.js"></script>
    <script>
    (function() {
        const lat = <?= $incident['latitude'] ?>;
        const lng = <?= $incident['longitude'] ?>;
        const boundaryRaw = <?= $viewBoundaryGeoJson ? $viewBoundaryGeoJson : 'null' ?>;
        const zonesRaw = <?= json_encode($viewZonesData) ?>;

        const streetTile = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', { attribution: '© OSM' });
        const satTile = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { attribution: '© Esri' });

        const incMap = L.map('incidentMap', { layers: [streetTile] }).setView([lat, lng], 15);
        let currentTile = 'street';

        document.getElementById('viewTileToggle').addEventListener('click', function() {
            if (currentTile === 'street') {
                incMap.removeLayer(streetTile); incMap.addLayer(satTile);
                this.textContent = 'Street'; currentTile = 'satellite';
            } else {
                incMap.removeLayer(satTile); incMap.addLayer(streetTile);
                this.textContent = 'Satellite'; currentTile = 'street';
            }
        });

        // Boundary layer
        if (boundaryRaw) {
            try {
                const boundaryGeo = typeof boundaryRaw === 'string' ? JSON.parse(boundaryRaw) : boundaryRaw;
                const boundaryCoords = boundaryGeo.type === 'Feature' ? boundaryGeo.geometry.coordinates : (boundaryGeo.type === 'Polygon' ? boundaryGeo.coordinates : null);

                if (boundaryCoords) {
                    // World mask
                    const outerRing = [[-90,-180],[-90,180],[90,180],[90,-180],[-90,-180]];
                    const innerRing = boundaryCoords[0].map(c => [c[1], c[0]]);
                    L.polygon([outerRing, innerRing], { color: 'transparent', fillColor: '#ffffff', fillOpacity: 0.7 }).addTo(incMap);

                    // Boundary outline
                    L.geoJSON(boundaryGeo, { style: { color: '#3b82f6', weight: 2.5, fillOpacity: 0.03, dashArray: '6 4' } }).addTo(incMap);
                }

                // Zones with risk colors
                const riskColors = { high: '#ef4444', moderate: '#f59e0b', low: '#22c55e' };
                zonesRaw.forEach(z => {
                    if (!z.geojson) return;
                    try {
                        let zoneGeo = typeof z.geojson === 'string' ? JSON.parse(z.geojson) : z.geojson;
                        const risk = (z.effective_risk || 'low').toLowerCase();
                        const color = riskColors[risk] || '#94a3b8';

                        // Clip zone to boundary
                        if (boundaryCoords) {
                            try {
                                const bPoly = turf.polygon(boundaryCoords);
                                const zFeature = zoneGeo.type === 'Feature' ? zoneGeo : { type: 'Feature', geometry: zoneGeo, properties: {} };
                                const clipped = turf.intersect(zFeature, bPoly);
                                if (clipped) zoneGeo = clipped;
                            } catch(e) {}
                        }

                        const isCurrentZone = z.id == <?= (int)$incident['zone_id'] ?>;
                        L.geoJSON(zoneGeo, {
                            style: {
                                color: color,
                                weight: isCurrentZone ? 3 : 1.5,
                                fillColor: color,
                                fillOpacity: isCurrentZone ? 0.35 : 0.15,
                                dashArray: isCurrentZone ? '' : '3 3'
                            }
                        }).bindTooltip(`<strong>${z.name || 'Zone'}</strong><br>Risk: ${risk.charAt(0).toUpperCase() + risk.slice(1)}`, { sticky: true, className: 'leaflet-tooltip' }).addTo(incMap);
                    } catch(e) {}
                });
            } catch(e) { console.warn('Boundary parse error:', e); }
        }

        // Incident marker (on top)
        const marker = L.marker([lat, lng], { zIndexOffset: 1000 }).addTo(incMap);
        marker.bindPopup('<strong><?= h($incident['incident_id']) ?></strong><br><?= h($incident['category'] ?? '') ?>').openPopup();

        setTimeout(() => incMap.invalidateSize(), 300);
    })();
    </script>
<?php endif; ?>

<!-- Auto-trigger deletion when navigating with #delete hash -->
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.location.hash === '#delete') {
            // Admin: direct delete button
            const adminBtn = document.querySelector('form button[name="delete_incident"]');
            // Clerk: request deletion button
            const clerkBtn = document.querySelector('form button[name="request_deletion"]');
            const btn = adminBtn || clerkBtn;
            if (btn) {
                const form = btn.closest('form');
                const isAdmin = !!adminBtn;
                confirmAction({
                    title: isAdmin ? 'Delete Incident' : 'Request Deletion',
                    message: isAdmin ? 'Are you sure you want to permanently delete this incident? This action cannot be undone.' : 'Request deletion of this incident? An admin must approve it before it is removed.',
                    confirmText: isAdmin ? 'Delete' : 'Request Deletion',
                    style: 'danger',
                    submitName: isAdmin ? 'delete_incident' : 'request_deletion',
                    form: form
                });
            }
            history.replaceState(null, '', window.location.pathname + window.location.search);
        }
    });
</script>

<!-- ═══════════════════════════════════════════ -->
<!-- Export / Print Preview Modal -->
<!-- ═══════════════════════════════════════════ -->
<div id="exportPrintModal" class="fixed inset-0 z-[9999] hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" onclick="closeExportPrintModal()"></div>
    <div class="absolute inset-4 sm:inset-8 lg:inset-16 bg-white rounded-2xl shadow-2xl flex flex-col overflow-hidden z-10">
        <!-- Modal Header -->
        <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 bg-gray-50 flex-shrink-0" id="exportPrintModalHeader">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-emerald-100 rounded-xl flex items-center justify-center">
                    <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                </div>
                <div>
                    <h3 class="text-lg font-semibold text-gray-800"><?= $typeLabel ?> Report Preview</h3>
                    <p class="text-xs text-gray-500"><?= h($incident['incident_id']) ?></p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button type="button" onclick="downloadAsPDF()"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    Download PDF
                </button>
                <button type="button" onclick="printReportPreview()"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                    Print
                </button>
                <button onclick="closeExportPrintModal()" class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>
        <!-- Modal Body — Formal Letter Preview -->
        <div class="flex-1 overflow-y-auto p-6 bg-gray-100" id="exportPrintModalBody">
            <div id="reportPreviewContent" class="max-w-[700px] mx-auto bg-white shadow-lg border border-gray-200" style="padding: 60px 72px; font-family: 'Times New Roman', serif; min-height: 900px; position: relative;">

                <!-- Letterhead -->
                <div class="flex items-start gap-3 mb-1">
                    <div class="flex-shrink-0">
                        <?php if ($previewBarangayLogoUrl): ?>
                            <img src="<?= h($previewBarangayLogoUrl) ?>" alt="Logo" class="w-16 h-16 rounded object-cover border border-gray-200">
                        <?php else: ?>
                            <div class="w-16 h-16 bg-gray-100 rounded flex items-center justify-center">
                                <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="text-center flex-1">
                        <p class="text-xs text-gray-500 tracking-wider">Republic of the Philippines</p>
                        <p class="text-xs text-gray-500">Province of Quezon</p>
                        <p class="text-xs text-gray-500">Municipality of Candelaria</p>
                        <p class="text-sm font-bold text-gray-900 mt-1">Barangay <?= h($previewBarangayName) ?></p>
                        <p class="text-xs text-gray-500 italic">Office of the Punong Barangay</p>
                    </div>
                </div>
                <div class="border-t-2 border-gray-800 mt-3 mb-6"></div>

                <!-- Date -->
                <p class="text-right text-sm text-gray-800 mb-6"><?= date('F j, Y') ?></p>

                <!-- Title -->
                <h1 class="text-center text-lg font-bold text-gray-900 mb-1 tracking-wide"><?= $reportType === 'blotter' ? 'BLOTTER REPORT' : 'INCIDENT REPORT' ?></h1>
                <p class="text-center text-xs text-gray-500 mb-6">Ref. No.: <?= h($incident['incident_id']) ?></p>

                <!-- Body -->
                <div class="text-sm leading-relaxed text-gray-800 space-y-4">
                    <p class="text-justify indent-8">
                        <?php if ($reportType === 'blotter'): ?>
                            This is to certify that a blotter complaint (Record No. <?= h($incident['incident_id']) ?>) has been filed and recorded at the Office of Barangay <?= h($previewBarangayName) ?>, Municipality of Candelaria, Province of Quezon. The details of said complaint are as follows:
                        <?php else: ?>
                            This is to certify that an incident report (Record No. <?= h($incident['incident_id']) ?>) has been filed and recorded at the Office of Barangay <?= h($previewBarangayName) ?>, Municipality of Candelaria, Province of Quezon. The details of said incident are as follows:
                        <?php endif; ?>
                    </p>

                    <!-- Details Table -->
                    <table class="w-full text-sm border border-gray-300 my-4">
                        <tbody>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 w-1/3 border-r border-gray-200">Record No.</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['incident_id']) ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Title</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['title'] ?? '—') ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Category</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['category'] ?? '—') ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Priority</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['priority'] ?? '—') ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Status</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['status'] ?? '—') ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Date of Incident</td><td class="px-3 py-2 text-gray-800"><?= $incidentFull['incident_date'] ? date('F j, Y', strtotime($incidentFull['incident_date'])) : '—' ?><?= !empty($incidentFull['incident_time']) ? ' at ' . date('g:i A', strtotime($incidentFull['incident_time'])) : '' ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Location (Zone)</td><td class="px-3 py-2 text-gray-800"><?= h($incident['zone_name'] ?? '—') ?></td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Barangay</td><td class="px-3 py-2 text-gray-800"><?= h($previewBarangayName) ?></td></tr>
                            <?php if (!empty($incidentFull['complainant_name'])): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Complainant</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['complainant_name']) ?></td></tr>
                            <?php endif; ?>
                            <?php if (!empty($incidentFull['respondent_name'])): ?>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Respondent</td><td class="px-3 py-2 text-gray-800"><?= h($incidentFull['respondent_name']) ?></td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>

                    <?php if (!empty($incidentFull['description'])): ?>
                    <div>
                        <p class="font-bold text-gray-700 mb-1">Details / Description:</p>
                        <div class="border border-gray-300 rounded px-3 py-2">
                            <p class="text-sm text-gray-800 whitespace-pre-wrap"><?= h($incidentFull['description']) ?></p>
                        </div>
                    </div>
                    <?php endif; ?>

                    <p class="text-justify indent-8 mt-4">
                        <?php if ($reportType === 'blotter'): ?>
                            This blotter report is issued for record and reference purposes, and may be used in connection with any legal action or proceedings arising from the subject matter herein.
                        <?php else: ?>
                            This incident report is issued for record and reference purposes, and may be used in connection with any investigation or proceedings arising from the subject matter herein.
                        <?php endif; ?>
                    </p>
                </div>

                <!-- Signatory -->
                <div class="mt-12">
                    <p class="text-sm text-gray-800 mb-8">Respectfully submitted,</p>
                    <div class="flex justify-between gap-8">
                        <div class="flex-1">
                            <div class="border-t border-gray-800 w-56 mb-1"></div>
                            <p class="text-sm font-bold text-gray-900"><?= h($previewCaptainName ?: 'Punong Barangay') ?></p>
                            <p class="text-xs text-gray-500">Punong Barangay</p>
                            <p class="text-xs text-gray-500"><?= h($previewBarangayName) ?>, Candelaria, Quezon</p>
                        </div>
                        <div class="flex-1">
                            <div class="border-t border-gray-800 w-56 mb-1"></div>
                            <p class="text-sm font-bold text-gray-900"><?= h(!empty($incidentFull['complainant_name']) ? $incidentFull['complainant_name'] : 'Complainant') ?></p>
                            <p class="text-xs text-gray-500">Complainant</p>
                        </div>
                    </div>
                </div>

                <!-- Footer -->
                <div class="absolute bottom-4 left-[72px] right-[72px] border-t border-gray-200 pt-2 text-center">
                    <p class="text-[9px] text-gray-400">Generated by SmartTanod — Barangay Incident Monitoring System · <?= date('Y') ?></p>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($reportType === 'blotter'): ?>
<!-- ═══════════════════════════════════════════ -->
<!-- Hearing Modal -->
<!-- ═══════════════════════════════════════════ -->
<div id="hearingModal" class="fixed inset-0 z-[9999] hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" onclick="closeHearingModal()"></div>
    <div class="flex items-center justify-center min-h-full p-4">
    <div class="relative w-full max-w-[560px] bg-white rounded-2xl shadow-2xl flex flex-col overflow-hidden z-10 max-h-[90vh]">
        <!-- Header -->
        <div class="bg-gradient-to-r from-indigo-600 to-indigo-700 px-6 py-5 flex-shrink-0">
            <div class="flex items-center justify-between">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 bg-white bg-opacity-20 rounded-xl flex items-center justify-center">
                        <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                    </div>
                    <div>
                        <h2 class="text-base font-bold text-white" id="hearingModalTitle">1st Hearing</h2>
                        <p class="text-indigo-200 text-xs mt-0.5"><?= h($incident['incident_id']) ?></p>
                    </div>
                </div>
                <button onclick="closeHearingModal()" class="w-8 h-8 bg-white bg-opacity-20 hover:bg-opacity-30 rounded-lg flex items-center justify-center transition-colors">
                    <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>
        <!-- Body -->
        <div class="flex-1 overflow-y-auto px-6 py-5">
            <!-- Blotter Summary -->
            <div class="bg-gray-50 rounded-xl p-4 mb-5 border border-gray-100">
                <h4 class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-2">Complaint Details</h4>
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div><dt class="text-xs text-gray-400">Complainant</dt><dd class="font-medium text-gray-800"><?= h($incident['complainant_name'] ?? '—') ?></dd></div>
                    <div><dt class="text-xs text-gray-400">Respondent</dt><dd class="font-medium text-gray-800"><?= h($incident['respondent_name'] ?? '—') ?></dd></div>
                    <div><dt class="text-xs text-gray-400">Category</dt><dd class="font-medium text-gray-800"><?= h($incident['category'] ?? '—') ?></dd></div>
                    <div><dt class="text-xs text-gray-400">Date Filed</dt><dd class="font-medium text-gray-800"><?= $incident['incident_date'] ? date('M j, Y', strtotime($incident['incident_date'])) : '—' ?></dd></div>
                </dl>
                <?php if (!empty($incident['description'])): ?>
                <div class="mt-3 pt-3 border-t border-gray-200">
                    <dt class="text-xs text-gray-400 mb-1">Description</dt>
                    <dd class="text-xs text-gray-700 leading-relaxed line-clamp-3"><?= h(substr($incident['description'], 0, 200)) ?><?= strlen($incident['description']) > 200 ? '...' : '' ?></dd>
                </div>
                <?php endif; ?>
            </div>

            <!-- Hearing Form -->
            <form method="POST" id="hearingForm">
                <?= csrfField() ?>
                <input type="hidden" name="save_hearing" value="1">
                <input type="hidden" name="hearing_id" id="hearingFormId" value="">
                <input type="hidden" name="hearing_number" id="hearingFormNumber" value="">

                <h4 class="text-xs font-semibold text-gray-500 uppercase tracking-wide mb-3">Hearing Schedule</h4>
                <div class="grid grid-cols-2 gap-4 mb-4">
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Date</label>
                        <input type="date" name="hearing_date" id="hearingFormDate"
                            class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-600 mb-1">Time</label>
                        <input type="time" name="hearing_time" id="hearingFormTime"
                            class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                    </div>
                </div>
                <div class="mb-4">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Venue</label>
                    <input type="text" name="hearing_venue" id="hearingFormVenue" placeholder="e.g. Barangay Hall"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                </div>
                <div class="mb-4">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Status</label>
                    <select name="hearing_status" id="hearingFormStatus"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                        <option value="Scheduled">Scheduled</option>
                        <option value="Completed">Completed</option>
                        <option value="Not Attended">Not Attended</option>
                        <option value="Not Resolved">Not Resolved – Proceed to Next Hearing</option>
                        <option value="Cancelled">Cancelled</option>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Notes</label>
                    <textarea name="hearing_notes" id="hearingFormNotes" rows="3" placeholder="Optional notes..."
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none resize-none"></textarea>
                </div>
            </form>
        </div>
        <!-- Footer -->
        <div class="px-6 py-4 flex gap-3 flex-shrink-0 border-t border-gray-100 bg-white">
            <button type="button" onclick="document.getElementById('hearingForm').submit()"
                class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                Save Hearing
            </button>
            <button type="button" onclick="openHearingLetterPreview()"
                class="inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-teal-600 text-white rounded-xl text-sm font-semibold hover:bg-teal-700 transition-colors shadow-sm" id="btnGenerateHearingLetter">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                Hearing Letter
            </button>
            <button type="button" onclick="closeHearingModal()"
                class="px-4 py-2.5 border border-gray-300 text-gray-600 rounded-xl text-sm hover:bg-gray-50 transition-colors">Cancel</button>
        </div>
    </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════ -->
<!-- Hearing Letter Preview Modal -->
<!-- ═══════════════════════════════════════════ -->
<div id="hearingLetterModal" class="fixed inset-0 z-[10000] hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" onclick="closeHearingLetterModal()"></div>
    <div class="absolute inset-4 sm:inset-8 lg:inset-16 bg-white rounded-2xl shadow-2xl flex flex-col overflow-hidden z-10">
        <!-- Header -->
        <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 bg-gray-50 flex-shrink-0" id="hearingLetterModalHeader">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-teal-100 rounded-xl flex items-center justify-center">
                    <svg class="w-5 h-5 text-teal-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                </div>
                <div>
                    <h3 class="text-lg font-semibold text-gray-800">Notice of Hearing</h3>
                    <p class="text-xs text-gray-500" id="hearingLetterSubtitle"></p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <a id="hearingLetterDocxBtn" href="#"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    Export DOCX
                </a>
                <button type="button" onclick="printHearingLetter()"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                    Print
                </button>
                <button onclick="closeHearingLetterModal()" class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>
        <!-- Body -->
        <div class="flex-1 overflow-y-auto p-6 bg-gray-100" id="hearingLetterModalBody">
            <div id="hearingLetterContent" class="max-w-[700px] mx-auto bg-white shadow-lg border border-gray-200" style="padding: 60px 72px; font-family: 'Times New Roman', serif; min-height: 900px; position: relative;">
                <!-- Will be populated by JS -->
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<script>
// ─── Map z-index suppression ───
function suppressMap() {
    const mapEl = document.getElementById('incidentMap');
    if (mapEl) {
        mapEl.style.position = 'relative';
        mapEl.style.zIndex = '0';
        mapEl.style.pointerEvents = 'none';
    }
    // Disable Leaflet interactions
    document.querySelectorAll('.leaflet-container').forEach(function(c) {
        const m = c._leaflet_map;
        if (!m) return;
        m.dragging.disable(); m.touchZoom.disable();
        m.scrollWheelZoom.disable(); m.doubleClickZoom.disable();
        if (m.tap) m.tap.disable();
    });
}
function restoreMap() {
    const mapEl = document.getElementById('incidentMap');
    if (mapEl) {
        mapEl.style.zIndex = '';
        mapEl.style.pointerEvents = '';
    }
    document.querySelectorAll('.leaflet-container').forEach(function(c) {
        const m = c._leaflet_map;
        if (!m) return;
        m.dragging.enable(); m.touchZoom.enable();
        m.scrollWheelZoom.enable(); m.doubleClickZoom.enable();
        if (m.tap) m.tap.enable();
    });
}

// ─── Export / Print Modal ───
function openExportPrintModal() {
    suppressMap();
    document.getElementById('exportPrintModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}
function closeExportPrintModal() {
    document.getElementById('exportPrintModal').classList.add('hidden');
    document.body.style.overflow = '';
    restoreMap();
}
// ─── Iframe-based Print Utility (no popup blockers, no buffering) ───
const PRINT_STYLES = `
    body { margin: 0; padding: 40px 60px; font-family: 'Times New Roman', serif; color: #111; }
    * { box-sizing: border-box; }
    table { border-collapse: collapse; width: 100%; }
    td, th { padding: 6px 10px; font-size: 13px; vertical-align: top; }
    .border { border: 1px solid #ccc; } .border-b { border-bottom: 1px solid #ddd; }
    .border-r { border-right: 1px solid #ddd; } .border-t { border-top: 1px solid #333; }
    .border-t-2 { border-top: 2px solid #333; } .font-bold { font-weight: 700; }
    .text-center { text-align: center; } .text-right { text-align: right; }
    .text-justify { text-align: justify; }
    .text-xs { font-size: 11px; } .text-sm { font-size: 13px; } .text-lg { font-size: 18px; }
    .indent-8 { text-indent: 2em; } .tracking-wide { letter-spacing: 0.5px; }
    .mb-1 { margin-bottom: 4px; } .mb-6 { margin-bottom: 24px; }
    .mt-1 { margin-top: 4px; } .mt-3 { margin-top: 12px; } .mt-4 { margin-top: 16px; }
    .mt-12 { margin-top: 48px; } .mb-8 { margin-bottom: 32px; }
    .gap-3 { gap: 12px; } .gap-8 { gap: 32px; }
    .flex { display: flex; } .items-start { align-items: flex-start; }
    .items-center { align-items: center; } .flex-1 { flex: 1; }
    .flex-shrink-0 { flex-shrink: 0; } .justify-between { justify-content: space-between; }
    .w-56 { width: 224px; } .px-3 { padding: 0 12px; } .py-2 { padding: 8px 0; }
    .rounded { border-radius: 4px; } .whitespace-pre-wrap { white-space: pre-wrap; }
    img { max-width: 64px; max-height: 64px; object-fit: cover; border-radius: 4px; border: 1px solid #ddd; }
    p { margin: 0 0 4px; } h1 { margin: 0 0 4px; }
    @media print {
        @page { margin: 0.8in; }
        body { padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
`;

function iframePrint(contentHtml, title) {
    // Reuse or create hidden iframe
    let frame = document.getElementById('smarttanod-print-frame');
    if (!frame) {
        frame = document.createElement('iframe');
        frame.id = 'smarttanod-print-frame';
        frame.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:0;height:0;border:none;';
        document.body.appendChild(frame);
    }
    const doc = frame.contentDocument || frame.contentWindow.document;
    doc.open();
    doc.write('<!DOCTYPE html><html><head><title>' + (title || 'Print') + '</title>');
    doc.write('<style>' + PRINT_STYLES + '</style>');
    doc.write('</head><body>');
    doc.write(contentHtml);
    doc.write('</body></html>');
    doc.close();
    // Wait for images to load before printing
    const imgs = doc.querySelectorAll('img');
    let loaded = 0;
    const total = imgs.length;
    function tryPrint() {
        loaded++;
        if (loaded >= total) {
            setTimeout(function() { frame.contentWindow.print(); }, 150);
        }
    }
    if (total === 0) {
        setTimeout(function() { frame.contentWindow.print(); }, 150);
    } else {
        imgs.forEach(function(img) {
            if (img.complete) { tryPrint(); }
            else { img.onload = tryPrint; img.onerror = tryPrint; }
        });
    }
}

function printReportPreview() {
    const content = document.getElementById('reportPreviewContent');
    if (!content) return;
    iframePrint(content.outerHTML, 'Print Report');
}

function downloadAsPDF() {
    // Open the export preview modal first so user can see the content
    openExportPrintModal();
    // Then trigger print (user selects "Save as PDF" in print dialog)
    setTimeout(() => {
        const content = document.getElementById('reportPreviewContent');
        if (content) iframePrint(content.outerHTML, '<?= h($incident['incident_id'] ?? "Report") ?> - PDF');
    }, 300);
}

document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeExportPrintModal(); } });

<?php if ($reportType === 'blotter'): ?>
// ─── Hearing Modal ───
let currentHearingNumber = 1;
let currentHearingData = null;
const hearingsData = <?= json_encode($hearingsByNumber) ?>;
const blotterDescription = <?= json_encode($incident['description'] ?? '') ?>;
const respondentName = <?= json_encode($incident['respondent_name'] ?? 'the respondent') ?>;

function openHearingModal(num, data) {
    currentHearingNumber = num;
    currentHearingData = data;
    const ordinals = ['1st', '2nd', '3rd'];
    document.getElementById('hearingModalTitle').textContent = ordinals[num - 1] + ' Hearing';
    document.getElementById('hearingFormNumber').value = num;
    document.getElementById('hearingFormId').value = data ? (data.id || '') : '';
    document.getElementById('hearingFormDate').value = data ? (data.hearing_date || '') : '';
    document.getElementById('hearingFormTime').value = data ? (data.hearing_time || '') : '';
    document.getElementById('hearingFormVenue').value = data ? (data.hearing_venue || '') : '';
    document.getElementById('hearingFormStatus').value = data ? (data.hearing_status || 'Scheduled') : 'Scheduled';
    document.getElementById('hearingFormNotes').value = data ? (data.notes || '') : '';

    // Show/hide generate letter button based on whether hearing has date
    const letterBtn = document.getElementById('btnGenerateHearingLetter');
    letterBtn.style.display = (data && data.hearing_date) ? '' : 'none';

    suppressMap();
    document.getElementById('hearingModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeHearingModal() {
    document.getElementById('hearingModal').classList.add('hidden');
    document.body.style.overflow = '';
    restoreMap();
}

// ─── Direct Hearing Letter Preview (bypasses hearing form modal) ───
function openHearingLetterPreviewDirect(hearingNum) {
    currentHearingNumber = hearingNum;
    currentHearingData = hearingsData[String(hearingNum)] || hearingsData[hearingNum];
    if (!currentHearingData || !currentHearingData.hearing_date) {
        alert('Please schedule the hearing date first before generating the letter.');
        return;
    }
    suppressMap();
    openHearingLetterPreview();
}

// ─── Hearing Letter Preview ───
function openHearingLetterPreview() {
    const ordinals = ['1st', '2nd', '3rd'];
    const ordinal = ordinals[currentHearingNumber - 1];
    const data = currentHearingData;

    if (!data || !data.hearing_date) {
        alert('Please save the hearing date first before generating the letter.');
        return;
    }

    const hearingDate = new Date(data.hearing_date + 'T00:00:00').toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
    const hearingTime = data.hearing_time ? new Date('2000-01-01T' + data.hearing_time).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true }) : '—';
    const venue = data.hearing_venue || 'Barangay Hall';
    const generatedDate = new Date().toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });

    // Build DOCX export URL
    const docxUrl = '<?= APP_URL ?>/api/export_hearing_letter.php?id=<?= $incident['id'] ?>&hearing_number=' + currentHearingNumber;
    document.getElementById('hearingLetterDocxBtn').href = docxUrl;
    document.getElementById('hearingLetterSubtitle').textContent = ordinal + ' Hearing · <?= h($incident['incident_id']) ?>';

    // Build dynamic escalation text based on hearing number
    let escalationHtml = '';
    const safeRespondent = respondentName.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    if (currentHearingNumber >= 2) {
        const prev1 = hearingsData['1'] || hearingsData[1];
        if (prev1 && prev1.hearing_status === 'Not Attended') {
            const prev1Date = prev1.hearing_date ? new Date(prev1.hearing_date + 'T00:00:00').toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'}) : '—';
            if (currentHearingNumber === 2) {
                escalationHtml = `<p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
                    Records show that the respondent, <strong>${safeRespondent}</strong>, was duly notified but <strong>failed to appear</strong> during the <strong>1st Hearing</strong> scheduled on <strong>${prev1Date}</strong>. In view of the foregoing, this office hereby issues a summons for a <strong>2nd Hearing</strong> to afford the parties another opportunity for mediation and/or amicable settlement of the above-mentioned complaint.
                </p>`;
            } else if (currentHearingNumber === 3) {
                const prev2 = hearingsData['2'] || hearingsData[2];
                const prev2Date = (prev2 && prev2.hearing_date) ? new Date(prev2.hearing_date + 'T00:00:00').toLocaleDateString('en-US', {year:'numeric',month:'long',day:'numeric'}) : '—';
                const prev2NotAttended = prev2 && prev2.hearing_status === 'Not Attended';
                escalationHtml = `<p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
                    Records show that the respondent, <strong>${safeRespondent}</strong>, was duly notified but <strong>failed to appear</strong> during the <strong>1st Hearing</strong> scheduled on <strong>${prev1Date}</strong>${prev2NotAttended ? ` and the <strong>2nd Hearing</strong> scheduled on <strong>${prev2Date}</strong>` : ''}. This constitutes the <strong>final hearing notice</strong>. Failure to appear may result in the issuance of a Certificate to File Action and endorsement of this case to the proper court for appropriate action pursuant to the Katarungang Pambarangay Law.
                </p>`;
            }
        }
    }

    // Build description section
    let descriptionHtml = '';
    if (blotterDescription) {
        const safeDesc = blotterDescription.replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/\n/g,'<br>');
        descriptionHtml = `
            <div style="margin:16px 0">
                <p style="font-size:13px;font-weight:700;color:#555;margin-bottom:8px">Nature of the Complaint:</p>
                <div style="border:1px solid #ccc;border-radius:4px;padding:12px 16px">
                    <p style="font-size:13px;color:#222;line-height:1.6;text-align:justify">${safeDesc}</p>
                </div>
            </div>`;
    }

    // Build letter content
    const logoHtml = <?= $previewBarangayLogoUrl ? "'" . '<img src=\"' . h($previewBarangayLogoUrl) . '\" alt=\"Logo\" style=\"width:64px;height:64px;border-radius:4px;object-fit:cover;border:1px solid #ddd\">' . "'" : "'<div style=\"width:64px;height:64px;background:#f3f4f6;border-radius:4px;display:flex;align-items:center;justify-content:center\"><svg width=\"32\" height=\"32\" fill=\"none\" stroke=\"#9ca3af\" viewBox=\"0 0 24 24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z\"></path></svg></div>'" ?>;

    const html = `
        <div style="display:flex;align-items:flex-start;gap:12px;margin-bottom:4px">
            <div style="flex-shrink:0">${logoHtml}</div>
            <div style="text-align:center;flex:1">
                <p style="font-size:11px;color:#6b7280;letter-spacing:1px">Republic of the Philippines</p>
                <p style="font-size:11px;color:#6b7280">Province of Quezon</p>
                <p style="font-size:11px;color:#6b7280">Municipality of Candelaria</p>
                <p style="font-size:14px;font-weight:700;color:#111;margin-top:4px">Barangay <?= addslashes(h($previewBarangayName)) ?></p>
                <p style="font-size:11px;color:#6b7280;font-style:italic">Office of the Punong Barangay</p>
            </div>
        </div>
        <div style="border-top:2px solid #333;margin-top:12px;margin-bottom:24px"></div>
        <p style="text-align:right;font-size:13px;color:#333;margin-bottom:24px">${generatedDate}</p>
        <h1 style="text-align:center;font-size:18px;font-weight:700;color:#000;letter-spacing:1px;margin-bottom:4px">NOTICE OF HEARING</h1>
        <p style="text-align:center;font-size:11px;color:#6b7280;margin-bottom:24px">${ordinal} Hearing · Ref. No.: <?= addslashes(h($incident['incident_id'])) ?></p>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
            This is to formally notify the concerned parties that a <strong>${ordinal} hearing</strong> has been scheduled in connection with the blotter complaint (Record No. <?= addslashes(h($incident['incident_id'])) ?>) filed at the Office of Barangay <?= addslashes(h($previewBarangayName)) ?>, Municipality of Candelaria, Province of Quezon.
        </p>

        ${escalationHtml}

        <table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:13px">
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;width:35%;border-right:1px solid #ddd;border:1px solid #ccc">Complainant</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['complainant_name'] ?? '—')) ?></td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Respondent</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['respondent_name'] ?? '—')) ?></td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Category</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['category'] ?? '—')) ?></td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Hearing Date</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc">${hearingDate}</td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Hearing Time</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc">${hearingTime}</td></tr>
            <tr><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Venue</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc">${venue}</td></tr>
        </table>

        ${descriptionHtml}

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-top:16px;margin-bottom:16px">
            Both parties are hereby directed to appear before the Office of the Punong Barangay on the date and time stated above for the purpose of mediation and/or conciliation of the above-mentioned complaint. Failure to appear may result in appropriate action as provided under the Katarungang Pambarangay Law.
        </p>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:40px">
            This notice is issued for compliance and information purposes.
        </p>

        <p style="font-size:13px;color:#333;margin-bottom:32px">Respectfully,</p>
        <div style="display:flex;justify-content:space-between;gap:32px">
            <div style="flex:1">
                <div style="border-top:1px solid #333;width:224px;margin-bottom:4px"></div>
                <p style="font-size:13px;font-weight:700;color:#111"><?= addslashes(h($previewCaptainName ?: 'Punong Barangay')) ?></p>
                <p style="font-size:11px;color:#6b7280">Punong Barangay</p>
                <p style="font-size:11px;color:#6b7280"><?= addslashes(h($previewBarangayName)) ?>, Candelaria, Quezon</p>
            </div>
            <div style="flex:1">
                <div style="border-top:1px solid #333;width:224px;margin-bottom:4px"></div>
                <p style="font-size:13px;font-weight:700;color:#111"><?= addslashes(h(!empty($incident['complainant_name']) ? $incident['complainant_name'] : 'Complainant')) ?></p>
                <p style="font-size:11px;color:#6b7280">Complainant</p>
            </div>
        </div>
        <div style="position:absolute;bottom:16px;left:72px;right:72px;border-top:1px solid #ddd;padding-top:8px;text-align:center">
            <p style="font-size:9px;color:#aaa">Generated by SmartTanod — Barangay Incident Monitoring System · ${new Date().getFullYear()}</p>
        </div>
    `;

    document.getElementById('hearingLetterContent').innerHTML = html;
    document.getElementById('hearingLetterModal').classList.remove('hidden');
}

// ─── Endorsement Letter Preview (when all 3 hearings are Not Attended) ───
function openEndorsementLetterPreview() {
    const generatedDate = new Date().toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });

    const logoHtml = <?= $previewBarangayLogoUrl ? "'" . '<img src=\"' . h($previewBarangayLogoUrl) . '\" alt=\"Logo\" style=\"width:64px;height:64px;border-radius:4px;object-fit:cover;border:1px solid #ddd\">' . "'" : "'<div style=\"width:64px;height:64px;background:#f3f4f6;border-radius:4px;display:flex;align-items:center;justify-content:center\"><svg width=\"32\" height=\"32\" fill=\"none\" stroke=\"#9ca3af\" viewBox=\"0 0 24 24\"><path stroke-linecap=\"round\" stroke-linejoin=\"round\" stroke-width=\"2\" d=\"M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z\"></path></svg></div>'" ?>;

    const html = `
        <div style="display:flex;align-items:flex-start;gap:12px;margin-bottom:4px">
            <div style="flex-shrink:0">${logoHtml}</div>
            <div style="text-align:center;flex:1">
                <p style="font-size:11px;color:#6b7280;letter-spacing:1px">Republic of the Philippines</p>
                <p style="font-size:11px;color:#6b7280">Province of Quezon</p>
                <p style="font-size:11px;color:#6b7280">Municipality of Candelaria</p>
                <p style="font-size:14px;font-weight:700;color:#111;margin-top:4px">Barangay <?= addslashes(h($previewBarangayName)) ?></p>
                <p style="font-size:11px;color:#6b7280;font-style:italic">Office of the Punong Barangay</p>
            </div>
        </div>
        <div style="border-top:2px solid #333;margin-top:12px;margin-bottom:24px"></div>
        <p style="text-align:right;font-size:13px;color:#333;margin-bottom:24px">${generatedDate}</p>
        <h1 style="text-align:center;font-size:18px;font-weight:700;color:#000;letter-spacing:1px;margin-bottom:4px">LETTER OF ENDORSEMENT</h1>
        <p style="text-align:center;font-size:11px;color:#6b7280;margin-bottom:8px">To the Municipal Trial Court · Candelaria, Quezon</p>
        <p style="text-align:center;font-size:11px;color:#6b7280;margin-bottom:24px">Ref. No.: <?= addslashes(h($incident['incident_id'])) ?></p>

        <p style="font-size:13px;color:#222;font-weight:700;margin-bottom:16px">TO WHOM IT MAY CONCERN:</p>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
            This is to formally endorse the blotter complaint (Record No. <?= addslashes(h($incident['incident_id'])) ?>) filed at the Office of Barangay <?= addslashes(h($previewBarangayName)) ?>, Municipality of Candelaria, Province of Quezon, to the Honorable Municipal Trial Court for appropriate action and resolution.
        </p>

        <table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:13px">
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;width:35%;border-right:1px solid #ddd;border:1px solid #ccc">Complainant</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['complainant_name'] ?? '—')) ?></td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Respondent</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['respondent_name'] ?? '—')) ?></td></tr>
            <tr style="border-bottom:1px solid #ddd"><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Category</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes(h($incident['category'] ?? '—')) ?></td></tr>
            <tr><td style="padding:8px 12px;font-weight:700;color:#555;border-right:1px solid #ddd;border:1px solid #ccc">Date Filed</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= $incident['incident_date'] ? date('F j, Y', strtotime($incident['incident_date'])) : '—' ?></td></tr>
        </table>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
            The above-mentioned complaint has undergone three (3) scheduled hearings before this office under the Katarungang Pambarangay proceedings. Despite due notice and summons, the respondent <strong><?= addslashes(h($incident['respondent_name'] ?? 'the respondent')) ?></strong> failed to appear in all three hearings, specifically:
        </p>

        <table style="width:100%;border-collapse:collapse;margin:16px 0;font-size:13px">
            <tr style="background:#f9fafb"><th style="padding:8px 12px;text-align:left;font-weight:700;color:#555;border:1px solid #ccc">Hearing</th><th style="padding:8px 12px;text-align:left;font-weight:700;color:#555;border:1px solid #ccc">Date</th><th style="padding:8px 12px;text-align:left;font-weight:700;color:#555;border:1px solid #ccc">Status</th></tr>
            <?php
            $hearingOrdinals = ['1st', '2nd', '3rd'];
            for ($hl = 1; $hl <= 3; $hl++):
                $hlData = $hearingsByNumber[$hl] ?? null;
                $hlDate = ($hlData && $hlData['hearing_date']) ? date('F j, Y', strtotime($hlData['hearing_date'])) : '—';
            ?>
            <tr><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= $hearingOrdinals[$hl-1] ?> Hearing</td><td style="padding:8px 12px;color:#222;border:1px solid #ccc"><?= addslashes($hlDate) ?></td><td style="padding:8px 12px;color:#b91c1c;font-weight:600;border:1px solid #ccc">Not Attended</td></tr>
            <?php endfor; ?>
        </table>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:16px">
            In view of the foregoing, and pursuant to Section 412(b) of Republic Act No. 7160 (Local Government Code of 1991) and the Revised Katarungang Pambarangay Law, this office certifies that no settlement or resolution was reached at the barangay level, and hereby endorses this case to the proper court for adjudication.
        </p>

        <p style="font-size:13px;color:#222;text-align:justify;text-indent:2em;margin-bottom:40px">
            This endorsement is issued upon the request of the complainant for whatever legal purpose it may serve.
        </p>

        <p style="font-size:13px;color:#333;margin-bottom:32px">Respectfully,</p>
        <div style="display:flex;justify-content:space-between;gap:32px">
            <div style="flex:1">
                <div style="border-top:1px solid #333;width:224px;margin-bottom:4px"></div>
                <p style="font-size:13px;font-weight:700;color:#111"><?= addslashes(h($previewCaptainName ?: 'Punong Barangay')) ?></p>
                <p style="font-size:11px;color:#6b7280">Punong Barangay</p>
                <p style="font-size:11px;color:#6b7280"><?= addslashes(h($previewBarangayName)) ?>, Candelaria, Quezon</p>
            </div>
            <div style="flex:1">
                <div style="border-top:1px solid #333;width:224px;margin-bottom:4px"></div>
                <p style="font-size:13px;font-weight:700;color:#111"><?= addslashes(h(!empty($incident['complainant_name']) ? $incident['complainant_name'] : 'Complainant')) ?></p>
                <p style="font-size:11px;color:#6b7280">Complainant</p>
            </div>
        </div>
        <div style="position:absolute;bottom:16px;left:72px;right:72px;border-top:1px solid #ddd;padding-top:8px;text-align:center">
            <p style="font-size:9px;color:#aaa">Generated by SmartTanod — Barangay Incident Monitoring System · ${new Date().getFullYear()}</p>
        </div>
    `;

    document.getElementById('hearingLetterContent').innerHTML = html;
    document.getElementById('hearingLetterSubtitle').textContent = 'Endorsement to Municipal Trial Court · <?= h($incident['incident_id']) ?>';
    document.getElementById('hearingLetterDocxBtn').href = '<?= APP_URL ?>/api/export_endorsement.php?id=<?= $incident['id'] ?>';
    document.getElementById('hearingLetterModal').classList.remove('hidden');
}

function closeHearingLetterModal() {
    document.getElementById('hearingLetterModal').classList.add('hidden');
}

function printHearingLetter() {
    const content = document.getElementById('hearingLetterContent');
    if (!content) return;
    iframePrint(content.innerHTML, 'Print Hearing Letter');
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
        if (!document.getElementById('hearingLetterModal').classList.contains('hidden')) {
            closeHearingLetterModal();
        } else if (!document.getElementById('hearingModal').classList.contains('hidden')) {
            closeHearingModal();
        }
    }
});
<?php endif; ?>
</script>

<style>
@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}
/* Ensure Leaflet map layers don't break modal z-index */
.leaflet-pane { z-index: 1 !important; }
.leaflet-top, .leaflet-bottom { z-index: 2 !important; }
</style>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>