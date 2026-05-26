<?php
/**
 * SmartTanod - Blotter & Incident List
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

// Prevent browser caching — ensures fresh data after edits
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// Active report type tab
$activeType = $_GET['type'] ?? 'incident';
if (!in_array($activeType, ['incident', 'blotter'])) $activeType = 'incident';

// Handle admin-level direct delete (immediate)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_incident'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    if (isAdminLevel()) {
        $delId = intval($_POST['id'] ?? 0);
        if ($delId) {
            // Barangay Admin: verify incident belongs to their barangay
            if (!isSuperAdmin()) {
                $checkStmt = $pdo->prepare("SELECT i.id FROM incidents i JOIN zones z ON i.zone_id = z.id WHERE i.id = ? AND z.barangay_id = ?");
                $checkStmt->execute([$delId, $_SESSION['barangay_id'] ?? 0]);
                if (!$checkStmt->fetch()) {
                    setFlash('error', 'Access denied. You can only delete incidents from your barangay.');
                    redirect('incidents/index.php?type=' . $activeType);
                }
            }
            // Delete related evidence files from disk
            $evStmt = $pdo->prepare("SELECT file_path FROM evidence WHERE incident_id = ?");
            $evStmt->execute([$delId]);
            while ($ev = $evStmt->fetch()) {
                $filePath = UPLOAD_DIR . $ev['file_path'];
                if (file_exists($filePath)) @unlink($filePath);
            }
            // Delete related evidence records and the incident
            $pdo->prepare("DELETE FROM evidence WHERE incident_id = ?")->execute([$delId]);
            $pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$delId]);
            // Clean up any pending approval requests for this incident
            $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'incident' AND entity_id = ?")->execute([$delId]);
            setFlash('success', 'Record deleted successfully.');
        }
    }
    redirect('incidents/index.php?type=' . $activeType);
}

// Handle clerk deletion request (creates approval request)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_deletion'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $delId = intval($_POST['id'] ?? 0);
    if ($delId) {
        // Fetch incident info for request_data
        $incStmt = $pdo->prepare("SELECT i.incident_id, i.category, i.description, z.barangay_id FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id WHERE i.id = ?");
        $incStmt->execute([$delId]);
        $incInfo = $incStmt->fetch();
        if ($incInfo) {
            $requestData = json_encode([
                'incident_id' => $incInfo['incident_id'],
                'category' => $incInfo['category'],
                'description' => substr($incInfo['description'] ?? '', 0, 200)
            ]);
            $pdo->prepare(
                "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('incident', ?, 'delete', ?, ?, 'pending', ?)"
            )->execute([$delId, $_SESSION['user_id'] ?? 0, $requestData, $incInfo['barangay_id'] ?? 0]);
            $pdo->prepare("UPDATE incidents SET deletion_requested = 1 WHERE id = ?")->execute([$delId]);
            setFlash('success', 'Deletion request submitted for approval.');
        }
    }
    redirect('incidents/index.php?type=' . $activeType);
}

// Handle convert report type
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['convert_type'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $convId = intval($_POST['id'] ?? 0);
    $newType = $_POST['new_type'] ?? '';
    if ($convId && in_array($newType, ['incident', 'blotter'])) {
        // Fetch current record
        $convStmt = $pdo->prepare("SELECT incident_id, report_type, conversion_history FROM incidents WHERE id = ?");
        $convStmt->execute([$convId]);
        $convRec = $convStmt->fetch();
        if ($convRec && $convRec['report_type'] !== $newType) {
            $oldId = $convRec['incident_id'];
            // Generate new ID with new prefix
            $newId = generateIncidentId($pdo, $newType);
            // Build conversion history
            $history = json_decode($convRec['conversion_history'] ?? '[]', true) ?: [];
            $history[] = [
                'from_type' => $convRec['report_type'],
                'to_type' => $newType,
                'from_id' => $oldId,
                'to_id' => $newId,
                'converted_by' => $_SESSION['user_id'] ?? 0,
                'converted_at' => date('Y-m-d H:i:s'),
            ];
            $pdo->prepare("UPDATE incidents SET report_type = ?, incident_id = ?, conversion_history = ? WHERE id = ?")->execute([
                $newType, $newId, json_encode($history), $convId
            ]);
            $typeLabel = $newType === 'blotter' ? 'Blotter' : 'Incident';
            setFlash('success', "Record converted to {$typeLabel}. New ID: {$newId}");
            $activeType = $newType;
        }
    }
    redirect('incidents/index.php?type=' . $activeType);
}

$pageTitle = 'Blotter and Incident';
$isAdmin = isAdmin();
$barangayId = $_SESSION['barangay_id'] ?? 0;
$scopeToBarangay = !isSuperAdmin() && $barangayId;

// Filters
$filterCategory = $_GET['category'] ?? '';
$filterStatus = $_GET['status'] ?? '';
$filterBarangay = $_GET['barangay'] ?? '';
$filterDateRange = $_GET['date_range'] ?? '';
$search = $_GET['search'] ?? '';
$page = max(1, intval($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

// Build query
$where = ["i.report_type = ?"];
$params = [$activeType];

// Barangay scoping for non-super-admin users (includes Barangay Admin)
if ($scopeToBarangay) {
    $where[] = "i.zone_id IN (SELECT id FROM zones WHERE barangay_id = ?)";
    $params[] = $barangayId;
}

// Super Admin barangay filter (optional — still shows all if not set)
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

// Date range filter (calendar-based)
if ($filterDateRange === 'weekly') {
    // Current calendar week (Monday–Sunday) — uses incident_date with created_at fallback
    $where[] = "COALESCE(i.incident_date, DATE(i.created_at)) >= DATE_SUB(CURDATE(), INTERVAL (WEEKDAY(CURDATE())) DAY) AND COALESCE(i.incident_date, DATE(i.created_at)) < DATE_ADD(DATE_SUB(CURDATE(), INTERVAL (WEEKDAY(CURDATE())) DAY), INTERVAL 7 DAY)";
} elseif ($filterDateRange === 'monthly') {
    // Current calendar month — uses incident_date with created_at fallback
    $where[] = "MONTH(COALESCE(i.incident_date, DATE(i.created_at))) = MONTH(CURDATE()) AND YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = YEAR(CURDATE())";
} elseif ($filterDateRange === 'yearly') {
    // Current calendar year — uses incident_date with created_at fallback
    $where[] = "YEAR(COALESCE(i.incident_date, DATE(i.created_at))) = YEAR(CURDATE())";
}

if ($search) {
    $where[] = "(i.incident_id LIKE ? OR i.title LIKE ? OR i.description LIKE ? OR i.street LIKE ? OR i.complainant_name LIKE ? OR i.respondent_name LIKE ?)";
    $searchTerm = "%{$search}%";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Count
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM incidents i $whereClause");
$countStmt->execute($params);
$totalRecords = $countStmt->fetchColumn();
$totalPages = ceil($totalRecords / $perPage);

// Fetch
$stmt = $pdo->prepare("SELECT i.*, z.name as zone_name, t.name as tanod_name, b.name as barangay_name FROM incidents i LEFT JOIN zones z ON i.zone_id = z.id LEFT JOIN tanods t ON i.assigned_tanod_id = t.id LEFT JOIN barangays b ON z.barangay_id = b.id $whereClause ORDER BY i.created_at DESC LIMIT $perPage OFFSET $offset");
$stmt->execute($params);
$incidentsRaw = $stmt->fetchAll();

// ── Data Privacy: Decrypt then mask for list display ──
$incidents = [];
foreach ($incidentsRaw as $inc) {
    $dec = decryptIncidentFields($inc);
    $incidents[] = maskIncidentFields($dec);
}

// Categories for filter (type-specific)
$blotterCategories = ['Dispute', 'Complaint', 'Mediation Case', 'Harassment', 'Verbal Abuse', 'Property Damage Claim', 'Domestic Dispute', 'Threat', 'Trespassing', 'Other'];
$incidentCategories = ['Theft', 'Robbery', 'Assault', 'Fire', 'Flood', 'Traffic Accident', 'Public Disturbance', 'Drug-Related', 'Vandalism', 'Emergency', 'Other'];
$categories = $activeType === 'blotter' ? $blotterCategories : $incidentCategories;

// Super Admin: load Candelaria barangays for filter
$filterBarangays = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $filterBarangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
}

// Barangay info for report preview
$reportBarangayName = 'Municipality of Candelaria';
$reportBarangayLogo = '';
if (!isSuperAdmin() && !empty($_SESSION['barangay_id'])) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path FROM barangays WHERE id = ?");
    $brgyStmt->execute([$_SESSION['barangay_id']]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $reportBarangayName = $brgyInfo['name'];
        if ($brgyInfo['logo_path']) $reportBarangayLogo = APP_URL . '/uploads/logos/' . $brgyInfo['logo_path'];
    }
} elseif (isSuperAdmin() && $filterBarangay) {
    $brgyStmt = $pdo->prepare("SELECT name, logo_path FROM barangays WHERE id = ?");
    $brgyStmt->execute([intval($filterBarangay)]);
    $brgyInfo = $brgyStmt->fetch();
    if ($brgyInfo) {
        $reportBarangayName = $brgyInfo['name'];
        if ($brgyInfo['logo_path']) $reportBarangayLogo = APP_URL . '/uploads/logos/' . $brgyInfo['logo_path'];
    }
}

// Type labels
$typeLabel = $activeType === 'blotter' ? 'Blotter' : 'Incident';
$otherType = $activeType === 'blotter' ? 'incident' : 'blotter';
$otherTypeLabel = $activeType === 'blotter' ? 'Incident' : 'Blotter';

// Build query params for pagination/filter links (preserving type)
$filterQueryParams = array_filter([
    'type' => $activeType,
    'search' => $search, 'category' => $filterCategory,
    'status' => $filterStatus, 'barangay' => $filterBarangay,
    'date_range' => $filterDateRange
]);

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<!-- Type Toggle Tabs -->
<div class="flex items-center gap-3 mb-6">
    <a href="<?= APP_URL ?>/incidents/index.php?type=blotter"
        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-semibold transition-all duration-200 border-2
        <?= $activeType === 'blotter'
            ? 'bg-gradient-to-r from-amber-500 to-orange-500 text-white border-amber-500 shadow-lg shadow-amber-200'
            : 'bg-white text-dark-600 border-gray-200 hover:border-amber-300 hover:bg-amber-50' ?>">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
        Blotter
    </a>
    <a href="<?= APP_URL ?>/incidents/index.php?type=incident"
        class="inline-flex items-center gap-2 px-5 py-2.5 rounded-xl text-sm font-semibold transition-all duration-200 border-2
        <?= $activeType === 'incident'
            ? 'bg-gradient-to-r from-blue-500 to-indigo-500 text-white border-blue-500 shadow-lg shadow-blue-200'
            : 'bg-white text-dark-600 border-gray-200 hover:border-blue-300 hover:bg-blue-50' ?>">
        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
        Incident
    </a>
</div>

<!-- Header -->
<div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4 mb-6">
    <div>
        <h1 class="text-xl font-bold text-dark-900"><?= $typeLabel ?> Management</h1>
        <p class="text-sm text-dark-400 mt-1"><?= $totalRecords ?> total <?= strtolower($typeLabel) ?>s</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="<?= APP_URL ?>/incidents/create.php?type=<?= $activeType ?>"
            class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors shadow-sm">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
            </svg>
            New <?= $typeLabel ?>
        </a>
    </div>
</div>

<!-- Filters -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm p-4 mb-6">
    <form method="GET" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-<?= isSuperAdmin() ? '6' : '5' ?> gap-3">
        <input type="hidden" name="type" value="<?= h($activeType) ?>">
        <div class="relative" id="searchContainer">
            <div class="relative">
                <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400 pointer-events-none" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                <input type="text" name="search" id="incidentSearchInput" placeholder="Search incidents..." value="<?= h($search) ?>" data-i18n="filter.search_incidents"
                    class="w-full pl-9 pr-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                    autocomplete="off">
            </div>
            <!-- Live Search Dropdown -->
            <div id="searchDropdown" class="absolute top-full left-0 right-0 mt-1 bg-white border border-gray-200 rounded-xl shadow-xl z-50 hidden max-h-80 overflow-y-auto">
                <div id="searchResults"></div>
                <div id="searchLoading" class="hidden px-4 py-3 text-center text-xs text-gray-400">
                    <svg class="animate-spin inline-block w-4 h-4 mr-2" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg>
                    Searching...
                </div>
                <div id="searchEmpty" class="hidden px-4 py-3 text-center text-xs text-gray-400">No results found</div>
            </div>
        </div>
        <div>
            <select name="category"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="" data-i18n="filter.all_categories">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= h($cat) ?>" <?= $filterCategory === $cat ? 'selected' : '' ?>><?= h($cat) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php if (isSuperAdmin()): ?>
            <div>
                <select name="barangay"
                    class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="" data-i18n="filter.all_barangays">All Barangays</option>
                    <?php foreach ($filterBarangays as $fb): ?>
                        <option value="<?= $fb['id'] ?>" <?= $filterBarangay == $fb['id'] ? 'selected' : '' ?>>
                            <?= h($fb['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>

        <div>
            <select name="status"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="" data-i18n="filter.all_status">All Status</option>
                <option value="Pending" <?= $filterStatus === 'Pending' ? 'selected' : '' ?>>Pending</option>
                <option value="In Progress" <?= $filterStatus === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                <option value="Resolved" <?= $filterStatus === 'Resolved' ? 'selected' : '' ?>>Resolved</option>
            </select>
        </div>
        <div>
            <select name="date_range"
                class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                <option value="" data-i18n="filter.all_dates">All Dates</option>
                <option value="weekly" <?= $filterDateRange === 'weekly' ? 'selected' : '' ?> data-i18n="filter.this_week">This Week</option>
                <option value="monthly" <?= $filterDateRange === 'monthly' ? 'selected' : '' ?> data-i18n="filter.this_month">This Month</option>
                <option value="yearly" <?= $filterDateRange === 'yearly' ? 'selected' : '' ?> data-i18n="filter.this_year">This Year</option>
            </select>
        </div>
        <div class="flex gap-2">
            <button type="submit"
                class="flex-1 px-4 py-2 bg-dark-800 text-white rounded-lg text-sm font-medium hover:bg-dark-900 transition-colors" data-i18n="btn.filter">Filter</button>
            <a href="<?= APP_URL ?>/incidents/index.php?type=<?= h($activeType) ?>"
                class="px-4 py-2 border border-gray-300 text-dark-600 rounded-lg text-sm hover:bg-gray-50 transition-colors" data-i18n="btn.reset">Reset</a>
        </div>
    </form>
</div>

<!-- Table -->
<div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                    <th class="px-5 py-3" data-i18n="th.id"><?= $typeLabel ?> ID</th>
                    <th class="px-5 py-3" data-i18n="th.title">Title</th>
                    <th class="px-5 py-3" data-i18n="th.category">Category</th>
                    <?php if ($activeType === 'blotter'): ?>
                        <th class="px-5 py-3" data-i18n="th.complainant">Complainant</th>
                        <th class="px-5 py-3" data-i18n="th.respondent">Respondent</th>
                    <?php endif; ?>
                    <?php if ($isAdmin): ?>
                        <th class="px-5 py-3" data-i18n="th.barangay">Barangay</th>
                    <?php endif; ?>
                    <th class="px-5 py-3" data-i18n="th.zone">Zone</th>
                    <th class="px-5 py-3" data-i18n="th.priority">Priority</th>
                    <th class="px-5 py-3" data-i18n="th.status">Status</th>
                    <th class="px-5 py-3" data-i18n="th.date">Date</th>
                    <th class="px-5 py-3" data-i18n="th.actions">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50">
                <?php if (empty($incidents)): ?>
                    <tr>
                        <td colspan="<?= ($isAdmin ? 10 : 9) + ($activeType === 'blotter' ? 2 : 0) ?>" class="px-5 py-12 text-center text-dark-400">No
                            <?= strtolower($typeLabel) ?>s found</td>
                    </tr>
                <?php else:
                    foreach ($incidents as $inc):
                        $hasDeletionPending = !empty($inc['deletion_requested']);
                        ?>
                        <tr class="<?= $hasDeletionPending ? 'bg-yellow-50/60' : '' ?> hover:bg-gray-50 transition-colors">
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-1.5">
                                    <a href="<?= APP_URL ?>/incidents/view.php?id=<?= $inc['id'] ?>"
                                        class="font-mono text-xs text-blue-600 hover:underline"><?= h($inc['incident_id']) ?></a>
                                    <?php if ($hasDeletionPending): ?>
                                        <span
                                            class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-semibold bg-yellow-100 text-yellow-700 border border-yellow-200"
                                            title="Deletion requested — awaiting admin approval">
                                            <svg class="w-3 h-3 mr-0.5" fill="currentColor" viewBox="0 0 20 20">
                                                <path fill-rule="evenodd"
                                                    d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                                                    clip-rule="evenodd" />
                                            </svg>
                                            Pending Delete
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="px-5 py-3">
                                <span class="text-sm text-dark-600 truncate max-w-[180px] inline-block" title="<?= h($inc['title'] ?? '') ?>"><?= h($inc['title'] ?? '-') ?></span>
                            </td>
                            <td class="px-5 py-3"><?= h($inc['category']) ?></td>
                            <?php if ($activeType === 'blotter'): ?>
                                <td class="px-5 py-3 text-xs"><?= h($inc['complainant_name'] ?? '-') ?></td>
                                <td class="px-5 py-3 text-xs"><?= h($inc['respondent_name'] ?? '-') ?></td>
                            <?php endif; ?>
                            <?php if ($isAdmin): ?>
                                <td class="px-5 py-3">
                                    <span
                                        class="px-2 py-0.5 rounded-full text-xs font-medium bg-blue-50 text-blue-700"><?= h($inc['barangay_name'] ?? '-') ?></span>
                                </td>
                            <?php endif; ?>
                            <td class="px-5 py-3"><?= h($inc['zone_name'] ?? '-') ?></td>
                            <td class="px-5 py-3">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            <?php
                            switch ($inc['priority']) {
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
                                    <?= h($inc['priority']) ?>
                                </span>
                            </td>
                            <td class="px-5 py-3">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium
                            <?php
                            switch ($inc['status']) {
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
                                    <?= h($inc['status']) ?>
                                </span>
                            </td>
                            <td class="px-5 py-3 text-xs text-dark-400"><?= $inc['incident_date'] ? formatDate($inc['incident_date']) : formatDate($inc['created_at']) ?><?= !empty($inc['incident_time']) ? '<br><span class="text-dark-300">' . date('g:i A', strtotime($inc['incident_time'])) . '</span>' : '' ?></td>
                            <td class="px-5 py-3">
                                <div class="flex items-center gap-1">
                                    <!-- View -->
                                    <a href="<?= APP_URL ?>/incidents/view.php?id=<?= $inc['id'] ?>"
                                        class="p-1.5 text-dark-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors"
                                        title="View">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z">
                                            </path>
                                        </svg>
                                    </a>
                                    <!-- Edit -->
                                    <a href="<?= APP_URL ?>/incidents/edit.php?id=<?= $inc['id'] ?>"
                                        class="p-1.5 text-dark-400 hover:text-amber-600 hover:bg-amber-50 rounded-lg transition-colors"
                                        title="Edit">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z">
                                            </path>
                                        </svg>
                                    </a>
                                    <!-- Download -->
                                    <a href="javascript:void(0)"
                                        class="p-1.5 text-dark-400 hover:text-emerald-600 hover:bg-emerald-50 rounded-lg transition-colors"
                                        title="Download Report"
                                        onclick="openDownloadModal(<?= $inc['id'] ?>)">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                        </svg>
                                    </a>
                                    <!-- Convert -->
                                    <a href="javascript:void(0)"
                                        class="p-1.5 text-dark-400 hover:text-purple-600 hover:bg-purple-50 rounded-lg transition-colors"
                                        title="Convert to <?= $otherTypeLabel ?>"
                                        onclick="confirmAction({title:'Convert to <?= $otherTypeLabel ?>', message:'Convert this <?= strtolower($typeLabel) ?> to a <?= strtolower($otherTypeLabel) ?>? The ID will be reassigned.', confirmText:'Convert', style:'warning', onConfirm:function(){ document.getElementById('convertId').value=<?= $inc['id'] ?>; document.getElementById('convertNewType').value='<?= $otherType ?>'; document.getElementById('convertForm').submit(); }})">
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                        </svg>
                                    </a>
                                    <!-- Delete -->
                                    <?php if (!$hasDeletionPending): ?>
                                        <?php if (isAdminLevel()): ?>
                                        <a href="javascript:void(0)"
                                            class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
                                            title="Delete"
                                            onclick="confirmAction({title:'Delete <?= $typeLabel ?>', message:'Are you sure you want to permanently delete this <?= strtolower($typeLabel) ?>? This action cannot be undone.', confirmText:'Delete', style:'danger', onConfirm:function(){ document.getElementById('reqDelId').value=<?= $inc['id'] ?>; _setReqDelAction('delete_incident'); document.getElementById('reqDelForm').submit(); }})">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </a>
                                        <?php else: ?>
                                        <a href="javascript:void(0)"
                                            class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors"
                                            title="Request Deletion"
                                            onclick="confirmAction({title:'Request Deletion', message:'Request deletion of this <?= strtolower($typeLabel) ?>? An admin must approve it.', confirmText:'Request Deletion', style:'danger', onConfirm:function(){ document.getElementById('reqDelId').value=<?= $inc['id'] ?>; _setReqDelAction('request_deletion'); document.getElementById('reqDelForm').submit(); }})">
                                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                            </svg>
                                        </a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <!-- Pagination -->
    <?php if ($totalPages > 1): ?>
        <div class="px-5 py-4 border-t border-gray-100 flex items-center justify-between">
            <p class="text-xs text-dark-400">Showing <?= $offset + 1 ?> to <?= min($offset + $perPage, $totalRecords) ?> of
                <?= $totalRecords ?></p>
            <div class="flex items-center gap-1">
                <?php if ($page > 1): ?>
                    <a href="?page=<?= $page - 1 ?>&<?= http_build_query(array_filter($filterQueryParams)) ?>"
                        class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm hover:bg-gray-50 transition-colors">Prev</a>
                <?php endif; ?>
                <?php for ($i = max(1, $page - 2); $i <= min($totalPages, $page + 2); $i++): ?>
                    <a href="?page=<?= $i ?>&<?= http_build_query(array_filter($filterQueryParams)) ?>"
                        class="px-3 py-1.5 rounded-lg text-sm transition-colors <?= $i === $page ? 'bg-blue-600 text-white' : 'border border-gray-300 hover:bg-gray-50' ?>"><?= $i ?></a>
                <?php endfor; ?>
                <?php if ($page < $totalPages): ?>
                    <a href="?page=<?= $page + 1 ?>&<?= http_build_query(array_filter($filterQueryParams)) ?>"
                        class="px-3 py-1.5 border border-gray-300 rounded-lg text-sm hover:bg-gray-50 transition-colors">Next</a>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Hidden Delete / Request Form -->
<form id="reqDelForm" method="POST" class="hidden">
    <?= csrfField() ?>
    <input type="hidden" name="id" id="reqDelId">
    <!-- These are toggled by JS: only one will be active at submit time -->
    <input type="hidden" name="delete_incident" id="reqDelActionDelete" value="1" disabled>
    <input type="hidden" name="request_deletion" id="reqDelActionRequest" value="1" disabled>
</form>

<!-- Hidden Convert Form -->
<form id="convertForm" method="POST" class="hidden">
    <?= csrfField() ?>
    <input type="hidden" name="convert_type" value="1">
    <input type="hidden" name="id" id="convertId">
    <input type="hidden" name="new_type" id="convertNewType">
</form>

<script>
// Delete/Request deletion action setter
window._setReqDelAction = function(actionName) {
    document.getElementById('reqDelActionDelete').disabled = (actionName !== 'delete_incident');
    document.getElementById('reqDelActionRequest').disabled = (actionName !== 'request_deletion');
};
</script>

<!-- Download Preview Modal — Formal Letter -->
<div id="downloadModal" class="fixed inset-0 z-[9999] hidden">
    <div class="absolute inset-0 bg-black/50 backdrop-blur-sm" onclick="closeDownloadModal()"></div>
    <div class="absolute inset-4 sm:inset-8 lg:inset-16 bg-white rounded-2xl shadow-2xl flex flex-col overflow-hidden z-10">
        <!-- Modal Header -->
        <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 bg-gray-50">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-emerald-100 rounded-xl flex items-center justify-center">
                    <svg class="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                </div>
                <div>
                    <h3 class="text-lg font-semibold text-gray-800" data-i18n="incident.report_preview">Report Preview</h3>
                    <p class="text-xs text-gray-500" id="dlModalSubtitle"></p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <button onclick="printDownloadPreview()" 
                    class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition-colors">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                    Print
                </button>
                <a id="dlDocxBtn" href="#"
                    class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors" data-i18n="incident.download_word">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                    Download Word
                </a>
                <button onclick="closeDownloadModal()" class="p-2 text-gray-400 hover:text-gray-600 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                </button>
            </div>
        </div>
        <!-- Modal Body — Formal Letter Preview -->
        <div class="flex-1 overflow-y-auto p-6 bg-gray-100">
            <div class="max-w-[700px] mx-auto bg-white shadow-lg border border-gray-200" style="padding: 60px 72px; font-family: 'Times New Roman', serif; min-height: 900px; position: relative;">

                <!-- Letterhead: Logo LEFT, Header text CENTER -->
                <div class="flex items-start gap-3 mb-1">
                    <div id="dlLogoContainer" class="flex-shrink-0">
                        <div class="w-16 h-16 bg-gray-100 rounded flex items-center justify-center">
                            <svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                        </div>
                    </div>
                    <div class="text-center flex-1">
                        <p class="text-xs text-gray-500 tracking-wider">Republic of the Philippines</p>
                        <p class="text-xs text-gray-500">Province of Quezon</p>
                        <p class="text-xs text-gray-500">Municipality of Candelaria</p>
                        <p class="text-sm font-bold text-gray-900 mt-1" id="dlLetterBarangay"><?= h($reportBarangayName) ?></p>
                        <p class="text-xs text-gray-500 italic">Office of the Punong Barangay</p>
                    </div>
                </div>

                <!-- Divider -->
                <div class="border-t-2 border-gray-800 mt-3 mb-6"></div>

                <!-- Date -->
                <p class="text-right text-sm text-gray-800 mb-6" id="dlLetterDate"><?= date('F j, Y') ?></p>

                <!-- Title -->
                <h1 class="text-center text-lg font-bold text-gray-900 mb-1 tracking-wide" id="dlLetterTitle">INCIDENT REPORT</h1>
                <p class="text-center text-xs text-gray-500 mb-6" id="dlLetterRefNo">Ref. No.: —</p>

                <!-- Body -->
                <div class="text-sm leading-relaxed text-gray-800 space-y-4">
                    <p id="dlLetterBody1" class="text-justify indent-8">
                        This is to certify that the following report has been filed and recorded at this office.
                    </p>

                    <!-- Details Table -->
                    <table class="w-full text-sm border border-gray-300 my-4" id="dlLetterTable">
                        <tbody>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 w-1/3 border-r border-gray-200">Record No.</td><td class="px-3 py-2 text-gray-800" id="dlTblId">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Title</td><td class="px-3 py-2 text-gray-800" id="dlTblTitle">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Category</td><td class="px-3 py-2 text-gray-800" id="dlTblCategory">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Priority</td><td class="px-3 py-2 text-gray-800" id="dlTblPriority">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Status</td><td class="px-3 py-2 text-gray-800" id="dlTblStatus">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Date of Incident</td><td class="px-3 py-2 text-gray-800" id="dlTblDate">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Location (Zone)</td><td class="px-3 py-2 text-gray-800" id="dlTblZone">—</td></tr>
                            <tr class="border-b border-gray-200"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Barangay</td><td class="px-3 py-2 text-gray-800" id="dlTblBarangay">—</td></tr>
                            <tr class="border-b border-gray-200" id="dlTblComplainantRow"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Complainant</td><td class="px-3 py-2 text-gray-800" id="dlTblComplainant">—</td></tr>
                            <tr class="border-b border-gray-200" id="dlTblRespondentRow"><td class="px-3 py-2 font-bold text-gray-700 border-r border-gray-200">Respondent</td><td class="px-3 py-2 text-gray-800" id="dlTblRespondent">—</td></tr>
                        </tbody>
                    </table>

                    <!-- Description -->
                    <div id="dlLetterDescBlock">
                        <p class="font-bold text-gray-700 mb-1">Details / Description:</p>
                        <div class="border border-gray-300 rounded px-3 py-2">
                            <p id="dlLetterDesc" class="text-sm text-gray-800 whitespace-pre-wrap">—</p>
                        </div>
                    </div>

                    <p id="dlLetterBody2" class="text-justify indent-8 mt-4">
                        This report is issued for record and reference purposes.
                    </p>
                </div>

                <!-- Signatory — Dual Column -->
                <div class="mt-12">
                    <p class="text-sm text-gray-800 mb-8">Respectfully submitted,</p>
                    <div class="flex justify-between gap-8">
                        <!-- Left: Barangay Captain -->
                        <div class="flex-1">
                            <div class="border-t border-gray-800 w-56 mb-1"></div>
                            <p class="text-sm font-bold text-gray-900" id="dlLetterSignCaptain">Punong Barangay</p>
                            <p class="text-xs text-gray-500">Punong Barangay</p>
                            <p class="text-xs text-gray-500" id="dlLetterSignBrgy"><?= h($reportBarangayName) ?>, Candelaria, Quezon</p>
                        </div>
                        <!-- Right: Complainant -->
                        <div class="flex-1">
                            <div class="border-t border-gray-800 w-56 mb-1"></div>
                            <p class="text-sm font-bold text-gray-900" id="dlLetterSignComplainant">Complainant</p>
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

<script>
const APP_URL = '<?= APP_URL ?>';

function openDownloadModal(id) {
    // Show modal immediately with loading state
    document.getElementById('downloadModal').classList.remove('hidden');
    document.body.style.overflow = 'hidden';
    document.getElementById('dlModalSubtitle').textContent = 'Loading...';

    // Download link (set immediately)
    document.getElementById('dlDocxBtn').href = APP_URL + '/api/export_incident.php?id=' + id + '&format=docx';

    // Fetch full incident data via AJAX (same data source as export)
    fetch(APP_URL + '/api/get_incident.php?id=' + id)
        .then(res => res.json())
        .then(data => {
            if (data.error) {
                document.getElementById('dlModalSubtitle').textContent = 'Error: ' + data.error;
                return;
            }
            populatePreview(data);
        })
        .catch(err => {
            document.getElementById('dlModalSubtitle').textContent = 'Failed to load data';
        });
}

function populatePreview(data) {
    const isBlotter = data.report_type === 'blotter';
    const typeLabel = isBlotter ? 'Blotter' : 'Incident';
    const incidentId = data.incident_id;
    const barangay = data.barangay_name;

    // Header
    document.getElementById('dlModalSubtitle').textContent = incidentId + ' · ' + typeLabel;
    document.getElementById('dlLetterTitle').textContent = isBlotter ? 'BLOTTER REPORT' : 'INCIDENT REPORT';
    document.getElementById('dlLetterRefNo').textContent = 'Ref. No.: ' + incidentId;
    document.getElementById('dlLetterBarangay').textContent = 'Barangay ' + barangay;
    document.getElementById('dlLetterSignBrgy').textContent = barangay + ', Candelaria, Quezon';

    // Signature section — captain name and complainant
    const captainName = data.captain_name || '';
    document.getElementById('dlLetterSignCaptain').textContent = captainName || 'Punong Barangay';
    const complainantName = data.complainant_name || '';
    document.getElementById('dlLetterSignComplainant').textContent = complainantName || 'Complainant';

    // Logo — dynamically update from API response
    const logoContainer = document.getElementById('dlLogoContainer');
    if (data.barangay_logo_url) {
        logoContainer.innerHTML = '<img src="' + data.barangay_logo_url + '" alt="Logo" class="w-16 h-16 rounded object-cover border border-gray-200 flex-shrink-0">';
    } else {
        logoContainer.innerHTML = '<div class="w-16 h-16 bg-gray-100 rounded flex items-center justify-center flex-shrink-0"><svg class="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg></div>';
    }

    // Date (generated date, same as export)
    document.getElementById('dlLetterDate').textContent = new Date().toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });

    // Body text (matches export_incident.php exactly)
    if (isBlotter) {
        document.getElementById('dlLetterBody1').textContent = 'This is to certify that a blotter complaint (Record No. ' + incidentId + ') has been filed and recorded at the Office of Barangay ' + barangay + ', Municipality of Candelaria, Province of Quezon. The details of said complaint are as follows:';
        document.getElementById('dlLetterBody2').textContent = 'This blotter report is issued for record and reference purposes, and may be used in connection with any legal action or proceedings arising from the subject matter herein.';
    } else {
        document.getElementById('dlLetterBody1').textContent = 'This is to certify that an incident report (Record No. ' + incidentId + ') has been filed and recorded at the Office of Barangay ' + barangay + ', Municipality of Candelaria, Province of Quezon. The details of said incident are as follows:';
        document.getElementById('dlLetterBody2').textContent = 'This incident report is issued for record and reference purposes, and may be used in connection with any investigation or proceedings arising from the subject matter herein.';
    }

    // Table fields — using exact same data as export
    document.getElementById('dlTblId').textContent = incidentId || '—';
    document.getElementById('dlTblTitle').textContent = data.title || '—';
    document.getElementById('dlTblCategory').textContent = data.category || '—';
    document.getElementById('dlTblPriority').textContent = data.priority || '—';
    document.getElementById('dlTblStatus').textContent = data.status || '—';
    document.getElementById('dlTblDate').textContent = (data.incident_date || '—') + (data.incident_time ? ' at ' + data.incident_time : '');
    document.getElementById('dlTblZone').textContent = data.zone_name || '—';
    document.getElementById('dlTblBarangay').textContent = barangay || '—';

    // Complainant/Respondent (same logic as export)
    const complainant = data.complainant_name || '';
    const respondent = data.respondent_name || '';
    document.getElementById('dlTblComplainant').textContent = complainant || '—';
    document.getElementById('dlTblRespondent').textContent = respondent || '—';
    document.getElementById('dlTblComplainantRow').style.display = (isBlotter && complainant) ? '' : 'none';
    document.getElementById('dlTblRespondentRow').style.display = (isBlotter && respondent) ? '' : 'none';

    // Description — full text from DB, not truncated
    const description = data.description || '';
    if (description.trim()) {
        document.getElementById('dlLetterDesc').textContent = description;
        document.getElementById('dlLetterDescBlock').style.display = '';
    } else {
        document.getElementById('dlLetterDescBlock').style.display = 'none';
    }
}

function closeDownloadModal() {
    document.getElementById('downloadModal').classList.add('hidden');
    document.body.style.overflow = '';
}

// ─── Iframe-based Print for Download Modal ───
function printDownloadPreview() {
    const modal = document.getElementById('downloadModal');
    const previewEl = modal.querySelector('.max-w-\\[700px\\]');
    if (!previewEl) return;

    const PRINT_CSS = `
        body { margin: 0; padding: 40px 60px; font-family: 'Times New Roman', serif; color: #111; }
        * { box-sizing: border-box; }
        table { border-collapse: collapse; width: 100%; }
        td, th { padding: 6px 10px; font-size: 13px; vertical-align: top; }
        .border, .border-b, .border-r { border: 1px solid #ccc; }
        .border-t { border-top: 1px solid #333; }
        .border-t-2 { border-top: 2px solid #333; }
        .font-bold { font-weight: 700; }
        .text-center { text-align: center; } .text-right { text-align: right; }
        .text-justify { text-align: justify; }
        .text-xs { font-size: 11px; } .text-sm { font-size: 13px; } .text-lg { font-size: 18px; }
        .indent-8 { text-indent: 2em; } .tracking-wide { letter-spacing: 0.5px; }
        .mb-1 { margin-bottom: 4px; } .mb-6 { margin-bottom: 24px; }
        .mt-1 { margin-top: 4px; } .mt-3 { margin-top: 12px; } .mt-4 { margin-top: 16px; }
        .mt-12 { margin-top: 48px; } .mb-8 { margin-bottom: 32px; }
        .flex { display: flex; } .items-start { align-items: flex-start; }
        .flex-1 { flex: 1; } .flex-shrink-0 { flex-shrink: 0; }
        .justify-between { justify-content: space-between; } .gap-3 { gap: 12px; } .gap-8 { gap: 32px; }
        .w-56 { width: 224px; } .px-3 { padding: 0 12px; } .py-2 { padding: 8px 0; }
        .rounded { border-radius: 4px; } .whitespace-pre-wrap { white-space: pre-wrap; }
        .space-y-4 > * + * { margin-top: 1rem; }
        img { max-width: 64px; max-height: 64px; object-fit: cover; border-radius: 4px; border: 1px solid #ddd; }
        p { margin: 0 0 4px; } h1 { margin: 0 0 4px; }
        .w-16 { width: 64px; } .h-16 { height: 64px; }
        .absolute { position: absolute; } .bottom-4 { bottom: 16px; }
        @media print { @page { margin: 0.8in; } body { padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
    `;

    let frame = document.getElementById('smarttanod-print-frame');
    if (!frame) {
        frame = document.createElement('iframe');
        frame.id = 'smarttanod-print-frame';
        frame.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:0;height:0;border:none;';
        document.body.appendChild(frame);
    }
    const doc = frame.contentDocument || frame.contentWindow.document;
    doc.open();
    doc.write('<!DOCTYPE html><html><head><title>Print Report</title><style>' + PRINT_CSS + '</style></head><body>');
    doc.write(previewEl.outerHTML);
    doc.write('</body></html>');
    doc.close();

    const imgs = doc.querySelectorAll('img');
    let loaded = 0;
    const total = imgs.length;
    function tryPrint() {
        loaded++;
        if (loaded >= total) setTimeout(function() { frame.contentWindow.print(); }, 150);
    }
    if (total === 0) { setTimeout(function() { frame.contentWindow.print(); }, 150); }
    else { imgs.forEach(function(img) { if (img.complete) tryPrint(); else { img.onload = tryPrint; img.onerror = tryPrint; } }); }
}

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') closeDownloadModal();
});

// ─── Live Search Autocomplete ───
(function() {
    const input = document.getElementById('incidentSearchInput');
    const dropdown = document.getElementById('searchDropdown');
    const resultsEl = document.getElementById('searchResults');
    const loadingEl = document.getElementById('searchLoading');
    const emptyEl = document.getElementById('searchEmpty');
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

        debounceTimer = setTimeout(() => liveSearch(q), 300);
    });

    input.addEventListener('focus', function() {
        if (this.value.trim().length >= 2 && resultsEl.children.length > 0) {
            showDropdown();
        }
    });

    // Close dropdown when clicking outside
    document.addEventListener('click', function(e) {
        if (!e.target.closest('#searchContainer')) {
            hideDropdown();
        }
    });

    function liveSearch(q) {
        if (currentXhr) currentXhr.abort();

        loadingEl.classList.remove('hidden');
        emptyEl.classList.add('hidden');
        resultsEl.innerHTML = '';
        showDropdown();

        currentXhr = new XMLHttpRequest();
        currentXhr.open('GET', APP_URL + '/api/search_incidents.php?q=' + encodeURIComponent(q) + '&limit=10');
        currentXhr.onload = function() {
            loadingEl.classList.add('hidden');
            try {
                const data = JSON.parse(currentXhr.responseText);
                if (data.results && data.results.length > 0) {
                    emptyEl.classList.add('hidden');
                    renderResults(data.results, q);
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

    function renderResults(results, query) {
        resultsEl.innerHTML = '';
        results.forEach(r => {
            const typeColor = r.report_type === 'blotter' ? 'bg-amber-100 text-amber-700' : 'bg-blue-100 text-blue-700';
            const statusColor = r.status === 'Resolved' ? 'bg-green-100 text-green-700' : (r.status === 'In Progress' ? 'bg-blue-100 text-blue-700' : 'bg-yellow-100 text-yellow-700');

            const item = document.createElement('a');
            item.href = APP_URL + '/incidents/view.php?id=' + r.id;
            item.className = 'flex items-center gap-3 px-4 py-3 hover:bg-blue-50 transition-colors border-b border-gray-100 last:border-0 cursor-pointer';
            item.innerHTML = `
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2 mb-0.5">
                        <span class="font-mono text-xs text-blue-600 font-medium">${highlightMatch(r.incident_id, query)}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium ${typeColor}">${r.report_type === 'blotter' ? 'Blotter' : 'Incident'}</span>
                        <span class="px-1.5 py-0.5 rounded text-[10px] font-medium ${statusColor}">${r.status}</span>
                    </div>
                    <p class="text-sm text-gray-800 truncate">${highlightMatch(r.title || r.category, query)}</p>
                    <p class="text-xs text-gray-400 truncate">${r.category} · ${r.zone || ''} · ${r.date || ''}</p>
                </div>
                <div class="flex-shrink-0 text-xs text-gray-300">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path></svg>
                </div>
            `;
            resultsEl.appendChild(item);
        });
    }

    function highlightMatch(text, query) {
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