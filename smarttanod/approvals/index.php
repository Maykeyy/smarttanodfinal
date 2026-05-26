<?php
/**
 * SmartTanod - Approval Requests Management
 * Accessible by Barangay Admin and Super Admin
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();
requireBarangayAdmin();

$pageTitle = 'Approval Requests';
$userRole = $_SESSION['role'] ?? 'clerk';
$userBarangayId = $_SESSION['barangay_id'] ?? 0;

// Handle approve/reject
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['review_request'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $requestId = intval($_POST['request_id'] ?? 0);
    $action = $_POST['review_action'] ?? '';

    if ($requestId && in_array($action, ['approve', 'reject'])) {
        // Fetch the request
        $stmt = $pdo->prepare("SELECT * FROM approval_requests WHERE id = ? AND status = 'pending'");
        $stmt->execute([$requestId]);
        $request = $stmt->fetch();

        if ($request) {
            // Barangay Admin can only review requests from their barangay
            if (!isSuperAdmin() && $request['barangay_id'] != $userBarangayId) {
                setFlash('error', 'Access denied. You can only review requests from your barangay.');
                redirect('approvals/index.php');
            }

            $data = json_decode($request['request_data'], true);

            if ($action === 'approve') {
                // Apply the change
                if ($request['entity_type'] === 'patrol_outcome') {
                    $patrolId = $request['entity_id'];

                    if ($request['action'] === 'create' || $request['action'] === 'update') {
                        // Check if outcome exists
                        $existCheck = $pdo->prepare("SELECT id FROM patrol_outcomes WHERE patrol_id = ?");
                        $existCheck->execute([$patrolId]);
                        if ($existCheck->fetch()) {
                            $pdo->prepare(
                                "UPDATE patrol_outcomes SET outcome = ?, description = ?, notes = ?, reported_by = ?, approval_status = 'approved', approved_by = ?, approved_at = NOW() WHERE patrol_id = ?"
                            )->execute([
                                $data['outcome'], $data['description'], $data['notes'] ?? '',
                                $data['reported_by'], $_SESSION['user_id'], $patrolId
                            ]);
                        } else {
                            $pdo->prepare(
                                "INSERT INTO patrol_outcomes (patrol_id, outcome, description, notes, reported_by, approval_status, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, 'approved', ?, NOW())"
                            )->execute([
                                $patrolId, $data['outcome'], $data['description'], $data['notes'] ?? '',
                                $data['reported_by'], $_SESSION['user_id']
                            ]);
                        }
                    } elseif ($request['action'] === 'delete') {
                        $pdo->prepare("DELETE FROM patrol_outcomes WHERE patrol_id = ?")->execute([$patrolId]);
                    }
                } elseif ($request['entity_type'] === 'password_reset') {
                    $userId = $request['entity_id'];
                    $userRole = $data['user_role'] ?? '';
                    
                    if ($userRole === 'clerk') {
                        // Clerk flow: nothing more to do but mark approved.
                        // The user will see the reset form directly on the forgot password page.
                    } else {
                        // Non-clerk flow: set must_change_password flag (existing behavior)
                        $pdo->prepare("UPDATE users SET must_change_password = 1 WHERE id = ?")->execute([$userId]);
                    }
                } elseif ($request['entity_type'] === 'evidence') {
                    // Delete evidence file from disk and DB record
                    $evidenceId = $request['entity_id'];
                    $evStmt = $pdo->prepare("SELECT file_path FROM evidence WHERE id = ?");
                    $evStmt->execute([$evidenceId]);
                    $evRecord = $evStmt->fetch();
                    if ($evRecord) {
                        $filePath = UPLOAD_DIR . $evRecord['file_path'];
                        if (file_exists($filePath)) @unlink($filePath);
                        $pdo->prepare("DELETE FROM evidence WHERE id = ?")->execute([$evidenceId]);
                    }
                } elseif ($request['entity_type'] === 'incident') {
                    // Delete incident and related evidence
                    $incidentId = $request['entity_id'];
                    // Delete evidence files from disk
                    $evStmt = $pdo->prepare("SELECT file_path FROM evidence WHERE incident_id = ?");
                    $evStmt->execute([$incidentId]);
                    while ($evFile = $evStmt->fetch()) {
                        $filePath = UPLOAD_DIR . $evFile['file_path'];
                        if (file_exists($filePath)) @unlink($filePath);
                    }
                    $pdo->prepare("DELETE FROM evidence WHERE incident_id = ?")->execute([$incidentId]);
                    $pdo->prepare("DELETE FROM incidents WHERE id = ?")->execute([$incidentId]);
                }

                // Mark request as approved
                $pdo->prepare("UPDATE approval_requests SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                    ->execute([$_SESSION['user_id'], $requestId]);

                if ($request['entity_type'] === 'password_reset' && ($data['user_role'] ?? '') === 'clerk') {
                    setFlash('success', 'Password reset approved. Instruct the user to return to the forgot password page to set their new password.');
                } else {
                    setFlash('success', 'Request approved successfully.');
                }
            } else {
                // Reject - restore state based on entity type
                if ($request['entity_type'] === 'patrol_outcome') {
                    $patrolId = $request['entity_id'];
                    if ($request['action'] === 'create') {
                        // Remove pending outcome
                        $pdo->prepare("DELETE FROM patrol_outcomes WHERE patrol_id = ? AND approval_status = 'pending'")->execute([$patrolId]);
                    } elseif ($request['action'] === 'update' || $request['action'] === 'delete') {
                        // Restore to approved status
                        $pdo->prepare("UPDATE patrol_outcomes SET approval_status = 'approved' WHERE patrol_id = ?")->execute([$patrolId]);
                    }
                } elseif ($request['entity_type'] === 'incident') {
                    // Reset deletion_requested flag
                    $incidentId = $request['entity_id'];
                    $pdo->prepare("UPDATE incidents SET deletion_requested = 0 WHERE id = ?")->execute([$incidentId]);
                }
                // Evidence reject: no side effects needed (evidence record is still intact)

                $pdo->prepare("UPDATE approval_requests SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                    ->execute([$_SESSION['user_id'], $requestId]);
                setFlash('success', 'Request rejected.');
            }
        } else {
            setFlash('error', 'Request not found or already reviewed.');
        }
    }
    redirect('approvals/index.php');
}

// Fetch approval requests
$statusFilter = $_GET['status'] ?? 'pending';
if (!in_array($statusFilter, ['pending', 'approved', 'rejected', 'all'])) $statusFilter = 'pending';
$search = trim($_GET['search'] ?? '');

$sql = "SELECT ar.*, u.name as requester_name, u.email as requester_email, b.name as barangay_name,
               ru.name as reviewer_name
        FROM approval_requests ar
        LEFT JOIN users u ON ar.requested_by = u.id
        LEFT JOIN users ru ON ar.reviewed_by = ru.id
        LEFT JOIN barangays b ON ar.barangay_id = b.id";

$params = [];
$conditions = [];

if ($statusFilter !== 'all') {
    $conditions[] = "ar.status = ?";
    $params[] = $statusFilter;
}

// Barangay Admin: scope to their barangay only
if (!isSuperAdmin()) {
    $conditions[] = "ar.barangay_id = ?";
    $params[] = $userBarangayId;
}

// Search filter
if ($search) {
    $searchTerm = "%{$search}%";
    $conditions[] = "(u.name LIKE ? OR ar.entity_type LIKE ? OR ar.action LIKE ? OR b.name LIKE ? OR ar.request_data LIKE ?)";
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
    $params[] = $searchTerm;
}

if (!empty($conditions)) {
    $sql .= " WHERE " . implode(" AND ", $conditions);
}
$sql .= " ORDER BY ar.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$requests = $stmt->fetchAll();

// Count pending for tab badge
$pendingCountSql = "SELECT COUNT(*) FROM approval_requests WHERE status = 'pending'";
$pendingParams = [];
if (!isSuperAdmin()) {
    $pendingCountSql .= " AND barangay_id = ?";
    $pendingParams[] = $userBarangayId;
}
$pcStmt = $pdo->prepare($pendingCountSql);
$pcStmt->execute($pendingParams);
$pendingTotal = (int)$pcStmt->fetchColumn();

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<div class="space-y-6">
    <!-- Status Filter Tabs -->
    <div class="flex items-center gap-1 bg-gray-100 rounded-lg p-1 w-fit">
        <a href="?status=pending" class="px-4 py-2 rounded-md text-sm font-medium transition-all <?= $statusFilter === 'pending' ? 'bg-white shadow text-dark-800' : 'text-dark-500 hover:text-dark-700' ?>">
            <span data-i18n="approvals.pending">Pending</span>
            <?php if ($pendingTotal > 0): ?>
            <span class="ml-1 inline-flex items-center justify-center w-5 h-5 text-[10px] font-bold text-white bg-red-500 rounded-full"><?= $pendingTotal ?></span>
            <?php endif; ?>
        </a>
        <a href="?status=approved" class="px-4 py-2 rounded-md text-sm font-medium transition-all <?= $statusFilter === 'approved' ? 'bg-white shadow text-dark-800' : 'text-dark-500 hover:text-dark-700' ?>"><span data-i18n="approvals.approved">Approved</span></a>
        <a href="?status=rejected" class="px-4 py-2 rounded-md text-sm font-medium transition-all <?= $statusFilter === 'rejected' ? 'bg-white shadow text-dark-800' : 'text-dark-500 hover:text-dark-700' ?>"><span data-i18n="approvals.rejected">Rejected</span></a>
        <a href="?status=all" class="px-4 py-2 rounded-md text-sm font-medium transition-all <?= $statusFilter === 'all' ? 'bg-white shadow text-dark-800' : 'text-dark-500 hover:text-dark-700' ?>">All</a>
    </div>

    <!-- Search Bar -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-4">
        <form method="GET" class="flex items-center gap-3">
            <input type="hidden" name="status" value="<?= h($statusFilter) ?>">
            <div class="flex-1">
                <input type="text" name="search" placeholder="Search by requester, type, action, barangay..." value="<?= h($search) ?>"
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none transition-all">
            </div>
            <button type="submit" class="px-4 py-2.5 bg-dark-800 text-white rounded-lg text-sm font-medium hover:bg-dark-900 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
            </button>
            <?php if ($search): ?>
            <a href="?status=<?= h($statusFilter) ?>" class="px-4 py-2.5 border border-gray-300 text-dark-600 rounded-lg text-sm hover:bg-gray-50 transition-colors">Clear</a>
            <?php endif; ?>
        </form>
    </div>

    <!-- Requests Table -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
        <div class="px-5 py-4 border-b border-gray-100">
            <h3 class="text-sm font-semibold text-dark-800"><?= count($requests) ?> Request<?= count($requests) !== 1 ? 's' : '' ?><?= $search ? ' matching "' . h($search) . '"' : '' ?></h3>
        </div>

        <?php if (empty($requests)): ?>
        <div class="p-8 text-center text-sm text-gray-400">No <?= $statusFilter !== 'all' ? $statusFilter : '' ?> approval requests found.</div>
        <?php else: ?>
        <div class="divide-y divide-gray-50">
            <?php foreach ($requests as $r):
                $data = json_decode($r['request_data'], true) ?: [];
                $actionLabel = ucfirst($r['action']);
                $actionColor = $r['action'] === 'delete' ? 'bg-red-100 text-red-700' : ($r['action'] === 'update' ? 'bg-blue-100 text-blue-700' : 'bg-green-100 text-green-700');
                $statusColor = $r['status'] === 'pending' ? 'bg-amber-100 text-amber-700' : ($r['status'] === 'approved' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700');
            ?>
            <div class="p-5 hover:bg-gray-50 transition-colors">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2 mb-2">
                            <span class="px-2 py-0.5 rounded-full text-xs font-semibold <?= $actionColor ?>"><?= $actionLabel ?></span>
                            <span class="px-2 py-0.5 rounded-full text-xs font-semibold <?= $statusColor ?>"><?= ucfirst($r['status']) ?></span>
                            <span class="text-xs text-gray-400"><?= h(ucfirst(str_replace('_', ' ', $r['entity_type']))) ?></span>
                        </div>

                        <div class="text-sm text-dark-700 mb-1">
                            Requested by <strong><?= h($r['requester_name'] ?? 'Unknown') ?></strong>
                            <?php if ($r['barangay_name']): ?>
                            <span class="text-xs text-blue-500">(<?= h($r['barangay_name']) ?>)</span>
                            <?php endif; ?>
                        </div>

                        <!-- Request details -->
                        <?php if (!empty($data)): ?>
                        <div class="bg-gray-50 rounded-lg p-3 mt-2 space-y-1">
                            <?php if ($r['entity_type'] === 'password_reset'): ?>
                            <div class="flex items-center gap-2 text-xs">
                                <span class="font-medium text-gray-500">Type:</span>
                                <span class="px-2 py-0.5 rounded-full bg-blue-100 text-blue-700 text-xs font-medium">🔑 Password Reset</span>
                            </div>
                            <?php if (isset($data['user_email'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Email:</span>
                                <span class="text-dark-600"><?= h($data['user_email']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['reason'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Reason:</span>
                                <span class="text-dark-600"><?= h($data['reason']) ?></span>
                            </div>
                            <?php endif; ?>

                            <?php elseif ($r['entity_type'] === 'evidence'): ?>
                            <div class="flex items-center gap-2 text-xs">
                                <span class="font-medium text-gray-500">Type:</span>
                                <span class="px-2 py-0.5 rounded-full bg-purple-100 text-purple-700 text-xs font-medium">📎 Evidence Deletion</span>
                            </div>
                            <?php if (isset($data['incident_id'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Incident:</span>
                                <span class="text-dark-600 font-mono"><?= h($data['incident_id']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['file_type'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">File Type:</span>
                                <span class="text-dark-600"><?= h($data['file_type']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['file_path'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">File:</span>
                                <span class="text-dark-600"><?= h(basename($data['file_path'])) ?></span>
                            </div>
                            <?php endif; ?>

                            <?php elseif ($r['entity_type'] === 'incident'): ?>
                            <div class="flex items-center gap-2 text-xs">
                                <span class="font-medium text-gray-500">Type:</span>
                                <span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-xs font-medium">🚨 Incident Deletion</span>
                            </div>
                            <?php if (isset($data['incident_id'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Incident ID:</span>
                                <span class="text-dark-600 font-mono"><?= h($data['incident_id']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['category'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Category:</span>
                                <span class="text-dark-600"><?= h($data['category']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['description']) && $data['description']): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Description:</span>
                                <span class="text-dark-600"><?= h($data['description']) ?></span>
                            </div>
                            <?php endif; ?>

                            <?php else: ?>
                            <?php if (isset($data['outcome'])): ?>
                            <div class="flex items-center gap-2 text-xs">
                                <span class="font-medium text-gray-500">Outcome:</span>
                                <?php
                                    $outcomeBadge = '';
                                    switch ($data['outcome'] ?? '') {
                                        case 'clear': $outcomeBadge = '<span class="px-2 py-0.5 rounded-full bg-green-100 text-green-700 text-xs font-medium">Clear</span>'; break;
                                        case 'near_miss': $outcomeBadge = '<span class="px-2 py-0.5 rounded-full bg-yellow-100 text-yellow-700 text-xs font-medium">Near-Miss</span>'; break;
                                        case 'incident': $outcomeBadge = '<span class="px-2 py-0.5 rounded-full bg-red-100 text-red-700 text-xs font-medium">Incident</span>'; break;
                                    }
                                    echo $outcomeBadge;
                                ?>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['description'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Description:</span>
                                <span class="text-dark-600"><?= h($data['description']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($data['notes'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Notes:</span>
                                <span class="text-dark-600"><?= h($data['notes']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (isset($data['original_outcome'])): ?>
                            <div class="text-xs">
                                <span class="font-medium text-gray-500">Original Outcome:</span>
                                <span class="text-dark-600"><?= h($data['original_outcome']) ?></span>
                            </div>
                            <?php endif; ?>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>

                        <div class="text-xs text-gray-400 mt-2">
                            <?= formatDateTime($r['created_at']) ?>
                            <?php if ($r['reviewer_name']): ?>
                            · Reviewed by <?= h($r['reviewer_name']) ?> on <?= formatDateTime($r['reviewed_at']) ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <?php if ($r['status'] === 'pending'): ?>
                    <div class="flex items-center gap-2 flex-shrink-0">
                        <form method="POST" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="request_id" value="<?= $r['id'] ?>">
                            <input type="hidden" name="review_action" value="approve">
                            <button type="submit" name="review_request" value="1" onclick="event.preventDefault(); confirmAction({title:'Approve Request', message:'Are you sure you want to approve this request?', confirmText:'Approve', style:'success', submitName:'review_request', form:this.closest('form')})"
                                class="inline-flex items-center gap-1.5 px-3 py-2 bg-green-600 text-white rounded-lg text-xs font-medium hover:bg-green-700 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                                <span data-i18n="btn.approve">Approve</span>
                            </button>
                        </form>
                        <form method="POST" class="inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="request_id" value="<?= $r['id'] ?>">
                            <input type="hidden" name="review_action" value="reject">
                            <button type="submit" name="review_request" value="1" onclick="event.preventDefault(); confirmAction({title:'Reject Request', message:'Are you sure you want to reject this request?', confirmText:'Reject', style:'danger', submitName:'review_request', form:this.closest('form')})"
                                class="inline-flex items-center gap-1.5 px-3 py-2 bg-red-600 text-white rounded-lg text-xs font-medium hover:bg-red-700 transition-colors">
                                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                                <span data-i18n="btn.reject">Reject</span>
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>
