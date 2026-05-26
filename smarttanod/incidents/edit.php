<?php
/**
 * SmartTanod - Edit Incident/Blotter
 * Consistent UI with create.php — full map with boundary, zones, and risk overlays.
 * Super Admin: barangay dropdown to scope zones/tanods dynamically.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

// Prevent browser caching — ensures fresh data after edits
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

$id = intval($_GET['id'] ?? 0);
if (!$id) { redirect('incidents/index.php'); }

$stmt = $pdo->prepare("SELECT * FROM incidents WHERE id = ?");
$stmt->execute([$id]);
$incident = $stmt->fetch();
if (!$incident) {
    setFlash('error', 'Incident not found.');
    redirect('incidents/index.php');
}

// ── Data Privacy: Decrypt fields for editing ──
$incident = decryptIncidentFields($incident);

$pageTitle = 'Edit ' . $incident['incident_id'];
$reportType = $incident['report_type'] ?? 'incident';
$typeLabel = $reportType === 'blotter' ? 'Blotter' : 'Incident';

$barangayId = $_SESSION['barangay_id'] ?? 0;
$isAdmin = isAdmin();
$scopeToBarangay = !isSuperAdmin() && $barangayId;

// Determine incident's barangay from its zone
$incidentBarangayId = 0;
if ($incident['zone_id']) {
    $bStmt = $pdo->prepare("SELECT barangay_id FROM zones WHERE id = ?");
    $bStmt->execute([$incident['zone_id']]);
    $bRow = $bStmt->fetch();
    if ($bRow) $incidentBarangayId = $bRow['barangay_id'];
}

// For Super Admin: load all Candelaria barangays
$allBarangays = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $allBarangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
}

// Load zones/tanods based on role
$activeBarangayId = $scopeToBarangay ? $barangayId : $incidentBarangayId;

if ($activeBarangayId) {
    $zoneStmt = $pdo->prepare("SELECT z.*, COALESCE(z.risk_override, z.risk_level) AS effective_risk FROM zones z WHERE z.barangay_id = ? ORDER BY z.name");
    $zoneStmt->execute([$activeBarangayId]);
    $zones = $zoneStmt->fetchAll();
    $tanodStmt = $pdo->prepare("SELECT * FROM tanods WHERE status = 'Active' AND barangay_id = ? ORDER BY name");
    $tanodStmt->execute([$activeBarangayId]);
    $tanods = $tanodStmt->fetchAll();
} else {
    $zones = $pdo->query("SELECT z.*, COALESCE(z.risk_override, z.risk_level) AS effective_risk FROM zones z ORDER BY z.name")->fetchAll();
    $tanods = $pdo->query("SELECT * FROM tanods WHERE status = 'Active' ORDER BY name")->fetchAll();
}

// Get boundary for map overlay
$boundaryGeoJson = null;
if ($activeBarangayId) {
    $bStmt = $pdo->prepare("SELECT boundary_geojson FROM barangays WHERE id = ?");
    $bStmt->execute([$activeBarangayId]);
    $bRow = $bStmt->fetch();
    if ($bRow && !empty($bRow['boundary_geojson'])) $boundaryGeoJson = $bRow['boundary_geojson'];
}

// Fetch evidence for this incident
$evidenceStmt = $pdo->prepare("SELECT e.*, u.name as uploader_name FROM evidence e LEFT JOIN users u ON e.uploaded_by = u.id WHERE e.incident_id = ? ORDER BY e.created_at DESC");
$evidenceStmt->execute([$id]);
$evidenceList = $evidenceStmt->fetchAll();

$blotterCategories = ['Dispute', 'Complaint', 'Mediation Case', 'Harassment', 'Verbal Abuse', 'Property Damage Claim', 'Domestic Dispute', 'Threat', 'Trespassing', 'Other'];
$incidentCategories = ['Theft', 'Robbery', 'Assault', 'Fire', 'Flood', 'Traffic Accident', 'Public Disturbance', 'Drug-Related', 'Vandalism', 'Emergency', 'Other'];
$categories = $reportType === 'blotter' ? $blotterCategories : $incidentCategories;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRFToken($_POST['csrf_token'] ?? '');

    $title = trim($_POST['title'] ?? '');
    $category = trim($_POST['category'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $zone_id = intval($_POST['zone_id'] ?? 0);
    $street = trim($_POST['street'] ?? '');
    $latitude = $_POST['latitude'] ?? '';
    $longitude = $_POST['longitude'] ?? '';
    $priority = $_POST['priority'] ?? 'Moderate';
    $status = $_POST['status'] ?? 'Pending';
    $assigned_tanod_id = intval($_POST['assigned_tanod_id'] ?? 0) ?: null;
    $incident_date = trim($_POST['incident_date'] ?? '') ?: null;
    $incident_time = trim($_POST['incident_time'] ?? '') ?: null;

    // Blotter-specific fields (needed for form re-display on validation failure)
    $complainant_name = trim($_POST['complainant_name'] ?? '');
    $complainant_address = trim($_POST['complainant_address'] ?? '');
    $respondent_name = trim($_POST['respondent_name'] ?? '');
    $respondent_address = trim($_POST['respondent_address'] ?? '');
    $settlement_details = trim($_POST['settlement_details'] ?? '');
    $blotter_type = trim($_POST['blotter_type'] ?? '');

    // Incident-specific fields
    $responding_unit = trim($_POST['responding_unit'] ?? '');
    $num_victims = isset($_POST['num_victims']) && $_POST['num_victims'] !== '' ? intval($_POST['num_victims']) : null;

    if (empty($category)) $errors[] = 'Category is required.';
    if (empty($zone_id)) $errors[] = 'Zone is required.';
    if (empty($description)) $errors[] = 'Description is required.';
    if ($incident_date && !validateDateStr($incident_date)) $errors[] = 'Invalid date format. Use YYYY-MM-DD.';
    if ($incident_time && !preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $incident_time)) $errors[] = 'Invalid time format. Use HH:MM.';

    // Name validation for complainant/respondent fields
    if ($complainant_name && !validateName($complainant_name)) $errors[] = 'Complainant name: only letters, spaces, periods, and hyphens allowed.';
    if ($respondent_name && !validateName($respondent_name)) $errors[] = 'Respondent name: only letters, spaces, periods, and hyphens allowed.';

    if (empty($errors)) {
        $resolved_at = null;
        if ($status === 'Resolved' && $incident['status'] !== 'Resolved') {
            $resolved_at = date('Y-m-d H:i:s');
        } elseif ($status === 'Resolved' && $incident['resolved_at']) {
            $resolved_at = $incident['resolved_at'];
        }

        $stmt = $pdo->prepare("UPDATE incidents SET title=?, category=?, description=?, zone_id=?, street=?, latitude=?, longitude=?, priority=?, status=?, assigned_tanod_id=?, resolved_at=?, incident_date=?, incident_time=?, complainant_name=?, complainant_address=?, respondent_name=?, respondent_address=?, settlement_details=?, blotter_type=?, responding_unit=?, num_victims=? WHERE id=?");

        // ── Data Privacy: Encrypt sensitive fields before storage ──
        $encFields = encryptIncidentFields([
            'title' => $title ? sanitizeInput($title) : null,
            'description' => sanitizeInput($description),
            'street' => sanitizeInput($street),
            'complainant_name' => $complainant_name ? sanitizeInput($complainant_name, 'name') : null,
            'complainant_address' => $complainant_address ? sanitizeInput($complainant_address) : null,
            'respondent_name' => $respondent_name ? sanitizeInput($respondent_name, 'name') : null,
            'respondent_address' => $respondent_address ? sanitizeInput($respondent_address) : null,
            'settlement_details' => $settlement_details ? sanitizeInput($settlement_details) : null,
        ]);

        $stmt->execute([
            $encFields['title'], $category, $encFields['description'], $zone_id, $encFields['street'],
            $latitude ?: null, $longitude ?: null, $priority, $status,
            $assigned_tanod_id, $resolved_at, $incident_date, $incident_time,
            $encFields['complainant_name'],
            $encFields['complainant_address'],
            $encFields['respondent_name'],
            $encFields['respondent_address'],
            $encFields['settlement_details'],
            $blotter_type ?: null,
            $responding_unit ? sanitizeInput($responding_unit) : null,
            isset($_POST['num_victims']) && $_POST['num_victims'] !== '' ? intval($_POST['num_victims']) : null,
            $id
        ]);

        setFlash('success', $typeLabel . ' updated successfully.');
        redirect('incidents/view.php?id=' . $id);
    }
} else {
    // Pre-fill from DB
    $title = $incident['title'] ?? '';
    $category = $incident['category'];
    $description = $incident['description'];
    $zone_id = $incident['zone_id'];
    $street = $incident['street'];
    $latitude = $incident['latitude'];
    $longitude = $incident['longitude'];
    $priority = $incident['priority'];
    $status = $incident['status'];
    $assigned_tanod_id = $incident['assigned_tanod_id'];
    $incident_date = $incident['incident_date'] ?? '';
    $incident_time = $incident['incident_time'] ?? '';
    $complainant_name = $incident['complainant_name'] ?? '';
    $complainant_address = $incident['complainant_address'] ?? '';
    $respondent_name = $incident['respondent_name'] ?? '';
    $respondent_address = $incident['respondent_address'] ?? '';
    $settlement_details = $incident['settlement_details'] ?? '';
    $blotter_type = $incident['blotter_type'] ?? '';
    $responding_unit = $incident['responding_unit'] ?? '';
    $num_victims = $incident['num_victims'] ?? '';
}

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="max-w-4xl">
    <div class="flex items-center gap-3 mb-6">
        <a href="<?= APP_URL ?>/incidents/view.php?id=<?= $id ?>" class="p-2 text-dark-400 hover:text-dark-600 hover:bg-gray-100 rounded-lg transition-colors">
            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path></svg>
        </a>
        <div>
            <h1 class="text-xl font-bold text-dark-900">Edit <?= h($incident['incident_id']) ?></h1>
            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium mt-1 <?= $reportType === 'blotter' ? 'bg-amber-50 text-amber-700' : 'bg-blue-50 text-blue-700' ?>"><?= $typeLabel ?></span>
        </div>
    </div>

    <?php if ($errors): ?>
    <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm">
        <ul class="list-disc list-inside"><?php foreach ($errors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>

    <form method="POST" class="space-y-6">
        <?= csrfField() ?>

        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
            <h3 class="text-sm font-semibold text-dark-800 mb-4" data-i18n="form.details_heading"><?= $typeLabel ?> Details</h3>

            <div class="mb-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.title">Title</label>
                <input type="text" name="title" value="<?= h($title) ?>"
                    class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                    placeholder="Brief title for the incident">
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.category">Category *</label>
                    <select name="category" required class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select category</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?= h($cat) ?>" <?= $category === $cat ? 'selected' : '' ?>><?= h($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.date_of_incident">Date of Incident *</label>
                    <input type="date" name="incident_date" required value="<?= h($incident_date ?? '') ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.time_of_incident">Time of Incident</label>
                    <input type="time" name="incident_time" value="<?= h($incident_time ?? '') ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.priority">Priority *</label>
                    <select name="priority" required class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="Low" <?= $priority === 'Low' ? 'selected' : '' ?>>Low</option>
                        <option value="Moderate" <?= $priority === 'Moderate' ? 'selected' : '' ?>>Moderate</option>
                        <option value="High" <?= $priority === 'High' ? 'selected' : '' ?>>High</option>
                        <option value="Urgent" <?= $priority === 'Urgent' ? 'selected' : '' ?>>Urgent</option>
                    </select>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.status">Status *</label>
                    <select name="status" required class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="Pending" <?= $status === 'Pending' ? 'selected' : '' ?>>Pending</option>
                        <option value="In Progress" <?= $status === 'In Progress' ? 'selected' : '' ?>>In Progress</option>
                        <option value="Resolved" <?= $status === 'Resolved' ? 'selected' : '' ?>>Resolved</option>
                    </select>
                </div>

                <?php if (isSuperAdmin()): ?>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Barangay *</label>
                    <select name="barangay_id" id="barangaySelect" onchange="loadBarangayData(this.value)" class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select barangay</option>
                        <?php foreach ($allBarangays as $b): ?>
                        <option value="<?= $b['id'] ?>" <?= $activeBarangayId == $b['id'] ? 'selected' : '' ?>><?= h($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Zone *</label>
                    <select name="zone_id" id="zoneSelect" required class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select zone</option>
                        <?php foreach ($zones as $z): ?>
                        <option value="<?= $z['id'] ?>" <?= $zone_id == $z['id'] ? 'selected' : '' ?>><?= h($z['name']) ?> (<?= h($z['effective_risk'] ?? 'low') ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.street">Street / Location</label>
                    <input type="text" name="street" value="<?= h($street) ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="e.g. Rizal Street">
                </div>

                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.assign_tanod">Assign Tanod</label>
                    <select name="assigned_tanod_id" id="tanodSelect" class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Unassigned</option>
                        <?php foreach ($tanods as $t): ?>
                        <option value="<?= $t['id'] ?>" <?= $assigned_tanod_id == $t['id'] ? 'selected' : '' ?>><?= h($t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="mt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5" data-i18n="form.description">Description *</label>
                <textarea name="description" rows="4" required
                    class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none resize-none"
                    placeholder="Provide details about the incident..."><?= h($description) ?></textarea>
            </div>
        </div>

        <?php if ($reportType === 'blotter'): ?>
        <!-- Blotter-specific fields -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
            <h3 class="text-sm font-semibold text-dark-800 mb-4" data-i18n="form.blotter_info">Blotter Information</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Blotter Type</label>
                    <select name="blotter_type" class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select type</option>
                        <?php foreach (['Mediation', 'Conciliation', 'Arbitration', 'Other'] as $bt): ?>
                        <option value="<?= h($bt) ?>" <?= ($blotter_type ?? '') === $bt ? 'selected' : '' ?>><?= h($bt) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div></div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Complainant Name</label>
                    <input type="text" name="complainant_name" value="<?= h($complainant_name) ?>" data-validate="name"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Full name of complainant">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Complainant Address</label>
                    <input type="text" name="complainant_address" value="<?= h($complainant_address) ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Address of complainant">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Respondent Name</label>
                    <input type="text" name="respondent_name" value="<?= h($respondent_name) ?>" data-validate="name"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Full name of respondent">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Respondent Address</label>
                    <input type="text" name="respondent_address" value="<?= h($respondent_address) ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Address of respondent">
                </div>
            </div>
            <div class="mt-4">
                <label class="block text-sm font-medium text-gray-700 mb-1.5">Settlement Details</label>
                <textarea name="settlement_details" rows="3"
                    class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none resize-none"
                    placeholder="Details of settlement or resolution (if any)..."><?= h($settlement_details) ?></textarea>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($reportType === 'incident'): ?>
        <!-- Incident-specific fields -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
            <h3 class="text-sm font-semibold text-dark-800 mb-4" data-i18n="form.incident_info">Incident Information</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Complainant Name</label>
                    <input type="text" name="complainant_name" value="<?= h($complainant_name) ?>" data-validate="name"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Full name of complainant / reporting party">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Respondent Name</label>
                    <input type="text" name="respondent_name" value="<?= h($respondent_name) ?>" data-validate="name"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="Full name of respondent / suspect (if known)">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Responding Unit</label>
                    <input type="text" name="responding_unit" value="<?= h($responding_unit) ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="e.g. Tanod Team Alpha, PNP Unit">
                </div>
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-1.5">Number of Victims</label>
                    <input type="number" name="num_victims" min="0" value="<?= h($num_victims) ?>"
                        class="w-full px-3 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="0">
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- Map Picker -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6">
            <h3 class="text-sm font-semibold text-dark-800 mb-4" data-i18n="form.location">Location (Click on map to set)</h3>
            <div id="mapPicker" class="h-72 rounded-lg border border-gray-200 mb-3"></div>
            <div class="grid grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs text-dark-400 mb-1">Latitude</label>
                    <input type="text" name="latitude" id="latitude" value="<?= h($latitude) ?>" readonly
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm bg-gray-50">
                </div>
                <div>
                    <label class="block text-xs text-dark-400 mb-1">Longitude</label>
                    <input type="text" name="longitude" id="longitude" value="<?= h($longitude) ?>" readonly
                        class="w-full px-3 py-2 border border-gray-200 rounded-lg text-sm bg-gray-50">
                </div>
            </div>
        </div>

        <div class="flex items-center gap-3">
            <button type="submit" class="px-6 py-2.5 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors shadow-sm" data-i18n="btn.update_record">
            Update <?= $typeLabel ?>
            </button>
            <a href="<?= APP_URL ?>/incidents/view.php?id=<?= $id ?>" class="px-6 py-2.5 border border-gray-300 text-dark-600 rounded-lg text-sm hover:bg-gray-50 transition-colors" data-i18n="btn.cancel">Cancel</a>
        </div>
    </form>

    <!-- ═══════════════════════════════════════════ -->
    <!-- Evidence Section -->
    <!-- ═══════════════════════════════════════════ -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-6 mt-6" id="evidence-section">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2">
                <svg class="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"></path></svg>
                <h3 class="text-sm font-semibold text-dark-800">Evidence (<span id="evidenceCount"><?= count($evidenceList) ?></span>)</h3>
            </div>
        </div>

        <!-- Upload Evidence Zone -->
        <div id="editUploadZone" class="mb-4">
            <div class="border-2 border-dashed border-gray-300 rounded-xl p-4 hover:border-blue-400 transition-all cursor-pointer relative"
                 onclick="document.getElementById('editFileInput').click()" id="editDropArea">
                <div class="flex items-center gap-3">
                    <div class="w-10 h-10 bg-blue-50 rounded-lg flex items-center justify-center flex-shrink-0">
                        <svg class="w-5 h-5 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path></svg>
                    </div>
                    <div class="flex-1">
                        <p class="text-sm font-medium text-dark-700">Drop files here or click to upload evidence</p>
                        <p class="text-xs text-dark-400 mt-0.5">Images, Videos, PDF, WebP • Max 25MB each</p>
                    </div>
                </div>
                <input type="file" id="editFileInput" multiple accept="image/*,video/*,.pdf,.webp" class="hidden">
            </div>
            <div id="editUploadProgress" class="space-y-2 mt-2 hidden"></div>
        </div>

        <!-- Evidence Grid -->
        <div id="editEvidenceGrid">
        <?php if (empty($evidenceList)): ?>
            <p class="text-sm text-dark-400" id="editEmptyEvidence">No evidence uploaded yet.</p>
        <?php else: ?>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <?php foreach ($evidenceList as $ev):
                    $fileUrl = APP_URL . '/uploads/' . $ev['file_path'];
                    $isImage = strpos($ev['file_type'] ?? '', 'image') === 0;
                    $isVideo = strpos($ev['file_type'] ?? '', 'video') === 0;
                ?>
                    <div class="border border-gray-200 rounded-lg p-2 hover:border-blue-300 transition-colors relative group" id="evidence-card-<?= $ev['id'] ?>">
                        <?php if ($isImage): ?>
                            <img src="<?= h($fileUrl) ?>" alt="Evidence" class="w-full h-24 object-cover rounded cursor-pointer" loading="lazy">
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
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                        <?php endif; ?>
                        <div class="mt-1.5">
                            <p class="text-xs text-dark-500 truncate"><?= h(basename($ev['file_path'])) ?></p>
                            <p class="text-xs text-dark-400"><?= formatDate($ev['created_at']) ?></p>
                        </div>
                        <div class="flex items-center gap-1 mt-1">
                            <a href="<?= h($fileUrl) ?>" download class="flex-1 text-center text-xs text-blue-600 hover:underline">Download</a>
                            <button type="button" onclick="deleteEvidence(<?= $ev['id'] ?>, this)"
                                class="text-xs text-red-500 hover:text-red-700 hover:underline" title="Delete evidence">
                                Delete
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        </div>
    </div>
</div>

<script>
const APP_URL = '<?= APP_URL ?>';
const RISK_COLORS = {
    high:     { fill: '#ef4444', border: '#b91c1c' },
    moderate: { fill: '#f59e0b', border: '#b45309' },
    low:      { fill: '#22c55e', border: '#15803d' }
};

const pickerMap = L.map('mapPicker').setView([13.931, 121.423], 14);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    attribution: '© OpenStreetMap'
}).addTo(pickerMap);

// Layer groups for dynamic updates
const boundaryLayerGroup = L.layerGroup().addTo(pickerMap);
const zoneLayerGroup = L.layerGroup().addTo(pickerMap);
const maskLayerGroup = L.layerGroup().addTo(pickerMap);
let zonePolygons = [];

// Draw initial boundary and zones (if available)
let boundary = <?= $boundaryGeoJson ?: 'null' ?>;
const initialZones = <?= json_encode($zones) ?>;

function renderMapData(boundaryData, zonesData) {
    boundaryLayerGroup.clearLayers();
    zoneLayerGroup.clearLayers();
    maskLayerGroup.clearLayers();
    zonePolygons = [];

    if (boundaryData) {
        const bLayer = L.geoJSON({ type: 'Feature', geometry: boundaryData }, {
            style: { color: '#3b82f6', weight: 3, fillColor: '#3b82f6', fillOpacity: 0.04, dashArray: '10, 6' }
        }).addTo(boundaryLayerGroup);
        pickerMap.fitBounds(bLayer.getBounds(), { padding: [30, 30] });
    }

    // Draw zones with risk colors
    (zonesData || []).forEach(zone => {
        const geoStr = typeof zone.geojson === 'string' ? zone.geojson : JSON.stringify(zone.geojson);
        if (!geoStr) return;
        try {
            const geo = JSON.parse(geoStr);
            const risk = zone.effective_risk || 'low';
            const rc = RISK_COLORS[risk] || RISK_COLORS.low;

            const layer = L.geoJSON({ type: 'Feature', geometry: geo }, {
                style: { color: rc.border, weight: 2, fillColor: rc.fill, fillOpacity: 0.30 }
            });
            layer.bindTooltip(zone.name + ' (' + risk.toUpperCase() + ')', { sticky: true, direction: 'top' });
            layer.on('click', (e) => {
                document.getElementById('zoneSelect').value = zone.id;
                const lat = e.latlng.lat.toFixed(8);
                const lng = e.latlng.lng.toFixed(8);
                document.getElementById('latitude').value = lat;
                document.getElementById('longitude').value = lng;
                if (marker) marker.setLatLng(e.latlng);
                else marker = L.marker(e.latlng).addTo(pickerMap);
            });
            layer.addTo(zoneLayerGroup);
            zonePolygons.push({ id: zone.id, layer });
        } catch(e) {}
    });

    // World-mask clipping
    if (boundaryData) {
        const worldOuter = [[-90, -180], [-90, 180], [90, 180], [90, -180], [-90, -180]];
        let holeCoords = [];
        if (boundaryData.type === 'Polygon') {
            holeCoords = boundaryData.coordinates[0].map(c => [c[1], c[0]]);
        } else if (boundaryData.type === 'MultiPolygon') {
            let max = 0;
            boundaryData.coordinates.forEach(poly => {
                if (poly[0].length > max) { max = poly[0].length; holeCoords = poly[0].map(c => [c[1], c[0]]); }
            });
        }
        if (holeCoords.length > 0) {
            L.polygon([worldOuter, holeCoords], {
                color: 'none', weight: 0,
                fillColor: '#ffffff', fillOpacity: 0.95,
                interactive: false
            }).addTo(maskLayerGroup);
        }
    }
}

// Initial render
renderMapData(boundary, initialZones);

let marker = null;

// If values already exist, show marker
const existingLat = document.getElementById('latitude').value;
const existingLng = document.getElementById('longitude').value;
if (existingLat && existingLng) {
    marker = L.marker([parseFloat(existingLat), parseFloat(existingLng)]).addTo(pickerMap);
    pickerMap.setView([parseFloat(existingLat), parseFloat(existingLng)], 16);
}

pickerMap.on('click', function(e) {
    const lat = e.latlng.lat.toFixed(8);
    const lng = e.latlng.lng.toFixed(8);
    document.getElementById('latitude').value = lat;
    document.getElementById('longitude').value = lng;

    if (marker) {
        marker.setLatLng(e.latlng);
    } else {
        marker = L.marker(e.latlng).addTo(pickerMap);
    }

    // Auto-detect which zone was clicked
    const pt = e.latlng;
    for (const zp of zonePolygons) {
        let inside = false;
        zp.layer.eachLayer(l => {
            if (l.getBounds && l.getBounds().contains(pt)) inside = true;
        });
        if (inside) {
            document.getElementById('zoneSelect').value = zp.id;
            break;
        }
    }
});

<?php if (isSuperAdmin()): ?>
// Super Admin: dynamic barangay loading
function loadBarangayData(barangayId) {
    if (!barangayId) return;
    fetch(APP_URL + '/api/barangay_data.php?barangay_id=' + barangayId)
        .then(r => r.json())
        .then(data => {
            if (data.error) { console.error(data.error); return; }

            // Update zone dropdown
            const zoneSelect = document.getElementById('zoneSelect');
            zoneSelect.innerHTML = '<option value="">Select zone</option>';
            (data.zones || []).forEach(z => {
                const opt = document.createElement('option');
                opt.value = z.id;
                opt.textContent = z.name + ' (' + (z.effective_risk || 'low') + ')';
                zoneSelect.appendChild(opt);
            });

            // Update tanod dropdown
            const tanodSelect = document.getElementById('tanodSelect');
            tanodSelect.innerHTML = '<option value="">Unassigned</option>';
            (data.tanods || []).forEach(t => {
                const opt = document.createElement('option');
                opt.value = t.id;
                opt.textContent = t.name;
                tanodSelect.appendChild(opt);
            });

            // Update map
            boundary = data.boundary_geojson || null;
            renderMapData(boundary, data.zones);
        })
        .catch(e => console.error('Failed to load barangay data:', e));
}
<?php endif; ?>

setTimeout(() => pickerMap.invalidateSize(), 300);
</script>

<!-- Evidence Upload & Delete JS -->
<script>
const EDIT_APP_URL = '<?= APP_URL ?>';
const EDIT_INCIDENT_ID = <?= $id ?>;

const editDropArea = document.getElementById('editDropArea');
const editFileInput = document.getElementById('editFileInput');
const editProgressArea = document.getElementById('editUploadProgress');
const editEvidenceGrid = document.getElementById('editEvidenceGrid');

// Drag and drop
['dragenter', 'dragover'].forEach(evt => {
    editDropArea.addEventListener(evt, e => {
        e.preventDefault(); e.stopPropagation();
        editDropArea.classList.add('border-blue-500', 'bg-blue-50');
    });
});
['dragleave', 'drop'].forEach(evt => {
    editDropArea.addEventListener(evt, e => {
        e.preventDefault(); e.stopPropagation();
        editDropArea.classList.remove('border-blue-500', 'bg-blue-50');
    });
});

editDropArea.addEventListener('drop', e => {
    const files = e.dataTransfer.files;
    if (files.length) editUploadFiles(files);
});

editFileInput.addEventListener('change', () => {
    if (editFileInput.files.length) editUploadFiles(editFileInput.files);
    editFileInput.value = '';
});

function editUploadFiles(files) {
    editProgressArea.classList.remove('hidden');
    Array.from(files).forEach(file => {
        const progressId = 'ep_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5);
        const originalSize = editFormatSize(file.size);
        editProgressArea.insertAdjacentHTML('beforeend', `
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
                        <span class="text-[10px] text-gray-400">${originalSize}</span>
                        <div class="flex-1 bg-gray-200 rounded-full h-1.5">
                            <div class="bg-blue-500 h-1.5 rounded-full transition-all" style="width: 0%" id="${progressId}_bar"></div>
                        </div>
                    </div>
                </div>
                <span class="text-xs text-dark-400" id="${progressId}_pct">0%</span>
            </div>
        `);

        if (file.type.startsWith('image/') && file.size > 500 * 1024) {
            editCompressImage(file, 1920, 0.8).then(blob => {
                editDoUpload(blob, file.name, progressId);
            }).catch(() => editDoUpload(file, file.name, progressId));
        } else {
            editDoUpload(file, file.name, progressId);
        }
    });
}

function editCompressImage(file, maxDim, quality) {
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
            canvas.getContext('2d').drawImage(img, 0, 0, w, h);
            canvas.toBlob(blob => { if (blob) resolve(blob); else reject(); }, 'image/jpeg', quality);
        };
        img.onerror = reject;
        img.src = url;
    });
}

function editFormatSize(bytes) {
    if (bytes < 1024) return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
}

function editDoUpload(blob, filename, progressId) {
    const formData = new FormData();
    formData.append('incident_id', EDIT_INCIDENT_ID);
    formData.append('evidence_file', blob, filename);

    const xhr = new XMLHttpRequest();
    xhr.open('POST', EDIT_APP_URL + '/api/upload_evidence.php');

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
                    <p class="text-sm text-green-700 font-medium">${filename} uploaded</p>
                `;
                const empty = document.getElementById('editEmptyEvidence');
                if (empty) empty.remove();
                editAddEvidenceCard(res.evidence);
                const countEl = document.getElementById('evidenceCount');
                if (countEl) countEl.textContent = parseInt(countEl.textContent || '0') + 1;
                setTimeout(() => { el.remove(); if (!editProgressArea.children.length) editProgressArea.classList.add('hidden'); }, 3000);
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
        document.getElementById(progressId).innerHTML = '<p class="text-sm text-red-700">Network error uploading ' + filename + '</p>';
    };

    xhr.send(formData);
}

function editAddEvidenceCard(ev) {
    const isImage = ev.file_type.startsWith('image');
    const isVideo = ev.file_type.startsWith('video');
    let preview = '';
    if (isImage) {
        preview = `<img src="${ev.file_url}" alt="Evidence" class="w-full h-24 object-cover rounded cursor-pointer" loading="lazy">`;
    } else if (isVideo) {
        preview = `<div class="w-full h-24 bg-gray-800 rounded flex items-center justify-center relative">
            <video src="${ev.file_url}" class="w-full h-full object-cover rounded" preload="metadata"></video>
            <div class="absolute inset-0 flex items-center justify-center">
                <div class="w-10 h-10 bg-white bg-opacity-90 rounded-full flex items-center justify-center">
                    <svg class="w-5 h-5 text-blue-600 ml-0.5" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"></path></svg>
                </div>
            </div>
        </div>`;
    } else {
        preview = `<div class="w-full h-24 bg-gray-50 rounded flex items-center justify-center">
            <svg class="w-8 h-8 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
            </svg>
        </div>`;
    }

    let gridDiv = editEvidenceGrid.querySelector('.grid');
    if (!gridDiv) {
        editEvidenceGrid.innerHTML = '<div class="grid grid-cols-2 sm:grid-cols-3 gap-3"></div>';
        gridDiv = editEvidenceGrid.querySelector('.grid');
    }

    const card = document.createElement('div');
    card.className = 'border border-gray-200 rounded-lg p-2 hover:border-blue-300 transition-colors relative group';
    card.id = 'evidence-card-' + (ev.id || Date.now());
    card.style.animation = 'fadeIn 0.3s ease-out';
    card.innerHTML = `
        ${preview}
        <div class="mt-1.5">
            <p class="text-xs text-dark-500 truncate">${ev.file_path}</p>
            <p class="text-xs text-dark-400">${ev.created_at}</p>
        </div>
        <div class="flex items-center gap-1 mt-1">
            <a href="${ev.file_url}" download class="flex-1 text-center text-xs text-blue-600 hover:underline">Download</a>
            <button type="button" onclick="deleteEvidence(${ev.id || 0}, this)"
                class="text-xs text-red-500 hover:text-red-700 hover:underline" title="Delete evidence">Delete</button>
        </div>
    `;
    gridDiv.insertBefore(card, gridDiv.firstChild);
}

// Evidence deletion
function deleteEvidence(evidenceId, btn) {
    <?php if (isAdminLevel()): ?>
    // Admin can delete directly
    if (!confirm('Are you sure you want to delete this evidence?')) return;
    fetch(EDIT_APP_URL + '/api/delete_evidence.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ evidence_id: evidenceId, action: 'delete' })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            const card = btn.closest('[id^="evidence-card-"]');
            if (card) { card.style.animation = 'fadeOut 0.3s ease-out forwards'; setTimeout(() => card.remove(), 300); }
            const countEl = document.getElementById('evidenceCount');
            if (countEl) countEl.textContent = Math.max(0, parseInt(countEl.textContent || '1') - 1);
        } else {
            alert(res.error || 'Failed to delete evidence.');
        }
    })
    .catch(() => alert('Network error.'));
    <?php else: ?>
    // Clerk requests deletion (needs admin approval)
    if (!confirm('Request deletion of this evidence? An admin must approve before it is removed.')) return;
    fetch(EDIT_APP_URL + '/api/delete_evidence.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ evidence_id: evidenceId, action: 'request_delete' })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            const card = btn.closest('[id^="evidence-card-"]');
            if (card) card.style.opacity = '0.5';
            btn.textContent = 'Pending';
            btn.disabled = true;
            btn.classList.remove('text-red-500', 'hover:text-red-700');
            btn.classList.add('text-yellow-600');
        } else {
            alert(res.error || 'Failed to request deletion.');
        }
    })
    .catch(() => alert('Network error.'));
    <?php endif; ?>
}
</script>

<style>
@keyframes fadeIn {
    from { opacity: 0; transform: translateY(10px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes fadeOut {
    from { opacity: 1; }
    to { opacity: 0; transform: scale(0.95); }
}
</style>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
