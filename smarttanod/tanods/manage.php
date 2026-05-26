<?php
/**
 * SmartTanod - Barangay Tanods Management
 * Allows barangay users to manage tanods for their own barangay.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();

// Super Admin should use tanods/index.php
if (isSuperAdmin()) {
    redirect('tanods/index.php');
}

$pageTitle = 'Tanods Management';
$barangayId = $_SESSION['barangay_id'] ?? 0;
$barangayName = $_SESSION['barangay_name'] ?? '';

if (!$barangayId) {
    setFlash('error', 'No barangay assigned to your account.');
    redirect('dashboard.php');
}

// Handle create
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $mobile_number = trim($_POST['mobile_number'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    if ($name) {
        // Server-side validation
        if (!validateName($name)) {
            setFlash('error', 'Invalid name. Only letters, spaces, periods, and hyphens allowed.');
            redirect('tanods/manage.php');
        }
        if ($mobile_number && !validatePhone($mobile_number)) {
            setFlash('error', 'Invalid phone number. Use Philippine format: 09XXXXXXXXX (11 digits).');
            redirect('tanods/manage.php');
        }
        $stmt = $pdo->prepare("INSERT INTO tanods (name, barangay_id, mobile_number, address, status) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$name, $barangayId, $mobile_number ?: null, $address ?: null, $status]);
        setFlash('success', 'Tanod added successfully.');
    }
    redirect('tanods/manage.php');
}

// Handle update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    $name = trim($_POST['name'] ?? '');
    $mobile_number = trim($_POST['mobile_number'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $status = $_POST['status'] ?? 'Active';

    if ($id && $name) {
        // Verify tanod belongs to this barangay
        $tanodCheck = $pdo->prepare("SELECT id FROM tanods WHERE id = ? AND barangay_id = ?");
        $tanodCheck->execute([$id, $barangayId]);

        if ($tanodCheck->fetch()) {
            $stmt = $pdo->prepare("UPDATE tanods SET name=?, mobile_number=?, address=?, status=? WHERE id=? AND barangay_id=?");
            $stmt->execute([$name, $mobile_number ?: null, $address ?: null, $status, $id, $barangayId]);
            setFlash('success', 'Tanod updated successfully.');
        } else {
            setFlash('error', 'Access denied.');
        }
    }
    redirect('tanods/manage.php');
}

// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_tanod'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    if ($id) {
        $pdo->prepare("DELETE FROM tanods WHERE id = ? AND barangay_id = ?")->execute([$id, $barangayId]);
        setFlash('success', 'Tanod removed.');
    }
    redirect('tanods/manage.php');
}

// Fetch tanods for this barangay only
$stmt = $pdo->prepare("SELECT t.* FROM tanods t WHERE t.barangay_id = ? ORDER BY t.name");
$stmt->execute([$barangayId]);
$tanods = $stmt->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Add Tanod Form -->
    <div class="lg:col-span-1">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-dark-800 mb-4">Add New Tanod</h3>
            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Name *</label>
                    <input type="text" name="name" required data-validate="name" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Full name">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Mobile Number</label>
                    <input type="text" name="mobile_number" data-validate="phone" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="09XXXXXXXXX">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Address</label>
                    <input type="text" name="address" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="e.g. 123 Rizal St.">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Status</label>
                    <select name="status" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="Active">Active</option>
                        <option value="Inactive">Inactive</option>
                    </select>
                </div>
                <button type="submit" name="create" value="1" class="w-full px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">Add Tanod</button>
            </form>
        </div>
    </div>

    <!-- Tanods List -->
    <div class="lg:col-span-2">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3">
                <h3 class="text-sm font-semibold text-dark-800"><?= count($tanods) ?> Tanods — <?= h($barangayName) ?></h3>
                <div class="relative w-full sm:w-64">
                    <svg class="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                    <input type="text" id="tanodSearch" placeholder="Search tanods..." class="w-full pl-9 pr-3 py-1.5 border border-gray-300 rounded-lg text-xs focus:ring-2 focus:ring-blue-500 outline-none" oninput="filterTanodTable()">
                </div>
            </div>
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                        <th class="px-5 py-3">Name</th>
                        <th class="px-5 py-3">Mobile</th>
                        <th class="px-5 py-3">Address</th>
                        <th class="px-5 py-3">Status</th>
                        <th class="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php if (empty($tanods)): ?>
                    <tr><td colspan="5" class="px-5 py-8 text-center text-dark-400">No tanods registered yet. Add your first tanod above.</td></tr>
                    <?php else: foreach ($tanods as $t): ?>
                    <tr class="hover:bg-gray-50" id="row-<?= $t['id'] ?>">
                        <td class="px-5 py-3 font-medium"><?= h($t['name']) ?></td>
                        <td class="px-5 py-3 text-xs text-dark-500"><?= h($t['mobile_number'] ?? '—') ?></td>
                        <td class="px-5 py-3 text-xs text-dark-500"><?= h($t['address'] ?? '—') ?></td>
                        <td class="px-5 py-3">
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium <?= $t['status'] === 'Active' ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500' ?>">
                                <?= h($t['status']) ?>
                            </span>
                        </td>
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-2">
                                <button onclick="editTanod(<?= htmlspecialchars(json_encode($t), ENT_QUOTES) ?>)" class="p-1.5 text-dark-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                </button>
                                <a href="javascript:void(0)" onclick="confirmAction({title:'Remove Tanod', message:'Are you sure you want to remove this tanod?', confirmText:'Remove', style:'danger', onConfirm:function(){ document.getElementById('deleteTanodId').value=<?= $t['id'] ?>; document.getElementById('deleteTanodForm').submit(); }})" class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div id="editModal" class="gov-modal-overlay hidden" onclick="if(event.target===this) closeModal()">
    <div class="gov-modal gov-modal-lg">
        <div class="gov-modal-header">
            <h3 class="gov-modal-title">Edit Tanod</h3>
            <button class="gov-modal-close" onclick="closeModal()">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="id" id="edit_id">
            <div class="gov-modal-body" style="padding-bottom:8px">
                <div class="gov-form-group">
                    <label class="gov-form-label">Name</label>
                    <input type="text" name="name" id="edit_name" required data-validate="name" class="gov-form-input">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Mobile Number</label>
                    <input type="text" name="mobile_number" id="edit_mobile" data-validate="phone" class="gov-form-input" placeholder="09XXXXXXXXX">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Address</label>
                    <input type="text" name="address" id="edit_address" class="gov-form-input" placeholder="e.g. 123 Rizal St.">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Status</label>
                    <select name="status" id="edit_status" class="gov-form-input">
                        <option value="Active">Active</option>
                        <option value="Inactive">Inactive</option>
                    </select>
                </div>
            </div>
            <div class="gov-modal-footer">
                <button type="button" onclick="closeModal()" class="gov-btn gov-btn-cancel">Cancel</button>
                <button type="submit" name="update" value="1" class="gov-btn gov-btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="deleteTanodForm" method="POST" class="hidden">
    <?= csrfField() ?>
    <input type="hidden" name="id" id="deleteTanodId">
    <input type="hidden" name="delete_tanod" value="1">
</form>

<script>
function editTanod(t) {
    document.getElementById('edit_id').value = t.id;
    document.getElementById('edit_name').value = t.name;
    document.getElementById('edit_mobile').value = t.mobile_number || '';
    document.getElementById('edit_address').value = t.address || '';
    document.getElementById('edit_status').value = t.status;
    document.getElementById('editModal').classList.remove('hidden');
}
function closeModal() {
    document.getElementById('editModal').classList.add('hidden');
}

// ─── Instant table search ───
function filterTanodTable() {
    const query = document.getElementById('tanodSearch').value.toLowerCase().trim();
    const rows = document.querySelectorAll('tbody tr[id^="row-"]');
    let visible = 0;
    rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        const match = !query || text.includes(query);
        row.style.display = match ? '' : 'none';
        if (match) visible++;
    });
}
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
