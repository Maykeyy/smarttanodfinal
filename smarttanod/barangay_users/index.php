<?php
/**
 * SmartTanod - Barangay Admin User Management
 * Scoped to same barangay only. Can manage Clerk accounts and edit own account.
 * Enforces: max 2 Clerks per barangay.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();
requireBarangayAdmin();

$pageTitle = 'Users Management';
$myBarangayId = $_SESSION['barangay_id'] ?? 0;
$myUserId     = $_SESSION['user_id'] ?? 0;

// Fetch barangay name
$brgyStmt = $pdo->prepare("SELECT name FROM barangays WHERE id = ?");
$brgyStmt->execute([$myBarangayId]);
$brgyName = $brgyStmt->fetchColumn() ?: 'My Barangay';

$formErrors = [];

// ──────────────────────────────────────────────
// Handle Create Clerk
// ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $newName     = trim($_POST['new_name'] ?? '');
    $newEmail    = trim($_POST['new_email'] ?? '');
    $newPassword = $_POST['new_password'] ?? '';

    if (empty($newName)) $formErrors[] = 'Name is required.';
    if (empty($newEmail) || !filter_var($newEmail, FILTER_VALIDATE_EMAIL)) $formErrors[] = 'Valid email is required.';
    if (strlen($newPassword) < 6) $formErrors[] = 'Password must be at least 6 characters.';

    if (empty($formErrors)) {
        // Check email uniqueness
        $check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $check->execute([$newEmail]);
        if ($check->fetch()) {
            $formErrors[] = 'Email already registered.';
        } else {
            // Enforce max 2 clerks per barangay
            $countStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE barangay_id = ? AND role = 'clerk' AND status = 'active'");
            $countStmt->execute([$myBarangayId]);
            if ((int)$countStmt->fetchColumn() >= 2) {
                $formErrors[] = 'This barangay already has the maximum number of Clerks (2). Remove an existing clerk first.';
            }
        }
    }

    if (empty($formErrors)) {
        $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, barangay_id, status) VALUES (?, ?, ?, 'clerk', ?, 'active')");
        $stmt->execute([$newName, $newEmail, $hashed, $myBarangayId]);
        setFlash('success', "Clerk '{$newName}' created successfully.");
        redirect('barangay_users/index.php');
    }
}

// ──────────────────────────────────────────────
// Handle Update User
// ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $uid       = intval($_POST['edit_id'] ?? 0);
    $uName     = trim($_POST['edit_name'] ?? '');
    $uEmail    = trim($_POST['edit_email'] ?? '');
    $uPassword = $_POST['edit_password'] ?? '';

    $editErrors = [];
    if (!$uid) $editErrors[] = 'Invalid user.';
    if (empty($uName)) $editErrors[] = 'Name is required.';
    if (empty($uEmail) || !filter_var($uEmail, FILTER_VALIDATE_EMAIL)) $editErrors[] = 'Valid email is required.';
    if (!empty($uPassword) && strlen($uPassword) < 6) $editErrors[] = 'Password must be at least 6 characters.';

    // Security: only allow editing users in same barangay (or self)
    $targetStmt = $pdo->prepare("SELECT id, role, barangay_id, email FROM users WHERE id = ?");
    $targetStmt->execute([$uid]);
    $targetUser = $targetStmt->fetch();

    if (!$targetUser) {
        $editErrors[] = 'User not found.';
    } elseif ($targetUser['role'] === 'super_admin') {
        $editErrors[] = 'Cannot edit Super Admin accounts.';
    } elseif ($targetUser['barangay_id'] != $myBarangayId) {
        $editErrors[] = 'Access denied. User is not in your barangay.';
    } elseif ($targetUser['role'] === 'barangay_admin' && $uid != $myUserId) {
        $editErrors[] = 'Cannot edit other Barangay Admin accounts.';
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
        if (!empty($uPassword)) {
            $hashed = password_hash($uPassword, PASSWORD_DEFAULT);
            $stmt = $pdo->prepare("UPDATE users SET name=?, email=?, password=? WHERE id=?");
            $stmt->execute([$uName, $uEmail, $hashed, $uid]);
        } else {
            $stmt = $pdo->prepare("UPDATE users SET name=?, email=? WHERE id=?");
            $stmt->execute([$uName, $uEmail, $uid]);
        }

        // Update session if editing own account
        if ($uid == $myUserId) {
            $_SESSION['name'] = $uName;
            $_SESSION['email'] = $uEmail;
        }

        setFlash('success', "User '{$uName}' updated successfully.");
    } else {
        setFlash('error', implode(' ', $editErrors));
    }
    redirect('barangay_users/index.php');
}

// ──────────────────────────────────────────────
// Handle Delete User (Clerk only)
// ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_user'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $id = intval($_POST['id'] ?? 0);
    if ($id) {
        $targetStmt = $pdo->prepare("SELECT id, role, barangay_id FROM users WHERE id = ?");
        $targetStmt->execute([$id]);
        $targetUser = $targetStmt->fetch();

        if (!$targetUser) {
            setFlash('error', 'User not found.');
        } elseif ($id == $myUserId) {
            setFlash('error', 'Cannot delete your own account.');
        } elseif ($targetUser['role'] !== 'clerk') {
            setFlash('error', 'Can only delete Clerk accounts.');
        } elseif ($targetUser['barangay_id'] != $myBarangayId) {
            setFlash('error', 'Access denied. User is not in your barangay.');
        } else {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            setFlash('success', 'Clerk account removed.');
        }
    }
    redirect('barangay_users/index.php');
}

// ──────────────────────────────────────────────
// Fetch users in same barangay (exclude super_admin)
// ──────────────────────────────────────────────
$usersStmt = $pdo->prepare(
    "SELECT u.*, b.name as barangay_name 
     FROM users u 
     LEFT JOIN barangays b ON u.barangay_id = b.id 
     WHERE u.barangay_id = ? AND u.role != 'super_admin'
     ORDER BY FIELD(u.role, 'barangay_admin', 'clerk'), u.created_at DESC"
);
$usersStmt->execute([$myBarangayId]);
$users = $usersStmt->fetchAll();

// Count active clerks
$clerkCount = 0;
foreach ($users as $u) {
    if ($u['role'] === 'clerk' && ($u['status'] ?? 'active') === 'active') $clerkCount++;
}

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Create Clerk Form -->
    <div class="lg:col-span-1">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-5">
            <div class="flex items-center justify-between mb-1">
                <h3 class="text-sm font-semibold text-dark-800">Create New Clerk</h3>
                <span class="text-xs px-2 py-0.5 rounded-full bg-blue-50 text-blue-600 font-medium"><?= $clerkCount ?>/2 Clerks</span>
            </div>
            <p class="text-xs text-gray-400 mb-4">Add a Clerk account for <strong><?= h($brgyName) ?></strong>.</p>

            <?php if (!empty($formErrors)): ?>
            <div class="mb-4 px-3 py-2.5 bg-red-50 border border-red-200 rounded-lg text-xs text-red-700">
                <ul class="list-disc list-inside space-y-0.5">
                    <?php foreach ($formErrors as $e): ?><li><?= h($e) ?></li><?php endforeach; ?>
                </ul>
            </div>
            <?php endif; ?>

            <?php if ($clerkCount >= 2): ?>
            <div class="px-3 py-2.5 bg-amber-50 border border-amber-200 rounded-lg text-xs text-amber-700">
                <div class="flex items-start gap-2">
                    <svg class="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
                    <span>Maximum Clerks reached. Remove an existing clerk to add a new one.</span>
                </div>
            </div>
            <?php else: ?>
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
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="clerk@gmail.com">
                </div>
                <div>
                    <label class="block text-xs font-medium text-gray-600 mb-1">Password *</label>
                    <input type="password" name="new_password" required minlength="6"
                        class="w-full px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none" placeholder="Min. 6 characters">
                </div>
                <div class="flex items-center gap-2 px-3 py-2 bg-gray-50 rounded-lg">
                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <span class="text-xs text-gray-500">Role: <strong>Clerk</strong> · Barangay: <strong><?= h($brgyName) ?></strong></span>
                </div>
                <button type="submit" name="create_user" value="1"
                    class="w-full px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                    Create Clerk
                </button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <!-- Users List -->
    <div class="lg:col-span-2">
        <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex items-center justify-between">
                <h3 class="text-sm font-semibold text-dark-800"><?= count($users) ?> User<?= count($users) !== 1 ? 's' : '' ?> in <?= h($brgyName) ?></h3>
            </div>

            <?php if (empty($users)): ?>
            <div class="p-8 text-center text-sm text-gray-400">No users found in this barangay.</div>
            <?php else: ?>
            <div class="table-responsive">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-xs text-dark-400 uppercase tracking-wider bg-gray-50">
                        <th class="px-5 py-3">Name</th>
                        <th class="px-5 py-3">Email</th>
                        <th class="px-5 py-3">Role</th>
                        <th class="px-5 py-3">Status</th>
                        <th class="px-5 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-50">
                    <?php foreach ($users as $u): ?>
                    <tr class="hover:bg-gray-50">
                        <td class="px-5 py-3">
                            <div class="flex items-center gap-2">
                                <div class="w-8 h-8 bg-gradient-to-br <?= $u['role'] === 'barangay_admin' ? 'from-indigo-400 to-indigo-600' : 'from-blue-400 to-blue-600' ?> rounded-full flex items-center justify-center text-white text-xs font-semibold">
                                    <?= h(strtoupper(substr($u['name'], 0, 1))) ?>
                                </div>
                                <div>
                                    <span class="font-medium"><?= h($u['name']) ?></span>
                                    <?php if ($u['id'] == $myUserId): ?>
                                    <span class="text-xs text-blue-500 ml-1">(You)</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td class="px-5 py-3 text-dark-500"><?= h($u['email']) ?></td>
                        <td class="px-5 py-3">
                            <span class="px-2 py-0.5 rounded-full text-xs font-medium <?php
                                echo $u['role'] === 'barangay_admin' ? 'bg-indigo-50 text-indigo-700' : 'bg-blue-50 text-blue-700';
                            ?>">
                                <?= $u['role'] === 'barangay_admin' ? 'Barangay Admin' : 'Clerk' ?>
                            </span>
                        </td>
                        <td class="px-5 py-3">
                            <?php
                                $status = $u['status'] ?? 'active';
                                if ($status === 'active') echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-green-50 text-green-700">Active</span>';
                                elseif ($status === 'rejected') echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-red-50 text-red-700">Rejected</span>';
                                else echo '<span class="px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600">' . h($status) . '</span>';
                            ?>
                        </td>
                        <td class="px-5 py-3">
                            <?php
                            // Can edit: own account OR clerk accounts in same barangay
                            $canEdit = ($u['id'] == $myUserId) || ($u['role'] === 'clerk');
                            $canDelete = ($u['role'] === 'clerk' && $u['id'] != $myUserId);
                            ?>
                            <?php if ($canEdit || $canDelete): ?>
                            <div class="flex items-center gap-2">
                                <?php if ($canEdit): ?>
                                <button onclick='editUser(<?= htmlspecialchars(json_encode($u), ENT_QUOTES) ?>)' class="p-1.5 text-dark-400 hover:text-blue-600 hover:bg-blue-50 rounded-lg transition-colors" title="Edit">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"></path></svg>
                                </button>
                                <?php endif; ?>
                                <?php if ($canDelete): ?>
                                <a href="javascript:void(0)" onclick="confirmAction({title:'Delete User', message:'Are you sure you want to permanently delete this clerk account?', confirmText:'Delete', style:'danger', onConfirm:function(){ document.getElementById('deleteUserId').value=<?= $u['id'] ?>; document.getElementById('deleteUserForm').submit(); }})" class="p-1.5 text-dark-400 hover:text-red-600 hover:bg-red-50 rounded-lg transition-colors" title="Delete">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"></path></svg>
                                </a>
                                <?php endif; ?>
                            </div>
                            <?php else: ?>
                            <span class="text-xs text-dark-400">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Edit User Modal -->
<div id="editUserModal" class="gov-modal-overlay hidden" onclick="if(event.target===this) closeEditUserModal()">
    <div class="gov-modal gov-modal-lg">
        <div class="gov-modal-header">
            <h3 class="gov-modal-title">Edit User</h3>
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
                <div id="editRoleBadge" class="gov-form-group">
                    <label class="gov-form-label">Role</label>
                    <div class="px-3 py-2 bg-gray-50 rounded-lg text-sm text-gray-600" id="editRoleDisplay">Clerk</div>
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
function editUser(u) {
    document.getElementById('editUserId').value = u.id;
    document.getElementById('editUserName').value = u.name || '';
    document.getElementById('editUserEmail').value = u.email || '';
    document.getElementById('editUserPassword').value = '';
    document.getElementById('editRoleDisplay').textContent = u.role === 'barangay_admin' ? 'Barangay Admin' : 'Clerk';
    document.getElementById('editUserModal').classList.remove('hidden');
}

function closeEditUserModal() {
    document.getElementById('editUserModal').classList.add('hidden');
}
</script>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
