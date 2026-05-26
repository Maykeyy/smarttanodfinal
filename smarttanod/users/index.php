<?php
/**
 * SmartTanod - Users Management
 * Super Admin: Create users, manage roles.
 * Only one Super Admin account exists (superadmin@gmail.com) — cannot assign super_admin role.
 * Enforces: 1 Barangay Admin + 1 Clerk per barangay.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();
requireAdmin();

$pageTitle = 'Users Management';

// Official Candelaria barangays
$candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
$barangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();

$formErrors = [];
$formSuccess = '';

// Handle Create User
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $newName = trim($_POST['new_name'] ?? '');
    $newEmail = trim($_POST['new_email'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';
    $newRole = $_POST['new_role'] ?? 'clerk';
    $newBarangayId = intval($_POST['new_barangay_id'] ?? 0);

    if (empty($newName)) $formErrors[] = 'Name is required.';
    if (empty($newEmail) || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) $formErrors[] = 'Valid email is required.';
    if (strlen($newPassword) < 6) $formErrors[] = 'Password must be at least 6 characters.';
    // Only allow clerk and barangay_admin roles
    if (!in_array($newRole, ['barangay_admin', 'clerk'])) {
        $formErrors[] = 'Invalid role. Only Clerk and Barangay Admin roles can be assigned.';
        $newRole = 'clerk';
    }

    if (empty($formErrors)) {
        // Check email
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $check->execute([$newEmail]);
        if ($check->fetch()) {
            $formErrors[] = 'Email already registered.';
        } else {
            // Enforce role+barangay limits: 1 Barangay Admin, max 2 Clerks
            if ($newBarangayId) {
                $maxAllowed = $newRole === 'clerk' ? 2 : 1;
                $roleCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE barangay_id = ? AND role = ? AND status = 'active'");
                $roleCheck->execute([$newBarangayId, $newRole]);
                $currentCount = (int)$roleCheck->fetchColumn();
                if ($currentCount >= $maxAllowed) {
                    $roleLabel = $newRole === 'barangay_admin' ? 'Barangay Admin' : 'Clerk';
                    $formErrors[] = "This barangay already has the maximum number of {$roleLabel}(s). Each barangay can have 1 Barangay Admin and up to 2 Clerks.";
                }
            }
        }
    }

    if (empty($formErrors)) {
            $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
            $brgyVal = $newBarangayId ?: null;
            $stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, barangay_id, status) VALUES (?, ?, ?, ?, ?, 'active')");
            $stmt->execute([$newName, $newEmail, $hashed, $newRole, $brgyVal]);
            setFlash('success', "User '{$newName}' created successfully.");
            redirect('users/index.php');
    }
}

// Handle Update User (from edit modal)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $uid = intval($_POST['edit_id'] ?? 0);
    $uName = trim($_POST['edit_name'] ?? '');
    $uEmail = trim($_POST['edit_email'] ?? '');
    $uPassword = $_POST['edit_password'] ?? '';
    $uRole = $_POST['edit_role'] ?? 'clerk';
    $uBarangayId = intval($_POST['edit_barangay_id'] ?? 0);

    $editErrors = [];
    if (!$uid) $editErrors[] = 'Invalid user.';
    if (empty($uName)) $editErrors[] = 'Name is required.';
    if (empty($uEmail) || !filter_var($uEmail, FILTER_VALIDATE_EMAIL)) $editErrors[] = 'Valid email is required.';
    if (!empty($uPassword) && strlen($uPassword) < 6) $editErrors[] = 'Password must be at least 6 characters.';

    // Prevent assigning super_admin role
    if (!in_array($uRole, ['barangay_admin', 'clerk'])) {
        $editErrors[] = 'Invalid role. Only Clerk and Barangay Admin roles can be assigned.';
        $uRole = 'clerk';
    }

    // Prevent editing the system Super Admin account
    $protectedCheck = $pdo->prepare("SELECT email, role FROM users WHERE id = ?");
    $protectedCheck->execute([$uid]);
    $targetUser = $protectedCheck->fetch();
    if ($targetUser && ($targetUser['email'] === 'superadmin@gmail.com' || $targetUser['role'] === 'super_admin')) {
        $editErrors[] = 'Cannot edit the system Super Admin account.';
    }

    // Check email uniqueness (excluding current user)
    if (empty($editErrors)) {
        $emailCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
        $emailCheck->execute([$uEmail, $uid]);
        if ($emailCheck->fetch()) {
            $editErrors[] = 'Email already in use by another user.';
        }
    }

    if (empty($editErrors)) {
        $brgyVal = $uBarangayId ?: null;
        if (!empty($uPassword)) {
            $hashed = password_hash($uPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET name=?, email=?, password=?, role=?, barangay_id=? WHERE id=?");
            $stmt->execute([$uName, $uEmail, $hashed, $uRole, $brgyVal, $uid]);
        } else {
            $stmt = $pdo->prepare("UPDATE users SET name=?, email=?, role=?, barangay_id=? WHERE id=?");
            $stmt->execute([$uName, $uEmail, $uRole, $brgyVal, $uid]);
        }
        setFlash('success', "User '{$uName}' updated successfully.");
    } else {
        setFlash('error', implode(' ', $editErrors));
    }
    redirect('users/index.php');
}



// Handle delete
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    if ($id) {
        // Prevent deleting own account or the superadmin@gmail.com account
        $protectedCheck = $pdo->prepare("SELECT email FROM users WHERE id = ?");
        $protectedCheck->execute([$id]);
        $targetUser = $protectedCheck->fetch();
        if ($id != $_SESSION['user_id'] && ($targetUser['email'] ?? '') !== 'superadmin@gmail.com') {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            setFlash('success', 'User removed.');
        } else {
            setFlash('error', 'Cannot delete your own account or the system super admin.');
        }
    }
    redirect('users/index.php');
}

// Fetch all users (no more pending filter)
$users = $pdo->query("SELECT u.*, b.name as barangay_name FROM users u LEFT JOIN barangays b ON u.barangay_id = b.id ORDER BY u.created_at DESC")->fetchAll();

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>



<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Create User Form -->
    <div class="lg:col-span-1">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-dark-800 mb-1" data-i18n="users.add_user">Create New User</h3>
            <p class="text-xs text-gray-400 mb-4">Created accounts are immediately active.</p>

            <?php if (!empty($formErrors)): ?>
            <div class="mb-4 px-3 py-2.5 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700">
                <ul class="list-disc list-inside space-y-0.5">
                    <?php foreach ($formErrors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <form method="POST" class="space-y-3">
                <?= csrfField() ?>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Full Name *</label>
                    <input type="text" name="new_name" required value="<?= h($_POST['new_name'] ?? '') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Juan Dela Cruz">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Email *</label>
                    <input type="email" name="new_email" required value="<?= h($_POST['new_email'] ?? '') ?>"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="user@gmail.com">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Password *</label>
                    <input type="password" name="new_password" required minlength="6"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Min. 6 characters">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Role *</label>
                    <select name="new_role" id="newRoleSelect" onchange="toggleBarangayField()" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="clerk">Clerk</option>
                        <option value="barangay_admin">Barangay Admin</option>
                    </select>
                </div>
                <div id="barangayFieldWrapper">
                    <label class="block text-xs font-medium text-gray-600 mb-1">Barangay</label>
                    <select name="new_barangay_id" class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none">
                        <option value="">Select barangay</option>
                        <?php foreach ($barangays as $b): ?>
                        <option value="<?= $b['id'] ?>"><?= h($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" name="create_user" value="1"
                    class="w-full px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                    Create User
                </button>
            </form>
        </div>
    </div>

    <!-- Users List -->
    <div class="lg:col-span-2">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                <h3 class="text-sm font-semibold text-dark-800"><?= count($users) ?> Users</h3>
            </div>
            <div class="table-responsive">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                        <th class="px-5 py-3" data-i18n="th.name">Name</th>
                        <th class="px-5 py-3" data-i18n="th.email">Email</th>
                        <th class="px-5 py-3" data-i18n="th.role">Role</th>
                        <th class="px-5 py-3" data-i18n="th.barangay">Barangay</th>
                        <th class="px-5 py-3" data-i18n="th.status">Status</th>
                        <th class="px-5 py-3" data-i18n="th.actions">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach ($users as $u): ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-2">
                                <div class="w-8 h-8 bg-gradient-to-br from-blue-400 to-blue-600 rounded-full flex items-center justify-center text-white text-xs font-semibold">
                                    <?= h(strtoupper(substr($u['name'], 0, 1))) ?>
                                </div>
                                <span class="font-medium"><?= h($u['name']) ?></span>
                            </div>
                        </td>
                        <td class="px-5 py-3 text-dark-500"><?= h($u['email']) ?></td>
                        <td class="px-5 py-3">
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium <?php
                                if ($u['role'] === 'super_admin') echo 'bg-purple-50 text-purple-700';
                                elseif ($u['role'] === 'barangay_admin') echo 'bg-indigo-50 text-indigo-700';
                                else echo 'bg-blue-50 text-blue-700';
                            ?>">
                                <?php
                                    if ($u['role'] === 'super_admin') echo 'Super Admin';
                                    elseif ($u['role'] === 'barangay_admin') echo 'Barangay Admin';
                                    else echo 'Clerk';
                                ?>
                            </span>
                        </td>
                        <td class="px-5 py-3 text-xs text-dark-400"><?= h($u['barangay_name'] ?? '—') ?></td>
                        <td class="px-5 py-3">
                            <?php
                                $status = $u['status'] ?? 'active';
                                if ($status === 'active') echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-green-50 text-green-700">Active</span>';
                                elseif ($status === 'rejected') echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-700">Rejected</span>';
                                else echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">' . h($status) . '</span>';
                            ?>
                        </td>
                        <td class="px-5 py-3">
                            <?php if ($u['id'] != $_SESSION['user_id'] && $u['email'] !== 'superadmin@gmail.com' && $u['role'] !== 'super_admin'): ?>
                            <div class="flex items-center gap-2">
                                <button onclick='editUser(<?= htmlspecialchars(json_encode($u), ENT_QUOTES) ?>)' class="p-1.5 text-dark-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                </button>
                                <a href="javascript:void(0)" onclick="confirmAction({title:'Delete User', message:'Are you sure you want to permanently delete this user?', confirmText:'Delete', style:'danger', onConfirm:function(){ document.getElementById('deleteUserId').value=<?= $u['id'] ?>; document.getElementById('deleteUserForm').submit(); }})" class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </a>
                            </div>
                            <?php else: ?>
                            <span class="text-xs text-dark-400"><?= $u['email'] === 'superadmin@gmail.com' || $u['role'] === 'super_admin' ? 'System Account' : 'Current user' ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </div>
    </div>
</div>

<!-- Edit User Modal -->
<div id="editUserModal" class="gov-modal-overlay hidden" onclick="if(event.target===this) closeEditUserModal()">
    <div class="gov-modal gov-modal-lg">
        <div class="gov-modal-header">
            <h3 class="gov-modal-title" data-i18n="users.edit_user">Edit User</h3>
            <button class="gov-modal-close" onclick="closeEditUserModal()">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="edit_id" id="editUserId">
            <div class="gov-modal-body" style="padding-bottom:8px">
                <div class="gov-form-group">
                    <label class="gov-form-label">Full Name *</label>
                    <input type="text" name="edit_name" id="editUserName" required class="gov-form-input">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Email *</label>
                    <input type="email" name="edit_email" id="editUserEmail" required class="gov-form-input">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">New Password <span style="color:#9ca3af;font-weight:400">(leave blank to keep current)</span></label>
                    <input type="password" name="edit_password" id="editUserPassword" minlength="6" class="gov-form-input" placeholder="Min. 6 characters">
                </div>
                <div class="gov-form-group">
                    <label class="gov-form-label">Role *</label>
                    <select name="edit_role" id="editUserRole" onchange="toggleEditBarangayField()" class="gov-form-input">
                        <option value="clerk">Clerk</option>
                        <option value="barangay_admin">Barangay Admin</option>
                    </select>
                </div>
                <div class="gov-form-group" id="editBarangayFieldWrapper">
                    <label class="gov-form-label">Barangay</label>
                    <select name="edit_barangay_id" id="editUserBarangay" class="gov-form-input">
                        <option value="">Select barangay</option>
                        <?php foreach ($barangays as $b): ?>
                        <option value="<?= $b['id'] ?>"><?= h($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="gov-modal-footer">
                <button type="button" onclick="closeEditUserModal()" class="gov-btn gov-btn-cancel">Cancel</button>
                <button type="submit" name="update_user" value="1" class="gov-btn gov-btn-primary">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="deleteUserForm" method="POST" class="hidden">
    <?= csrfField() ?>
    <input type="hidden" name="id" id="deleteUserId">
    <input type="hidden" name="delete_user" value="1">
</form>

<script>
function toggleBarangayField() {
    // Barangay field always shown for clerk and barangay_admin
    document.getElementById('barangayFieldWrapper').style.display = 'block';
}
toggleBarangayField();

function editUser(u) {
    document.getElementById('editUserId').value = u.id;
    document.getElementById('editUserName').value = u.name || '';
    document.getElementById('editUserEmail').value = u.email || '';
    document.getElementById('editUserPassword').value = '';
    document.getElementById('editUserRole').value = u.role || 'clerk';
    document.getElementById('editUserBarangay').value = u.barangay_id || '';
    toggleEditBarangayField();
    document.getElementById('editUserModal').classList.remove('hidden');
}

function closeEditUserModal() {
    document.getElementById('editUserModal').classList.add('hidden');
}

function toggleEditBarangayField() {
    document.getElementById('editBarangayFieldWrapper').style.display = 'block';
}
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
