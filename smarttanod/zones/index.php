<?php
/**
 * SmartTanod - Zones Management
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();
requireAdmin();

$pageTitle = 'Zones Management';

// Handle create
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $direction = trim($_POST['direction'] ?? '');

    if ($name && $direction) {
        $stmt = $pdo->prepare("INSERT INTO zones (name, direction) VALUES (?, ?)");
        $stmt->execute([$name, $direction]);
        setFlash('success', 'Zone added.');
    }
    redirect('zones/index.php');
}

// Handle update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $direction = trim($_POST['direction'] ?? '');

    if ($id && $name && $direction) {
        $pdo->prepare("UPDATE zones SET name=?, direction=? WHERE id=?")->execute([$name, $direction, $id]);
        setFlash('success', 'Zone updated.');
    }
    redirect('zones/index.php');
}

// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_zone'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    if ($id) {
        $pdo->prepare("DELETE FROM zones WHERE id = ?")->execute([$id]);
        setFlash('success', 'Zone removed.');
    }
    redirect('zones/index.php');
}

$zones = $pdo->query("SELECT z.*, (SELECT COUNT(*) FROM tanods WHERE zone_id = z.id) as tanod_count, (SELECT COUNT(*) FROM incidents WHERE zone_id = z.id) as incident_count FROM zones z ORDER BY z.name")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <div class="lg:col-span-1">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-dark-800 mb-4">Add New Zone</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Name *</label>
                    <input type="text" name="name" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="e.g. Zone E">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Direction *</label>
                    <select name="direction" required class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select</option>
                        <option value="Northern">Northern</option>
                        <option value="Eastern">Eastern</option>
                        <option value="Southern">Southern</option>
                        <option value="Western">Western</option>
                        <option value="Central">Central</option>
                    </select>
                </div>
                <button type="submit" name="create" value="1" class="w-full px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">Add Zone</button>
            </form>
        </div>
    </div>

    <div class="lg:col-span-2">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                        <th class="px-5 py-3">Zone</th>
                        <th class="px-5 py-3">Direction</th>
                        <th class="px-5 py-3">Tanods</th>
                        <th class="px-5 py-3">Incidents</th>
                        <th class="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach ($zones as $z): ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-5 py-3 font-medium"><?= h($z['name']) ?></td>
                        <td class="px-5 py-3"><?= h($z['direction']) ?></td>
                        <td class="px-5 py-3"><?= $z['tanod_count'] ?></td>
                        <td class="px-5 py-3"><?= $z['incident_count'] ?></td>
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-2">
                                <button onclick="editZone(<?= htmlspecialchars(json_encode($z), ENT_QUOTES) ?>)" class="p-1.5 text-dark-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                </button>
                                <a href="javascript:void(0)" onclick="confirmAction({title:'Delete Zone', message:'Are you sure you want to delete this zone? All associated data will be affected.', confirmText:'Delete', style:'danger', onConfirm:function(){ document.getElementById('deleteZoneId').value=<?= $z['id'] ?>; document.getElementById('deleteZoneForm').submit(); }})" class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="gov-modal-overlay hidden" onclick="if(event.target===this) document.getElementById('editModal').classList.add('hidden')">
    <div class="gov-modal">
        <div class="gov-modal-header">
            <h3 class="gov-modal-title">Edit Zone</h3>
            <button class="gov-modal-close" onclick="document.getElementById('editModal').classList.add('hidden')">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="id" id="edit_id">
            <div class="gov-modal-body" style="padding-bottom:8px">
                <div class="gov-form-group">
                    <label class="gov-form-label">Name</label>
                    <input type="text" name="name" id="edit_name" required class="gov-form-input">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Direction</label>
                    <select name="direction" id="edit_direction" required class="gov-form-input">
                        <option value="Northern">Northern</option>
                        <option value="Eastern">Eastern</option>
                        <option value="Southern">Southern</option>
                        <option value="Western">Western</option>
                        <option value="Central">Central</option>
                    </select>
                </div>
            </div>
            <div class="gov-modal-footer">
                <button type="button" onclick="document.getElementById('editModal').classList.add('hidden')" class="gov-btn gov-btn-cancel">Cancel</button>
                <button type="submit" name="update" value="1" class="gov-btn gov-btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="deleteZoneForm" method="POST" class="hidden">
    <?= csrfField() ?>
    <input type="hidden" name="id" id="deleteZoneId">
    <input type="hidden" name="delete_zone" value="1">
</form>

<script>
function editZone(z) {
    document.getElementById('edit_id').value = z.id;
    document.getElementById('edit_name').value = z.name;
    document.getElementById('edit_direction').value = z.direction;
    document.getElementById('editModal').classList.remove('hidden');
}
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
