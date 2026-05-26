<?php
/**
 * SmartTanod - Evidence Gallery
 * - Barangay-scoped for non-admin users
 * - Admin: full CRUD + barangay filter + deletion approval
 * - Inline AJAX upload with drag-and-drop & multi-file
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

$pageTitle = 'Evidence';
$admin = isAdmin();
$barangayId = $_SESSION['barangay_id'] ?? 0;
$scopeToBarangay = !isSuperAdmin() && $barangayId;

// ─── Handle admin direct delete (POST) ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_evidence']) && isAdminLevel()) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $evidenceId = intval($_POST['evidence_id'] ?? 0);
    if ($evidenceId) {
        // Barangay Admin: verify evidence belongs to their barangay
        if (!isSuperAdmin() && $barangayId) {
            $checkStmt = $pdo->prepare("SELECT e.id FROM evidence e JOIN incidents i ON e.incident_id = i.id JOIN zones z ON i.zone_id = z.id WHERE e.id = ? AND z.barangay_id = ?");
            $checkStmt->execute([$evidenceId, $barangayId]);
            if (!$checkStmt->fetch()) {
                setFlash('error', 'Access denied. You can only delete evidence from your barangay.');
                redirect('evidence/index.php');
            }
        }
        $stmt = $pdo->prepare("SELECT file_path FROM evidence WHERE id = ?");
        $stmt->execute([$evidenceId]);
        $ev = $stmt->fetch();
        if ($ev) {
            $filePath = UPLOAD_DIR . $ev['file_path'];
            if (file_exists($filePath)) @unlink($filePath);
            $pdo->prepare("DELETE FROM evidence WHERE id = ?")->execute([$evidenceId]);
            // Clean up any pending approval requests for this evidence
            $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'evidence' AND entity_id = ?")->execute([$evidenceId]);
            setFlash('success', 'Evidence deleted.');
        }
    }
    redirect('evidence/index.php' . (isSuperAdmin() && !empty($_GET['barangay_id']) ? '?barangay_id=' . intval($_GET['barangay_id']) : ''));
}

// ─── Handle clerk deletion request (creates approval request) ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_evidence_deletion'] ) && !isAdminLevel()) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $evidenceId = intval($_POST['evidence_id'] ?? 0);
    if ($evidenceId) {
        // Fetch evidence info for request_data
        $evStmt = $pdo->prepare("SELECT e.file_path, e.file_type, i.incident_id as inc_id, z.barangay_id FROM evidence e LEFT JOIN incidents i ON e.incident_id = i.id LEFT JOIN zones z ON i.zone_id = z.id WHERE e.id = ?");
        $evStmt->execute([$evidenceId]);
        $evInfo = $evStmt->fetch();
        if ($evInfo) {
            // Check if there's already a pending request for this evidence
            $existCheck = $pdo->prepare("SELECT id FROM approval_requests WHERE entity_type = 'evidence' AND entity_id = ? AND status = 'pending'");
            $existCheck->execute([$evidenceId]);
            if (!$existCheck->fetch()) {
                $requestData = json_encode([
                    'file_path' => $evInfo['file_path'],
                    'file_type' => $evInfo['file_type'],
                    'incident_id' => $evInfo['inc_id']
                ]);
                $pdo->prepare(
                    "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('evidence', ?, 'delete', ?, ?, 'pending', ?)"
                )->execute([$evidenceId, $_SESSION['user_id'] ?? 0, $requestData, $evInfo['barangay_id'] ?? $barangayId]);
                setFlash('success', 'Deletion request submitted for approval.');
            } else {
                setFlash('error', 'A deletion request for this evidence is already pending.');
            }
        }
    }
    redirect('evidence/index.php');
}

// ─── Handle update evidence (reassign incident) — all roles ───
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_evidence'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $evidenceId = intval($_POST['evidence_id'] ?? 0);
    $newIncidentId = intval($_POST['new_incident_id'] ?? 0);
    if ($evidenceId && $newIncidentId) {
        // Non-super-admin: verify evidence belongs to their barangay
        if (!isSuperAdmin() && $barangayId) {
            $checkStmt = $pdo->prepare("SELECT e.id FROM evidence e JOIN incidents i ON e.incident_id = i.id JOIN zones z ON i.zone_id = z.id WHERE e.id = ? AND z.barangay_id = ?");
            $checkStmt->execute([$evidenceId, $barangayId]);
            if (!$checkStmt->fetch()) {
                setFlash('error', 'Access denied. You can only edit evidence from your barangay.');
                redirect('evidence/index.php');
            }
        }
        $pdo->prepare("UPDATE evidence SET incident_id = ? WHERE id = ?")->execute([$newIncidentId, $evidenceId]);
        setFlash('success', 'Evidence updated.');
    }
    redirect('evidence/index.php' . (!empty($_GET['barangay_id']) ? '?barangay_id=' . intval($_GET['barangay_id']) : ''));
}

// ─── Filters ───
$where = ["1=1"];
$params = [];

// Barangay scoping
if ($scopeToBarangay) {
    $where[] = "e.incident_id IN (SELECT i2.id FROM incidents i2 JOIN zones z2 ON i2.zone_id = z2.id WHERE z2.barangay_id = ?)";
    $params[] = $barangayId;
}

// Super Admin barangay filter
$filterBarangayId = 0;
if (isSuperAdmin() && !empty($_GET['barangay_id'])) {
    $filterBarangayId = intval($_GET['barangay_id']);
    if ($filterBarangayId) {
        $where[] = "e.incident_id IN (SELECT i2.id FROM incidents i2 JOIN zones z2 ON i2.zone_id = z2.id WHERE z2.barangay_id = ?)";
        $params[] = $filterBarangayId;
    }
}

if (!empty($_GET['incident_id'])) {
    $where[] = "e.incident_id = ?";
    $params[] = intval($_GET['incident_id']);
}
if (!empty($_GET['file_type'])) {
    if ($_GET['file_type'] === 'image') {
        $where[] = "e.file_type LIKE 'image%'";
    } elseif ($_GET['file_type'] === 'video') {
        $where[] = "e.file_type LIKE 'video%'";
    } elseif ($_GET['file_type'] === 'pdf') {
        $where[] = "e.file_type = 'application/pdf'";
    }
}
if (!empty($_GET['date'])) {
    $where[] = "DATE(e.created_at) = ?";
    $params[] = $_GET['date'];
}

// Incident category filter
if (!empty($_GET['incident_category'])) {
    $where[] = "i.category = ? AND i.report_type = 'incident'";
    $params[] = $_GET['incident_category'];
}
// Blotter category filter
if (!empty($_GET['blotter_category'])) {
    $where[] = "i.category = ? AND i.report_type = 'blotter'";
    $params[] = $_GET['blotter_category'];
}

// Search filter — search by incident ID or title
$searchQuery = trim($_GET['search'] ?? '');
if ($searchQuery !== '') {
    $where[] = "(i.incident_id LIKE ? OR i.title LIKE ? OR i.category LIKE ?)";
    $searchLike = '%' . $searchQuery . '%';
    $params[] = $searchLike;
    $params[] = $searchLike;
    $params[] = $searchLike;
}

$whereClause = implode(' AND ', $where);

$stmt = $pdo->prepare("SELECT e.*, u.name as uploader_name, i.incident_id as inc_id, b.name as barangay_name
    FROM evidence e
    LEFT JOIN users u ON e.uploaded_by = u.id
    LEFT JOIN incidents i ON e.incident_id = i.id
    LEFT JOIN zones z ON i.zone_id = z.id
    LEFT JOIN barangays b ON z.barangay_id = b.id
    WHERE $whereClause
    ORDER BY e.created_at DESC");
$stmt->execute($params);
$evidence = $stmt->fetchAll();

// Get incidents for filter dropdown (scoped)
if ($scopeToBarangay) {
    $incStmt = $pdo->prepare("SELECT i.id, i.incident_id FROM incidents i JOIN zones z ON i.zone_id = z.id WHERE z.barangay_id = ? ORDER BY i.incident_id DESC");
    $incStmt->execute([$barangayId]);
    $incidents = $incStmt->fetchAll();
} else {
    $incidents = $pdo->query("SELECT id, incident_id FROM incidents ORDER BY incident_id DESC")->fetchAll();
}

// Get barangays for admin filter
$barangays = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $barangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
}

// Count pending evidence deletion requests (approval_requests table) for info badge
$pendingDeletions = 0;
if ($admin) {
    $pendingDelSql = "SELECT COUNT(*) FROM approval_requests WHERE entity_type = 'evidence' AND status = 'pending'";
    $pendingDelParams = [];
    if (!isSuperAdmin() && $barangayId) {
        $pendingDelSql .= " AND barangay_id = ?";
        $pendingDelParams[] = $barangayId;
    }
    $pdStmt = $pdo->prepare($pendingDelSql);
    $pdStmt->execute($pendingDelParams);
    $pendingDeletions = (int)$pdStmt->fetchColumn();
}

// For clerk: get IDs of evidence with pending deletion requests
$pendingEvidenceIds = [];
if (!$admin) {
    $peStmt = $pdo->prepare("SELECT entity_id FROM approval_requests WHERE entity_type = 'evidence' AND status = 'pending' AND requested_by = ?");
    $peStmt->execute([$_SESSION['user_id'] ?? 0]);
    $pendingEvidenceIds = array_column($peStmt->fetchAll(), 'entity_id');
}

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<!-- Inline Upload Zone -->
<div id="uploadZone" class="mb-6">
    <div class="bg-white rounded-xl border-2 border-dashed border-gray-300 shadow-sm p-6 hover:border-blue-400 transition-all cursor-pointer relative"
         onclick="document.getElementById('ajaxFileInput').click()" id="dropArea">
        <div class="flex flex-col sm:flex-row items-center gap-4" id="uploadPrompt">
            <div class="w-12 h-12 bg-blue-50 rounded-xl flex items-center justify-center flex-shrink-0">
                <svg class="w-6 h-6 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
            </div>
            <div class="text-center sm:text-left flex-1">
                <p class="text-sm font-medium text-dark-700" data-i18n="evidence.upload">Drop files here or click to upload evidence</p>
                <p class="text-xs text-dark-400 mt-0.5">Images, Videos, PDF, WebP • Max 25MB each • Images auto-compressed</p>
            </div>
            <div class="flex items-center gap-3">
                <?php if (empty($incidents)): ?>
                <span class="px-3 py-2 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-700 font-medium">No incidents found — create an incident first</span>
                <?php else: ?>
                <div class="relative" id="uploadIncidentContainer" onclick="event.stopPropagation()">
                    <input type="hidden" id="uploadIncidentSelect" value="">
                    <div class="flex items-center gap-1">
                        <div class="relative flex-1">
                            <svg class="absolute left-2.5 top-1/2 -translate-y-1/2 w-3.5 h-3.5 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            <input type="text" id="uploadIncidentSearch" autocomplete="off"
                                class="w-full pl-8 pr-7 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                                placeholder="Search incident...">
                            <button type="button" id="uploadIncidentClear" class="absolute right-2 top-1/2 -translate-y-1/2 text-gray-300 hover:text-gray-500 hidden" onclick="event.stopPropagation(); clearUploadIncident()">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                    </div>
                    <div id="uploadIncidentDropdown" class="absolute top-full right-0 mt-1 w-80 bg-white border border-gray-200 rounded-xl shadow-xl z-50 hidden max-h-64 overflow-y-auto">
                        <div id="uploadIncidentResults"></div>
                        <div id="uploadIncidentLoading" class="hidden px-4 py-3 text-center text-xs text-gray-400">
                            <svg class="animate-spin inline-block w-4 h-4 mr-1" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                            Searching...
                        </div>
                        <div id="uploadIncidentEmpty" class="hidden px-4 py-3 text-center text-xs text-gray-400">No incidents found</div>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <input type="file" id="ajaxFileInput" multiple accept="image/*,video/*,.pdf,.webp" class="hidden">
    </div>
    <!-- Upload progress area -->
    <div id="uploadProgress" class="space-y-2 mt-3 hidden"></div>
</div>

<!-- Filters -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
    <form method="GET" class="flex flex-wrap gap-4 items-end">
        <!-- Search Bar with Live Autocomplete -->
        <div class="flex-1 min-w-[200px] relative" id="evidenceSearchContainer">
            <label class="block text-xs font-medium text-gray-600 mb-1" data-i18n="btn.search">Search</label>
            <div class="relative">
                <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                <input type="text" name="search" id="evidenceSearch" value="<?= h($searchQuery) ?>" placeholder="Search by incident ID, title, or category..." class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" autocomplete="off" data-i18n="filter.search">
            </div>
            <!-- Live Search Dropdown -->
            <div id="evidenceSearchDropdown" class="absolute top-full left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl z-50 hidden max-h-72 overflow-y-auto">
                <div id="evidenceSearchResults"></div>
                <div id="evidenceSearchLoading" class="hidden px-4 py-3 text-center text-xs text-gray-400">
                    <svg class="animate-spin inline-block w-4 h-4 mr-2" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                    Searching...
                </div>
                <div id="evidenceSearchEmpty" class="hidden px-4 py-3 text-center text-xs text-gray-400">No incidents found</div>
            </div>
        </div>
        <?php if (isSuperAdmin()): ?>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Barangay</label>
            <select name="barangay_id" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="">All Barangays</option>
                <?php foreach ($barangays as $brgy): ?>
                <option value="<?= $brgy['id'] ?>" <?= $filterBarangayId == $brgy['id'] ? 'selected' : '' ?>><?= h($brgy['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Incident Category</label>
            <select name="incident_category" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="">All</option>
                <?php foreach (['Theft','Robbery','Assault','Fire','Flood','Traffic Accident','Public Disturbance','Drug-Related','Vandalism','Emergency','Other'] as $cat): ?>
                <option value="<?= h($cat) ?>" <?= ($_GET['incident_category'] ?? '') === $cat ? 'selected' : '' ?>><?= h($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Blotter Category</label>
            <select name="blotter_category" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="">All</option>
                <?php foreach (['Dispute','Complaint','Mediation Case','Harassment','Verbal Abuse','Property Damage Claim','Domestic Dispute','Threat','Trespassing','Other'] as $cat): ?>
                <option value="<?= h($cat) ?>" <?= ($_GET['blotter_category'] ?? '') === $cat ? 'selected' : '' ?>><?= h($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Type</label>
            <select name="file_type" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="">All</option>
                <option value="image" <?= ($_GET['file_type'] ?? '') === 'image' ? 'selected' : '' ?>>Images</option>
                <option value="video" <?= ($_GET['file_type'] ?? '') === 'video' ? 'selected' : '' ?>>Videos</option>
                <option value="pdf" <?= ($_GET['file_type'] ?? '') === 'pdf' ? 'selected' : '' ?>>PDFs</option>
            </select>
        </div>
        <div>
            <label class="block text-xs font-medium text-gray-600 mb-1">Date</label>
            <input type="date" name="date" value="<?= h($_GET['date'] ?? '') ?>" class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
        </div>
        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors" data-i18n="btn.filter">Filter</button>
        <a href="<?= APP_URL ?>/evidence/index.php" class="px-4 py-2 border border-gray-300 rounded-lg text-sm hover:bg-gray-50 transition-colors" data-i18n="btn.clear">Clear</a>
    </form>
</div>

<!-- Evidence Count & Pending Deletions -->
<div class="flex justify-between items-center mb-4">
    <div class="flex items-center gap-3">
        <h3 class="text-sm font-semibold text-dark-800" data-i18n="evidence.files"><?= count($evidence) ?> Evidence Files</h3>
        <?php if ($admin && $pendingDeletions > 0): ?>
        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-700 border border-yellow-200">
            <svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
            <?= $pendingDeletions ?> pending deletion<?= $pendingDeletions > 1 ? 's' : '' ?>
        </span>
        <?php endif; ?>
    </div>
</div>

<!-- Evidence Grid -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4" id="evidenceGrid">
    <?php if (empty($evidence)): ?>
    <div class="col-span-full bg-white rounded-xl border border-gray-100 shadow-sm p-12 text-center" id="emptyState">
        <svg class="w-12 h-12 text-gray-300 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
        <p class="text-dark-400 text-sm" data-i18n="evidence.no_files">No evidence files found</p>
    </div>
    <?php else: foreach ($evidence as $ev):
        $fileUrl = APP_URL . '/uploads/' . $ev['file_path'];
        $isImage = strpos($ev['file_type'], 'image') === 0;
        $isVideo = strpos($ev['file_type'], 'video') === 0;
        $isPdf = $ev['file_type'] === 'application/pdf';
        $hasPendingDeletion = in_array($ev['id'], $pendingEvidenceIds) || !empty($ev['deletion_requested']);
    ?>
    <div class="bg-white rounded-xl border <?= $hasPendingDeletion ? 'border-yellow-300 ring-1 ring-yellow-200' : 'border-gray-100' ?> shadow-sm overflow-hidden group hover:shadow-md transition-shadow">
        <!-- Preview -->
        <div class="relative h-48 bg-gray-100 flex items-center justify-center cursor-pointer"
            <?php if ($isImage): ?>onclick="openLightbox('<?= h($fileUrl) ?>', 'image')"
            <?php elseif ($isVideo): ?>onclick="openLightbox('<?= h($fileUrl) ?>', 'video')"
            <?php endif; ?>>

            <?php if ($isImage): ?>
            <img src="<?= h($fileUrl) ?>" alt="Evidence" class="w-full h-full object-cover" loading="lazy">
            <div class="absolute inset-0 bg-black bg-opacity-0 group-hover:bg-opacity-20 transition-all flex items-center justify-center">
                <svg class="w-8 h-8 text-white opacity-0 group-hover:opacity-100 transition-opacity" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7"></path></svg>
            </div>
            <?php elseif ($isVideo): ?>
            <div class="relative w-full h-full bg-gray-800 flex items-center justify-center">
                <video src="<?= h($fileUrl) ?>" class="w-full h-full object-cover" preload="metadata"></video>
                <div class="absolute inset-0 flex items-center justify-center">
                    <div class="w-14 h-14 bg-white bg-opacity-90 rounded-full flex items-center justify-center shadow-lg group-hover:scale-110 transition-transform">
                        <svg class="w-7 h-7 text-blue-600 ml-1" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"></path></svg>
                    </div>
                </div>
            </div>
            <?php elseif ($isPdf): ?>
            <a href="<?= h($fileUrl) ?>" target="_blank" class="flex flex-col items-center justify-center text-dark-400 w-full h-full hover:bg-gray-50 transition-colors">
                <svg class="w-12 h-12 mb-2 text-red-400" fill="currentColor" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1v5h5L13 3z"></path></svg>
                <span class="text-xs font-medium">PDF Document</span>
                <span class="text-[10px] text-blue-500 mt-1 underline">Click to view</span>
            </a>
            <?php endif; ?>

            <?php if ($hasPendingDeletion): ?>
            <div class="absolute top-2 right-2">
                <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-yellow-100 text-yellow-700 border border-yellow-200 shadow-sm">
                    <svg class="w-3 h-3 mr-0.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>
                    Pending Delete
                </span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Info -->
        <div class="p-3">
            <div class="flex items-center justify-between mb-1">
                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium <?= $isImage ? 'bg-blue-50 text-blue-700' : ($isVideo ? 'bg-purple-50 text-purple-700' : 'bg-red-50 text-red-700') ?>">
                    <?= $isImage ? 'Image' : ($isVideo ? 'Video' : 'PDF') ?>
                </span>
                <?php if ($ev['inc_id']): ?>
                <span class="text-xs text-dark-400 font-mono"><?= h($ev['inc_id']) ?></span>
                <?php endif; ?>
            </div>
            <?php if (isSuperAdmin() && !empty($ev['barangay_name'])): ?>
            <p class="text-xs text-blue-500 font-medium mt-0.5"><?= h($ev['barangay_name']) ?></p>
            <?php endif; ?>
            <p class="text-xs text-dark-400 mt-1">By <?= h($ev['uploader_name'] ?? 'Unknown') ?></p>
            <p class="text-xs text-dark-300"><?= formatDate($ev['created_at']) ?></p>

            <div class="flex items-center gap-1 mt-2 pt-2 border-t border-gray-100">
                <a href="<?= h($fileUrl) ?>" download class="flex-1 text-center px-2 py-1.5 text-xs text-dark-500 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors">
                    Download
                </a>

                <!-- Edit button — all roles -->
                <button onclick="openEditModal(<?= $ev['id'] ?>, <?= $ev['incident_id'] ?>)" class="flex-1 text-center px-2 py-1.5 text-xs text-dark-500 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-colors">
                    Edit
                </button>

                <?php if ($admin): ?>
                <!-- Admin: Direct delete (always available) -->
                <form method="POST" class="flex-1">
                    <?= csrfField() ?>
                    <input type="hidden" name="evidence_id" value="<?= $ev['id'] ?>">
                    <button type="submit" name="delete_evidence" value="1" onclick="event.preventDefault(); confirmAction({title:'Delete Evidence', message:'Are you sure you want to delete this evidence file? This action cannot be undone.', confirmText:'Delete', style:'danger', submitName:'delete_evidence', form:this.closest('form')})" class="w-full px-2 py-1.5 text-xs text-dark-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
                        Delete
                    </button>
                </form>

                <?php else: ?>
                <!-- Clerk: Request deletion (requires approval) -->
                <?php if ($hasPendingDeletion): ?>
                <span class="flex-1 text-center px-2 py-1.5 text-[10px] text-yellow-600 font-medium">Awaiting Approval</span>
                <?php else: ?>
                <form method="POST" class="flex-1">
                    <?= csrfField() ?>
                    <input type="hidden" name="evidence_id" value="<?= $ev['id'] ?>">
                    <button type="submit" name="request_evidence_deletion" value="1" onclick="event.preventDefault(); confirmAction({title:'Request Deletion', message:'Request deletion of this evidence file? An admin must approve it.', confirmText:'Request Deletion', style:'danger', submitName:'request_evidence_deletion', form:this.closest('form')})" class="w-full px-2 py-1.5 text-xs text-dark-500 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
                        Delete
                    </button>
                </form>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; endif; ?>
</div>

<!-- Edit Evidence Modal — all roles -->
<div id="editModal" class="gov-modal-overlay hidden" onclick="if(event.target===this) closeEditModal()">
    <div class="gov-modal">
        <div class="gov-modal-header">
            <h3 class="gov-modal-title">Edit Evidence</h3>
            <button class="gov-modal-close" onclick="closeEditModal()">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="evidence_id" id="editEvidenceId">
            <input type="hidden" name="new_incident_id" id="editIncidentValue">
            <div class="gov-modal-body" style="padding-bottom:8px">
                <div class="gov-form-group">
                    <label class="gov-form-label">Linked Incident</label>
                    <div class="relative" id="editIncidentContainer">
                        <div class="relative">
                            <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            <input type="text" id="editIncidentSearch" autocomplete="off"
                                class="w-full pl-9 pr-8 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                                placeholder="Search incident..." required>
                            <button type="button" id="editIncidentClear" class="absolute right-2.5 top-1/2 -translate-y-1/2 text-gray-300 hover:text-gray-500 hidden" onclick="clearEditIncident()">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                            </button>
                        </div>
                        <div id="editIncidentDropdown" class="absolute top-full left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl z-50 hidden max-h-56 overflow-y-auto">
                            <div id="editIncidentResults"></div>
                            <div id="editIncidentLoading" class="hidden px-4 py-3 text-center text-xs text-gray-400">Searching...</div>
                            <div id="editIncidentEmpty" class="hidden px-4 py-3 text-center text-xs text-gray-400">No incidents found</div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="gov-modal-footer">
                <button type="button" onclick="closeEditModal()" class="gov-btn gov-btn-cancel">Cancel</button>
                <button type="submit" name="update_evidence" value="1" class="gov-btn gov-btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Lightbox Modal -->
<div id="lightboxModal" class="fixed inset-0 bg-black bg-opacity-90 z-50 hidden flex items-center justify-center" onclick="closeLightbox(event)">
    <button onclick="closeLightbox()" class="absolute top-4 right-4 text-white hover:text-gray-300 z-10">
        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
    </button>
    <div id="lightboxContent" class="max-w-5xl max-h-[90vh] w-full mx-4" onclick="event.stopPropagation()">
        <!-- Content injected by JS -->
    </div>
</div>

<script>
// ─── Lightbox ───
function openLightbox(url, type) {
    const modal = document.getElementById('lightboxModal');
    const content = document.getElementById('lightboxContent');
    if (type === 'image') {
        content.innerHTML = '<img src="' + url + '" class="max-w-full max-h-[85vh] mx-auto rounded-lg shadow-2xl" alt="Evidence">';
    } else if (type === 'video') {
        content.innerHTML = '<video src="' + url + '" controls autoplay class="max-w-full max-h-[85vh] mx-auto rounded-lg shadow-2xl" style="outline:none"></video>';
    }
    modal.classList.remove('hidden');
    document.body.style.overflow = 'hidden';
}

function closeLightbox(e) {
    // Allow closing via overlay click OR direct call (no event)
    if (e && e.target !== document.getElementById('lightboxModal')) return;
    const modal = document.getElementById('lightboxModal');
    modal.classList.add('hidden');
    document.getElementById('lightboxContent').innerHTML = '';
    document.body.style.overflow = '';
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        document.getElementById('lightboxModal').classList.add('hidden');
        document.getElementById('lightboxContent').innerHTML = '';
        document.body.style.overflow = '';
    }
});

// ─── Edit Modal (all roles) ───
// Map incident DB ids to incident_ids for display
const incidentMap = <?= json_encode(array_column($incidents, 'incident_id', 'id')) ?>;

function openEditModal(evidenceId, incidentId) {
    document.getElementById('editEvidenceId').value = evidenceId;
    document.getElementById('editIncidentValue').value = incidentId;
    // Set search input to show current incident ID
    const displayId = incidentMap[incidentId] || '';
    document.getElementById('editIncidentSearch').value = displayId;
    if (displayId) {
        document.getElementById('editIncidentClear').classList.remove('hidden');
    }
    document.getElementById('editModal').classList.remove('hidden');
    setTimeout(() => document.getElementById('editIncidentSearch').focus(), 100);
}

function closeEditModal(e) {
    document.getElementById('editModal').classList.add('hidden');
    document.getElementById('editIncidentSearch').value = '';
    document.getElementById('editIncidentValue').value = '';
    document.getElementById('editIncidentClear').classList.add('hidden');
    document.getElementById('editIncidentDropdown').classList.add('hidden');
}

function clearEditIncident() {
    document.getElementById('editIncidentSearch').value = '';
    document.getElementById('editIncidentValue').value = '';
    document.getElementById('editIncidentClear').classList.add('hidden');
    document.getElementById('editIncidentSearch').focus();
}

// ─── Searchable Dropdown Component ───
function createSearchableDropdown(config) {
    const { searchInput, hiddenInput, dropdown, results, loading, empty, clearBtn, appUrl } = config;
    let debounceTimer = null;
    let currentXhr = null;
    let activeIndex = -1;

    searchInput.addEventListener('input', function() {
        const q = this.value.trim();
        clearTimeout(debounceTimer);
        if (q.length < 1) {
            dropdown.classList.add('hidden');
            return;
        }
        debounceTimer = setTimeout(() => doSearch(q), 250);
    });

    searchInput.addEventListener('focus', function() {
        if (this.value.trim().length >= 1 && results.children.length > 0) {
            dropdown.classList.remove('hidden');
        }
    });

    searchInput.addEventListener('keydown', function(e) {
        const items = results.querySelectorAll('.st-search-item');
        if (!items.length) return;
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            activeIndex = Math.min(activeIndex + 1, items.length - 1);
            updateActive(items);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            activeIndex = Math.max(activeIndex - 1, 0);
            updateActive(items);
        } else if (e.key === 'Enter' && activeIndex >= 0) {
            e.preventDefault();
            items[activeIndex]?.click();
        } else if (e.key === 'Escape') {
            dropdown.classList.add('hidden');
        }
    });

    function updateActive(items) {
        items.forEach((el, i) => {
            el.classList.toggle('bg-blue-50', i === activeIndex);
        });
        if (items[activeIndex]) items[activeIndex].scrollIntoView({ block: 'nearest' });
    }

    function doSearch(q) {
        if (currentXhr) currentXhr.abort();
        loading.classList.remove('hidden');
        empty.classList.add('hidden');
        results.innerHTML = '';
        dropdown.classList.remove('hidden');
        activeIndex = -1;

        currentXhr = new XMLHttpRequest();
        currentXhr.open('GET', appUrl + '/api/search_incidents.php?q=' + encodeURIComponent(q) + '&limit=10');
        currentXhr.onload = function() {
            loading.classList.add('hidden');
            try {
                const data = JSON.parse(currentXhr.responseText);
                if (data.results && data.results.length > 0) {
                    empty.classList.add('hidden');
                    renderResults(data.results, q);
                } else {
                    empty.classList.remove('hidden');
                }
            } catch(e) { empty.classList.remove('hidden'); }
        };
        currentXhr.onerror = function() { loading.classList.add('hidden'); empty.classList.remove('hidden'); };
        currentXhr.send();
    }

    function renderResults(items, query) {
        results.innerHTML = '';
        items.forEach(r => {
            const typeColor = r.report_type === 'blotter' ? 'bg-amber-100 text-amber-700' : 'bg-blue-100 text-blue-700';
            const item = document.createElement('div');
            item.className = 'st-search-item flex items-center gap-3 px-4 py-2.5 hover:bg-blue-50 transition-colors border-b border-gray-50 last:border-0 cursor-pointer';
            item.innerHTML = `
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2">
                        <span class="font-mono text-xs text-blue-600 font-semibold">${highlight(r.incident_id, query)}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium ${typeColor}">${r.report_type === 'blotter' ? 'BLT' : 'INC'}</span>
                    </div>
                    <p class="text-xs text-gray-500 truncate mt-0.5">${highlight(r.title || r.category, query)} · ${r.date || ''}</p>
                </div>`;
            item.addEventListener('click', function() {
                hiddenInput.value = r.id;
                searchInput.value = r.incident_id;
                dropdown.classList.add('hidden');
                if (clearBtn) clearBtn.classList.remove('hidden');
            });
            results.appendChild(item);
        });
    }

    function highlight(text, query) {
        if (!text || !query) return text || '';
        const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        return text.replace(new RegExp('(' + escaped + ')', 'gi'), '<mark class="bg-yellow-200 text-yellow-900 rounded px-0.5">$1</mark>');
    }

    // Close on outside click
    document.addEventListener('click', function(e) {
        if (!searchInput.closest('.relative')?.contains(e.target) && !dropdown.contains(e.target)) {
            dropdown.classList.add('hidden');
        }
    });
}

// ─── Initialize Upload Searchable Dropdown ───
const uploadSearchEl = document.getElementById('uploadIncidentSearch');
if (uploadSearchEl) {
    createSearchableDropdown({
        searchInput: uploadSearchEl,
        hiddenInput: document.getElementById('uploadIncidentSelect'),
        dropdown: document.getElementById('uploadIncidentDropdown'),
        results: document.getElementById('uploadIncidentResults'),
        loading: document.getElementById('uploadIncidentLoading'),
        empty: document.getElementById('uploadIncidentEmpty'),
        clearBtn: document.getElementById('uploadIncidentClear'),
        appUrl: '<?= APP_URL ?>'
    });
}

function clearUploadIncident() {
    document.getElementById('uploadIncidentSearch').value = '';
    document.getElementById('uploadIncidentSelect').value = '';
    document.getElementById('uploadIncidentClear').classList.add('hidden');
    document.getElementById('uploadIncidentSearch').focus();
}

// ─── Initialize Edit Modal Searchable Dropdown ───
const editSearchEl = document.getElementById('editIncidentSearch');
if (editSearchEl) {
    createSearchableDropdown({
        searchInput: editSearchEl,
        hiddenInput: document.getElementById('editIncidentValue'),
        dropdown: document.getElementById('editIncidentDropdown'),
        results: document.getElementById('editIncidentResults'),
        loading: document.getElementById('editIncidentLoading'),
        empty: document.getElementById('editIncidentEmpty'),
        clearBtn: document.getElementById('editIncidentClear'),
        appUrl: '<?= APP_URL ?>'
    });
}

// ─── AJAX Upload ───
const dropArea = document.getElementById('dropArea');
const fileInput = document.getElementById('ajaxFileInput');
const progressArea = document.getElementById('uploadProgress');
const grid = document.getElementById('evidenceGrid');

// Drag and drop
['dragenter', 'dragover'].forEach(evt => {
    dropArea.addEventListener(evt, e => {
        e.preventDefault(); e.stopPropagation();
        dropArea.classList.add('border-blue-500', 'bg-blue-50');
    });
});
['dragleave', 'drop'].forEach(evt => {
    dropArea.addEventListener(evt, e => {
        e.preventDefault(); e.stopPropagation();
        dropArea.classList.remove('border-blue-500', 'bg-blue-50');
    });
});

dropArea.addEventListener('drop', e => {
    const files = e.dataTransfer.files;
    if (files.length) uploadFiles(files);
});

fileInput.addEventListener('change', () => {
    if (fileInput.files.length) uploadFiles(fileInput.files);
    fileInput.value = '';
});

function uploadFiles(files) {
    const incidentId = document.getElementById('uploadIncidentSelect').value;
    if (!incidentId) {
        alert('Please select an incident before uploading.');
        return;
    }

    progressArea.classList.remove('hidden');

    // Process all files in parallel with image compression
    Array.from(files).forEach(file => {
        const progressId = 'prog_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5);
        const originalSize = formatFileSize(file.size);
        progressArea.insertAdjacentHTML('beforeend', `
            <div id="${progressId}" class="flex items-center gap-3 p-3 bg-white rounded-lg border border-gray-200 shadow-sm">
                <div class="w-8 h-8 bg-blue-50 rounded-lg flex items-center justify-center flex-shrink-0">
                    <svg class="w-4 h-4 text-blue-500 animate-spin" fill="none" viewBox="0 0 24 24">
                        <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                        <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                    </svg>
                </div>
                <div class="flex-1 min-w-0">
                    <p class="text-sm font-medium text-dark-700 truncate">${file.name}</p>
                    <div class="flex items-center gap-2 mt-0.5">
                        <span class="text-[10px] text-gray-400" id="${progressId}_size">${originalSize}</span>
                        <div class="flex-1 bg-gray-200 rounded-full h-1.5">
                            <div class="bg-blue-500 h-1.5 rounded-full transition-all" style="width: 0%" id="${progressId}_bar"></div>
                        </div>
                    </div>
                </div>
                <span class="text-xs text-dark-400" id="${progressId}_pct">0%</span>
            </div>
        `);

        // Compress images client-side before uploading
        if (file.type.startsWith('image/') && file.size > 500 * 1024) {
            compressImage(file, 1920, 0.8).then(compressedBlob => {
                const sizeEl = document.getElementById(progressId + '_size');
                if (sizeEl) sizeEl.textContent = `${originalSize} → ${formatFileSize(compressedBlob.size)}`;
                doUpload(compressedBlob, file.name, progressId);
            }).catch(() => {
                // Compression failed, upload original
                doUpload(file, file.name, progressId);
            });
        } else {
            doUpload(file, file.name, progressId);
        }
    });
}

// Client-side image compression using Canvas API
function compressImage(file, maxDim, quality) {
    return new Promise((resolve, reject) => {
        const img = new Image();
        const url = URL.createObjectURL(file);
        img.onload = () => {
            URL.revokeObjectURL(url);
            let w = img.width, h = img.height;
            if (w > maxDim || h > maxDim) {
                if (w > h) { h = Math.round(h * maxDim / w); w = maxDim; }
                else { w = Math.round(w * maxDim / h); h = maxDim; }
            }
            const canvas = document.createElement('canvas');
            canvas.width = w; canvas.height = h;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0, w, h);
            canvas.toBlob(blob => {
                if (blob) resolve(blob); else reject();
            }, 'image/jpeg', quality);
        };
        img.onerror = reject;
        img.src = url;
    });
}

function formatFileSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

function doUpload(blob, filename, progressId) {
    const incidentId = document.getElementById('uploadIncidentSelect').value;
    const formData = new FormData();
    formData.append('incident_id', incidentId);
    formData.append('evidence_file', blob, filename);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', '<?= APP_URL ?>/api/upload_evidence.php');

    xhr.upload.addEventListener('progress', e => {
        if (e.lengthComputable) {
            const pct = Math.round((e.loaded / e.total) * 100);
            document.getElementById(progressId + '_bar').style.width = pct + '%';
            document.getElementById(progressId + '_pct').textContent = pct + '%';
        }
    });

    xhr.onload = function() {
        const el = document.getElementById(progressId);
        try {
            const res = JSON.parse(xhr.responseText);
            if (res.success) {
                el.innerHTML = `
                    <div class="w-8 h-8 bg-green-50 rounded-lg flex items-center justify-center flex-shrink-0">
                        <svg class="w-4 h-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                        </svg>
                    </div>
                    <p class="text-sm text-green-700 font-medium">${filename} uploaded successfully</p>
                `;
                const empty = document.getElementById('emptyState');
                if (empty) empty.remove();
                addEvidenceCard(res.evidence);
                setTimeout(() => { el.remove(); checkProgressEmpty(); }, 3000);
            } else {
                el.innerHTML = `
                    <div class="w-8 h-8 bg-red-50 rounded-lg flex items-center justify-center flex-shrink-0">
                        <svg class="w-4 h-4 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                        </svg>
                    </div>
                    <p class="text-sm text-red-700">${filename}: ${res.error}</p>
                `;
            }
        } catch(e) {
            el.innerHTML = '<p class="text-sm text-red-700">Upload failed for ' + filename + '</p>';
        }
    };

    xhr.onerror = function() {
        const el = document.getElementById(progressId);
        el.innerHTML = '<p class="text-sm text-red-700">Network error uploading ' + filename + '</p>';
    };

    xhr.send(formData);
}

function checkProgressEmpty() {
    if (progressArea.children.length === 0) {
        progressArea.classList.add('hidden');
    }
}

function addEvidenceCard(ev) {
    const isImage = ev.file_type.startsWith('image');
    const isVideo = ev.file_type.startsWith('video');
    const isPdf = ev.file_type === 'application/pdf';
    const typeBadge = isImage ? 'Image' : (isVideo ? 'Video' : 'PDF');
    const typeClass = isImage ? 'bg-blue-50 text-blue-700' : (isVideo ? 'bg-purple-50 text-purple-700' : 'bg-red-50 text-red-700');

    let preview = '';
    if (isImage) {
        preview = `<img src="${ev.file_url}" alt="Evidence" class="w-full h-full object-cover" loading="lazy">`;
    } else if (isVideo) {
        preview = `<div class="relative w-full h-full bg-gray-800 flex items-center justify-center">
            <video src="${ev.file_url}" class="w-full h-full object-cover" preload="metadata"></video>
            <div class="absolute inset-0 flex items-center justify-center">
                <div class="w-14 h-14 bg-white bg-opacity-90 rounded-full flex items-center justify-center shadow-lg">
                    <svg class="w-7 h-7 text-blue-600 ml-1" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"></path></svg>
                </div>
            </div>
        </div>`;
    } else {
        preview = `<div class="flex flex-col items-center justify-center text-dark-400">
            <svg class="w-12 h-12 mb-2 text-red-400" fill="currentColor" viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6zm-1 1v5h5L13 3z"></path></svg>
            <span class="text-xs font-medium">PDF Document</span>
        </div>`;
    }

    const card = document.createElement('div');
    card.className = 'bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden group hover:shadow-md transition-shadow animate-fadeIn';
    card.innerHTML = `
        <div class="relative h-48 bg-gray-100 flex items-center justify-center cursor-pointer"
            ${isImage ? `onclick="openLightbox('${ev.file_url}', 'image')"` : ''}
            ${isVideo ? `onclick="openLightbox('${ev.file_url}', 'video')"` : ''}>
            ${preview}
        </div>
        <div class="p-3">
            <div class="flex items-center justify-between mb-1">
                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${typeClass}">${typeBadge}</span>
                <span class="text-xs text-dark-400 font-mono">${ev.inc_id || ''}</span>
            </div>
            <p class="text-xs text-dark-400 mt-1">By ${ev.uploader_name}</p>
            <p class="text-xs text-dark-300">${ev.created_at}</p>
            <div class="flex items-center gap-1 mt-2 pt-2 border-t border-gray-100">
                <a href="${ev.file_url}" download class="flex-1 text-center px-2 py-1.5 text-xs text-dark-500 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors">Download</a>
            </div>
        </div>
    `;
    grid.insertBefore(card, grid.firstChild);
}
</script>

<style>
@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}
.animate-fadeIn { animation: fadeIn 0.3s ease-out; }
</style>

<script>
// ─── Live Search Autocomplete for Evidence ───
(function() {
    const EVIDENCE_APP_URL = '<?= APP_URL ?>';
    const input = document.getElementById('evidenceSearch');
    const dropdown = document.getElementById('evidenceSearchDropdown');
    const resultsEl = document.getElementById('evidenceSearchResults');
    const loadingEl = document.getElementById('evidenceSearchLoading');
    const emptyEl = document.getElementById('evidenceSearchEmpty');
    let debounceTimer = null;
    let currentXhr = null;

    if (!input) return;

    input.addEventListener('input', function() {
        const q = this.value.trim();
        clearTimeout(debounceTimer);

        if (q.length < 2) {
            hideDropdown();
            return;
        }

        debounceTimer = setTimeout(() => evLiveSearch(q), 300);
    });

    input.addEventListener('focus', function() {
        if (this.value.trim().length >= 2 && resultsEl.children.length > 0) {
            showDropdown();
        }
    });

    document.addEventListener('click', function(e) {
        if (!e.target.closest('#evidenceSearchContainer')) {
            hideDropdown();
        }
    });

    function evLiveSearch(q) {
        if (currentXhr) currentXhr.abort();

        loadingEl.classList.remove('hidden');
        emptyEl.classList.add('hidden');
        resultsEl.innerHTML = '';
        showDropdown();

        currentXhr = new XMLHttpRequest();
        currentXhr.open('GET', EVIDENCE_APP_URL + '/api/search_incidents.php?q=' + encodeURIComponent(q) + '&limit=10');
        currentXhr.onload = function() {
            loadingEl.classList.add('hidden');
            try {
                const data = JSON.parse(currentXhr.responseText);
                if (data.results && data.results.length > 0) {
                    emptyEl.classList.add('hidden');
                    evRenderResults(data.results, q);
                } else {
                    emptyEl.classList.remove('hidden');
                    resultsEl.innerHTML = '';
                }
            } catch(e) {
                emptyEl.classList.remove('hidden');
            }
        };
        currentXhr.onerror = function() {
            loadingEl.classList.add('hidden');
            emptyEl.classList.remove('hidden');
        };
        currentXhr.send();
    }

    function evRenderResults(results, query) {
        resultsEl.innerHTML = '';
        results.forEach(r => {
            const typeColor = r.report_type === 'blotter' ? 'bg-amber-100 text-amber-700' : 'bg-blue-100 text-blue-700';
            const statusColor = r.status === 'Resolved' ? 'bg-green-100 text-green-700' : (r.status === 'In Progress' ? 'bg-blue-100 text-blue-700' : 'bg-yellow-100 text-yellow-700');

            const item = document.createElement('div');
            item.className = 'flex items-center gap-3 px-4 py-3 hover:bg-blue-50 transition-colors border-b border-gray-100 last:border-0 cursor-pointer';
            item.innerHTML = `
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2 mb-0.5">
                        <span class="font-mono text-xs text-blue-600 font-medium">${evHighlight(r.incident_id, query)}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium ${typeColor}">${r.report_type === 'blotter' ? 'Blotter' : 'Incident'}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium ${statusColor}">${r.status}</span>
                    </div>
                    <p class="text-sm text-gray-800 truncate">${evHighlight(r.title || r.category, query)}</p>
                    <p class="text-xs text-gray-400 truncate">${r.category} · ${r.zone || ''} · ${r.date || ''}</p>
                </div>
                <div class="flex-shrink-0 text-xs text-gray-300">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                </div>
            `;
            item.addEventListener('click', function() {
                // Set the search input to the incident ID and submit the filter form
                input.value = r.incident_id;
                hideDropdown();
                input.closest('form').submit();
            });
            resultsEl.appendChild(item);
        });
    }

    function evHighlight(text, query) {
        if (!text || !query) return text || '';
        const escaped = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const regex = new RegExp('(' + escaped + ')', 'gi');
        return text.replace(regex, '<mark class="bg-yellow-200 text-yellow-900 rounded px-0.5">$1</mark>');
    }

    function showDropdown() { dropdown.classList.remove('hidden'); }
    function hideDropdown() { dropdown.classList.add('hidden'); }
})();
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
