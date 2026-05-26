<?php
/**
 * SmartTanod - Barangay Settings
 * Allows Barangay Admins+ to manage logo, captain name, and barangay settings.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

// Must be at least Barangay Admin
if (!isAdminLevel()) {
    setFlash('error', 'Access denied. Admin privileges required.');
    redirect('dashboard.php');
}

$barangayId = $_SESSION['barangay_id'] ?? 0;

// Super Admin can pick a barangay
if (isSuperAdmin()) {
    $barangayId = intval($_GET['barangay_id'] ?? $_POST['barangay_id'] ?? $barangayId);
}

// Fetch barangay info
$barangay = null;
if ($barangayId) {
    $stmt = $pdo->prepare("SELECT * FROM barangays WHERE id = ?");
    $stmt->execute([$barangayId]);
    $barangay = $stmt->fetch();
}

// Handle form submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $barangay) {
    validateCSRFToken($_POST['csrf_token'] ?? '');

    $messages = [];

    // Handle logo upload
    if (!empty($_FILES['barangay_logo']) && $_FILES['barangay_logo']['error'] === UPLOAD_ERR_OK) {
        $logoFile = $_FILES['barangay_logo'];
        $logoExt = strtolower(pathinfo($logoFile['name'], PATHINFO_EXTENSION));
        $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

        if (in_array($logoExt, $allowedExts) && $logoFile['size'] <= MAX_FILE_SIZE) {
            if (!is_dir(LOGO_DIR)) mkdir(LOGO_DIR, 0755, true);

            // Delete old logo
            if ($barangay['logo_path'] && file_exists(LOGO_DIR . $barangay['logo_path'])) {
                @unlink(LOGO_DIR . $barangay['logo_path']);
            }

            $logoFilename = 'logo_brgy_' . $barangayId . '_' . time() . '.' . $logoExt;
            if (move_uploaded_file($logoFile['tmp_name'], LOGO_DIR . $logoFilename)) {
                $pdo->prepare("UPDATE barangays SET logo_path = ? WHERE id = ?")->execute([$logoFilename, $barangayId]);
                $barangay['logo_path'] = $logoFilename;

                // Update session logo if it's user's own barangay
                if (($barangayId == ($_SESSION['barangay_id'] ?? 0))) {
                    $_SESSION['barangay_logo'] = $logoFilename;
                }
                $messages[] = 'Barangay logo updated successfully.';
            }
        } else {
            setFlash('error', 'Invalid logo file. Allowed: jpg, png, gif, webp. Max 25MB.');
            redirect("settings/index.php" . (isSuperAdmin() ? "?barangay_id={$barangayId}" : ""));
        }
    }

    // Handle captain name update
    if (isset($_POST['captain_name'])) {
        $captainName = trim($_POST['captain_name']);
        $pdo->prepare("UPDATE barangays SET captain_name = ? WHERE id = ?")->execute([$captainName, $barangayId]);
        $barangay['captain_name'] = $captainName;
        $messages[] = 'Punong Barangay name updated.';
    }

    if (!empty($messages)) {
        setFlash('success', implode(' ', $messages));
    }
    redirect("settings/index.php" . (isSuperAdmin() ? "?barangay_id={$barangayId}" : ""));
}

// Load barangays list for Super Admin picker
$barangaysList = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $barangaysList = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
}

$pageTitle = 'Settings';
require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="max-w-3xl">
    <div class="mb-6">
        <h1 class="text-xl font-bold text-dark-900" data-i18n="page.settings">Barangay Settings</h1>
        <p class="text-sm text-dark-400 mt-1">Manage your barangay's logo, Punong Barangay name, and preferences</p>
    </div>

    <?php if (isSuperAdmin()): ?>
    <!-- Barangay Picker -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5 mb-6">
        <form method="GET" class="flex items-end gap-3">
            <div class="flex-1">
                <label class="block text-xs font-medium text-gray-600 mb-1">Select Barangay</label>
                <select name="barangay_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                    <option value="">— Choose a Barangay —</option>
                    <?php foreach ($barangaysList as $brgy): ?>
                    <option value="<?= $brgy['id'] ?>" <?= $barangayId == $brgy['id'] ? 'selected' : '' ?>><?= h($brgy['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">Load</button>
        </form>
    </div>
    <?php endif; ?>

    <?php if (!$barangay): ?>
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-12 text-center">
        <svg class="w-12 h-12 text-gray-300 mx-auto mb-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
        <p class="text-dark-400 text-sm"><?= isSuperAdmin() ? 'Select a barangay above to manage its settings.' : 'No barangay assigned to your account.' ?></p>
    </div>
    <?php else: ?>
    <form method="POST" enctype="multipart/form-data" class="space-y-6">
        <?= csrfField() ?>
        <?php if (isSuperAdmin()): ?>
        <input type="hidden" name="barangay_id" value="<?= $barangayId ?>">
        <?php endif; ?>

        <!-- Current Barangay Info -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 bg-gray-50">
                <h3 class="text-sm font-semibold text-dark-800" data-i18n="settings.general">Barangay Information</h3>
            </div>
            <div class="p-6">
                <div class="flex items-center gap-4 mb-4">
                    <?php if ($barangay['logo_path'] && file_exists(LOGO_DIR . $barangay['logo_path'])): ?>
                    <img src="<?= APP_URL ?>/uploads/logos/<?= h($barangay['logo_path']) ?>" alt="Logo" 
                        class="w-16 h-16 rounded-xl object-cover border border-gray-200 shadow-sm">
                    <?php else: ?>
                    <div class="w-16 h-16 bg-gradient-to-br from-blue-500 to-blue-700 rounded-xl flex items-center justify-center text-white">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path></svg>
                    </div>
                    <?php endif; ?>
                    <div>
                        <h4 class="text-lg font-bold text-dark-900"><?= h($barangay['name']) ?></h4>
                        <p class="text-xs text-dark-400">ID: <?= $barangay['id'] ?></p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Logo Upload -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 bg-gray-50">
                <h3 class="text-sm font-semibold text-dark-800" data-i18n="settings.logo">Barangay Logo</h3>
                <p class="text-xs text-dark-400 mt-0.5">This logo appears in the sidebar, report headers, and exports</p>
            </div>
            <div class="p-6">
                <div class="flex items-center gap-4">
                    <div id="settingsLogoPreviewBox" class="w-20 h-20 bg-gray-100 rounded-xl flex items-center justify-center overflow-hidden border-2 border-dashed border-gray-300 flex-shrink-0">
                        <?php if ($barangay['logo_path'] && file_exists(LOGO_DIR . $barangay['logo_path'])): ?>
                        <img src="<?= APP_URL ?>/uploads/logos/<?= h($barangay['logo_path']) ?>" alt="Current Logo" class="w-full h-full object-cover">
                        <?php else: ?>
                        <svg class="w-8 h-8 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        <?php endif; ?>
                    </div>
                    <div>
                        <input type="file" name="barangay_logo" accept="image/*"
                            class="text-sm text-gray-500 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100 transition-all">
                        <p class="text-xs text-gray-400 mt-2">Accepts: JPG, PNG, GIF, WebP (max 25MB)</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Punong Barangay Name -->
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-6 py-4 border-b border-gray-100 bg-gray-50">
                <h3 class="text-sm font-semibold text-dark-800">Punong Barangay</h3>
                <p class="text-xs text-dark-400 mt-0.5">Name used in the Letter of Endorsement</p>
            </div>
            <div class="p-6">
                <div>
                    <label class="block text-sm font-medium text-gray-700 mb-2" data-i18n="settings.captain_name">Barangay Captain Name</label>
                    <input type="text" name="captain_name" value="<?= h($barangay['captain_name'] ?? '') ?>"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none"
                        placeholder="e.g. Hon. Juan Dela Cruz">
                    <p class="text-xs text-gray-400 mt-2">This name appears on the endorsement letter signature block</p>
                </div>
            </div>
        </div>

        <!-- Save Button -->
        <div class="flex justify-end">
            <button type="submit"
                class="inline-flex items-center gap-2 px-6 py-2.5 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                <span data-i18n="settings.save_changes">Save Changes</span>
            </button>
        </div>
    </form>
    <?php endif; ?>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
