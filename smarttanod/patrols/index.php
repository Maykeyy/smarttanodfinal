<?php
/**
 * SmartTanod - Patrols Management (Calendar + Schedule Generator + Outcomes + CRUD)
 * Features: Finalize/lock past schedules, per-day CRUD, 12-hour time format
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';
requireLogin();
$isAdmin = isAdmin();

$pageTitle = 'Patrol Schedule';
$month = intval($_GET['month'] ?? date('n'));
$year = intval($_GET['year'] ?? date('Y'));

// Determine active barangay: Super Admin can choose, Barangay Admin and Clerk use session
$barangayId = $_SESSION['barangay_id'] ?? 0;
$allBarangays = [];
if (isSuperAdmin()) {
    $candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
    $allBarangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();
    if (isset($_GET['barangay_id']) && intval($_GET['barangay_id']) > 0) {
        $barangayId = intval($_GET['barangay_id']);
    }
}

// Scope zones and tanods by barangay
if ($barangayId) {
    $zStmt = $pdo->prepare("SELECT z.*, COALESCE(z.risk_override, z.risk_level) as effective_risk FROM zones z WHERE z.barangay_id = ? ORDER BY z.name");
    $zStmt->execute([$barangayId]);
    $zones = $zStmt->fetchAll();

    $tStmt = $pdo->prepare("SELECT * FROM tanods WHERE status = 'Active' AND barangay_id = ? ORDER BY name");
    $tStmt->execute([$barangayId]);
    $tanods = $tStmt->fetchAll();
} else {
    $zones = [];
    $tanods = [];
}

// Build redirect URL helper (preserves barangay_id for Super Admin)
$brgyParam = (isSuperAdmin() && $barangayId) ? "&barangay_id={$barangayId}" : '';

// Helper: format time to 12-hour
function formatTime12h($time)
{
    if (!$time)
        return '?';
    return date('g:i A', strtotime($time));
}

// Handle manual patrol creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['create_patrol'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $zone_id = intval($_POST['zone_id'] ?? 0);
    $tanod_id = intval($_POST['tanod_id'] ?? 0);
    $date = $_POST['date'] ?? '';
    $start_time = $_POST['start_time'] ?? '';
    $end_time = $_POST['end_time'] ?? '';

    if ($zone_id && $tanod_id && $date && $start_time && $end_time) {
        $stmt = $pdo->prepare("INSERT INTO patrols (zone_id, tanod_id, date, start_time, end_time, auto_generated) VALUES (?, ?, ?, ?, ?, 0)");
        $stmt->execute([$zone_id, $tanod_id, $date, $start_time, $end_time]);
        setFlash('success', 'Patrol scheduled successfully.');
    } else {
        setFlash('error', 'Please fill in all fields.');
    }
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle edit patrol (update tanod assignment)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_patrol'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $patrolId = intval($_POST['patrol_id'] ?? 0);
    $newTanodId = intval($_POST['tanod_id'] ?? 0);

    if ($patrolId && $newTanodId) {
        // Only allow editing non-finalized, future patrols
        $check = $pdo->prepare("SELECT id, finalized, date FROM patrols WHERE id = ?");
        $check->execute([$patrolId]);
        $patrol = $check->fetch();

        $todayCheck = date('Y-m-d');
        if ($patrol && !$patrol['finalized'] && $patrol['date'] >= $todayCheck) {
            $pdo->prepare("UPDATE patrols SET tanod_id = ? WHERE id = ? AND finalized = 0")
                ->execute([$newTanodId, $patrolId]);
            setFlash('success', 'Tanod assignment updated.');
        } else {
            setFlash('error', 'Cannot edit a finalized or past patrol.');
        }
    }
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle delete patrol
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_patrol'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $patrolId = intval($_POST['patrol_id'] ?? 0);

    if ($patrolId) {
        // Only delete non-finalized, future patrols
        $todayCheck = date('Y-m-d');
        $pdo->prepare("DELETE FROM patrols WHERE id = ? AND finalized = 0 AND date >= ?")->execute([$patrolId, $todayCheck]);
        setFlash('success', 'Patrol entry removed.');
    }
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle finalize schedule (lock patrols for the month)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['finalize_schedule'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthEnd = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

    if (!empty($zones)) {
        $zoneIds = array_column($zones, 'id');
        $zoneIdPlaceholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $pdo->prepare(
            "UPDATE patrols SET finalized = 1
             WHERE date BETWEEN ? AND ?
             AND finalized = 0
             AND zone_id IN ($zoneIdPlaceholders)"
        )->execute(array_merge([$monthStart, $monthEnd], $zoneIds));
    }
    setFlash('success', 'Schedules for this month have been finalized and locked.');
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle unfinalize schedule (unlock finalized patrols for editing)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['unfinalize_schedule'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $monthStart = sprintf('%04d-%02d-01', $year, $month);
    $monthEnd = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

    if (!empty($zones)) {
        $zoneIds = array_column($zones, 'id');
        $zoneIdPlaceholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $pdo->prepare(
            "UPDATE patrols SET finalized = 0
             WHERE date BETWEEN ? AND ?
             AND finalized = 1
             AND zone_id IN ($zoneIdPlaceholders)"
        )->execute(array_merge([$monthStart, $monthEnd], $zoneIds));
    }
    setFlash('success', 'Schedules have been unfinalized. You can now edit them.');
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}



// Handle reset schedule (deletes future un-finalized auto-generated patrols — scoped by barangay zones)
// Preserves today's schedule; only resets from tomorrow onward through end of month
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reset_schedule'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $resetStart = date('Y-m-d', strtotime('+1 day')); // tomorrow — preserves today's schedule
    $resetEnd = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
    // Delete future un-finalized patrols (both auto-generated AND manual) within selected barangay zones
    if (!empty($zones)) {
        $resetZoneIds = array_column($zones, 'id');
        $resetZonePlaceholders = implode(',', array_fill(0, count($resetZoneIds), '?'));
        $pdo->prepare(
            "DELETE FROM patrols WHERE finalized = 0 AND date >= ? AND date <= ? AND (status IS NULL OR status != 'Done') AND zone_id IN ($resetZonePlaceholders)"
        )->execute(array_merge([$resetStart, $resetEnd], $resetZoneIds));
    }
    setFlash('success', 'All schedules (auto-generated and manual) from tomorrow onward have been reset. Today\'s schedule, finalized, and Done patrols were preserved.');
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle patrol outcome recording (Create / Update)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['record_outcome'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $patrolId = intval($_POST['patrol_id'] ?? 0);
    $outcome = $_POST['outcome'] ?? 'clear';
    $notes = ''; // Notes field removed
    $description = trim($_POST['outcome_description'] ?? '');
    $isClerkRole = ($_SESSION['role'] ?? '') === 'clerk';

    if ($patrolId && in_array($outcome, ['incident', 'near_miss', 'clear'])) {
        // Block outcome recording for future patrol dates
        $dateCheck = $pdo->prepare("SELECT date FROM patrols WHERE id = ?");
        $dateCheck->execute([$patrolId]);
        $patrolRow = $dateCheck->fetch();
        if ($patrolRow && $patrolRow['date'] > date('Y-m-d')) {
            setFlash('error', 'Cannot record outcomes for future patrol dates. The patrol must have already occurred.');
            redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
        }

        // Check if outcome already exists
        $stmt = $pdo->prepare("SELECT id FROM patrol_outcomes WHERE patrol_id = ?");
        $stmt->execute([$patrolId]);
        $existingOutcome = $stmt->fetch();

        if ($isClerkRole) {
            // Clerk: create approval request
            $action = $existingOutcome ? 'update' : 'create';
            $requestData = json_encode([
                'patrol_id' => $patrolId,
                'outcome' => $outcome,
                'description' => $description,
                'notes' => $notes,
                'reported_by' => $_SESSION['user_id'] ?? null
            ]);
            $pdo->prepare(
                "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('patrol_outcome', ?, ?, ?, ?, 'pending', ?)"
            )->execute([$patrolId, $action, $_SESSION['user_id'] ?? 0, $requestData, $barangayId]);

            if ($existingOutcome) {
                // Mark existing outcome as pending update
                $pdo->prepare("UPDATE patrol_outcomes SET approval_status = 'pending' WHERE patrol_id = ?")->execute([$patrolId]);
            } else {
                // Create outcome with pending status
                $pdo->prepare(
                    "INSERT INTO patrol_outcomes (patrol_id, outcome, description, notes, reported_by, approval_status) VALUES (?, ?, ?, ?, ?, 'pending')"
                )->execute([$patrolId, $outcome, $description, $notes, $_SESSION['user_id'] ?? null]);
            }
            setFlash('success', 'Patrol outcome submitted for approval.');
        } else {
            // Admin-level: apply immediately
            if ($existingOutcome) {
                $pdo->prepare("UPDATE patrol_outcomes SET outcome = ?, description = ?, notes = ?, reported_by = ?, approval_status = 'approved', approved_by = ?, approved_at = NOW() WHERE patrol_id = ?")
                    ->execute([$outcome, $description, $notes, $_SESSION['user_id'] ?? null, $_SESSION['user_id'] ?? null, $patrolId]);
            } else {
                $pdo->prepare(
                    "INSERT INTO patrol_outcomes (patrol_id, outcome, description, notes, reported_by, approval_status, approved_by, approved_at) VALUES (?, ?, ?, ?, ?, 'approved', ?, NOW())"
                )->execute([$patrolId, $outcome, $description, $notes, $_SESSION['user_id'] ?? null, $_SESSION['user_id'] ?? null]);
            }
            setFlash('success', 'Patrol outcome recorded.');
        }
    } else {
        setFlash('error', 'Please select an outcome type.');
    }
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Handle delete outcome
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_outcome'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $patrolId = intval($_POST['patrol_id'] ?? 0);
    $isClerk = ($_SESSION['role'] ?? '') === 'clerk';

    if ($patrolId) {
        if ($isClerk) {
            // Clerk: create delete approval request
            $stmt = $pdo->prepare("SELECT * FROM patrol_outcomes WHERE patrol_id = ?");
            $stmt->execute([$patrolId]);
            $existing = $stmt->fetch();
            if ($existing) {
                $requestData = json_encode([
                    'patrol_id' => $patrolId,
                    'original_outcome' => $existing['outcome'],
                    'original_description' => $existing['description']
                ]);
                $pdo->prepare(
                    "INSERT INTO approval_requests (entity_type, entity_id, action, requested_by, request_data, status, barangay_id) VALUES ('patrol_outcome', ?, 'delete', ?, ?, 'pending', ?)"
                )->execute([$patrolId, $_SESSION['user_id'] ?? 0, $requestData, $barangayId]);
                $pdo->prepare("UPDATE patrol_outcomes SET approval_status = 'pending_delete' WHERE patrol_id = ?")->execute([$patrolId]);
                setFlash('success', 'Delete request submitted for approval.');
            }
        } else {
            // Admin-level: delete immediately
            $pdo->prepare("DELETE FROM patrol_outcomes WHERE patrol_id = ?")->execute([$patrolId]);
            setFlash('success', 'Patrol outcome deleted.');
        }
    }
    redirect("patrols/index.php?month={$month}&year={$year}{$brgyParam}");
}

// Get patrols for calendar display — scoped by barangay zones
$calStart = sprintf('%04d-%02d-01', $year, $month);
$calEnd = date('Y-m-t', strtotime($calStart));

$zoneIds = array_column($zones, 'id');
if (!empty($zoneIds)) {
    $zoneIdPlaceholders = implode(',', array_fill(0, count($zoneIds), '?'));
    $stmt = $pdo->prepare(
        "SELECT p.*, z.name as zone_name, t.name as tanod_name,
                COALESCE(p.risk_level, z.risk_override, z.risk_level) as zone_risk,
                po.outcome as patrol_outcome,
                po.description as patrol_outcome_description,
                po.notes as patrol_outcome_notes,
                po.approval_status as patrol_outcome_approval
         FROM patrols p
         LEFT JOIN zones z ON p.zone_id = z.id
         LEFT JOIN tanods t ON p.tanod_id = t.id
         LEFT JOIN patrol_outcomes po ON po.patrol_id = p.id
         WHERE p.date BETWEEN ? AND ?
         AND p.zone_id IN ($zoneIdPlaceholders)
         ORDER BY p.date, p.start_time"
    );
    $stmt->execute(array_merge([$calStart, $calEnd], $zoneIds));
    $allPatrols = $stmt->fetchAll();
} else {
    $allPatrols = [];
}

// Group patrols by date
$patrolsByDate = [];
foreach ($allPatrols as $p) {
    $patrolsByDate[$p['date']][] = $p;
}

// Detect hard conflicts (same tanod, same date, overlapping times)
$conflicts = [];
foreach ($patrolsByDate as $date => $dayPatrols) {
    for ($i = 0; $i < count($dayPatrols); $i++) {
        for ($j = $i + 1; $j < count($dayPatrols); $j++) {
            if ($dayPatrols[$i]['tanod_id'] === $dayPatrols[$j]['tanod_id']) {
                if ($dayPatrols[$i]['start_time'] < $dayPatrols[$j]['end_time'] && $dayPatrols[$j]['start_time'] < $dayPatrols[$i]['end_time']) {
                    $conflicts[$date] = true;
                }
            }
        }
    }
}

// Navigation
$prevMonth = $month - 1;
$prevYear = $year;
if ($prevMonth < 1) {
    $prevMonth = 12;
    $prevYear--;
}
$nextMonth = $month + 1;
$nextYear = $year;
if ($nextMonth > 12) {
    $nextMonth = 1;
    $nextYear++;
}

$monthName = date('F', mktime(0, 0, 0, $month, 1, $year));
$daysInMonth = date('t', mktime(0, 0, 0, $month, 1, $year));
$firstDayOfWeek = date('w', mktime(0, 0, 0, $month, 1, $year)); // 0=Sun



// Check if Reset is available (future dates from tomorrow onward have auto-generated patrols — scoped by barangay zones)
$canReset = false;
$todayDate = date('Y-m-d');
$tomorrowDate = date('Y-m-d', strtotime('+1 day'));
$viewedMonthEnd = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));
if ($viewedMonthEnd >= $tomorrowDate && !empty($zoneIds)) {
    try {
        $resetCheckPlaceholders = implode(',', array_fill(0, count($zoneIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM patrols WHERE finalized = 0 AND date >= ? AND date <= ? AND (status IS NULL OR status != 'Done') AND zone_id IN ($resetCheckPlaceholders)"
        );
        $stmt->execute(array_merge([$tomorrowDate, $viewedMonthEnd], $zoneIds));
        $canReset = (int) $stmt->fetchColumn() > 0;
    } catch (Exception $e) {
    }
}

// Check if Finalize is available (any un-finalized patrols in this month)
$canFinalize = false;
$monthStart = sprintf('%04d-%02d-01', $year, $month);
if (!empty($zoneIds)) {
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM patrols WHERE finalized = 0 AND date BETWEEN ? AND ? AND zone_id IN ($zoneIdPlaceholders)"
        );
        $stmt->execute(array_merge([$monthStart, $viewedMonthEnd], $zoneIds));
        $canFinalize = (int) $stmt->fetchColumn() > 0;
    } catch (Exception $e) {
    }
}

// Check if Unfinalize is available (any finalized patrols in this month)
$canUnfinalize = false;
if (!empty($zoneIds)) {
    try {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM patrols WHERE finalized = 1 AND date BETWEEN ? AND ? AND zone_id IN ($zoneIdPlaceholders)"
        );
        $stmt->execute(array_merge([$monthStart, $viewedMonthEnd], $zoneIds));
        $canUnfinalize = (int) $stmt->fetchColumn() > 0;
    } catch (Exception $e) {
    }
}

// Check if schedule already exists for this month (for generator modal indicator)
$hasExistingSchedule = false;
if (!empty($zoneIds)) {
    try {
        $checkStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM patrols WHERE date BETWEEN ? AND ? AND zone_id IN ($zoneIdPlaceholders)"
        );
        $checkStmt->execute(array_merge([$monthStart, $viewedMonthEnd], $zoneIds));
        $hasExistingSchedule = (int)$checkStmt->fetchColumn() > 0;
    } catch (Exception $e) {}
}

require_once dirname(__DIR__) . '/includes/header.php';
require_once dirname(__DIR__) . '/includes/sidebar.php';
?>

<?php if (isSuperAdmin()): ?>
    <!-- Super Admin Barangay Selector -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm p-4 mb-6">
        <form method="GET" class="flex flex-wrap items-center gap-3">
            <input type="hidden" name="month" value="<?= $month ?>">
            <input type="hidden" name="year" value="<?= $year ?>">
            <label class="text-sm font-semibold text-dark-700">Select Barangay:</label>
            <select name="barangay_id"
                class="px-3 py-2 border border-gray-300 rounded-lg text-sm focus:ring-2 focus:ring-blue-500 outline-none min-w-[200px]"
                onchange="this.form.submit()">
                <option value="">— Choose a barangay —</option>
                <?php foreach ($allBarangays as $b): ?>
                    <option value="<?= $b['id'] ?>" <?= $barangayId == $b['id'] ? 'selected' : '' ?>><?= h($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($barangayId): ?>
                <span class="text-xs text-dark-400"><?= count($zones) ?> zones · <?= count($tanods) ?> active tanods</span>
            <?php endif; ?>
        </form>
    </div>
<?php endif; ?>

<?php if (!isSuperAdmin() && !$barangayId): ?>
    <div class="bg-yellow-50 border border-yellow-200 rounded-xl p-6 text-center">
        <p class="text-sm text-yellow-800">No barangay assigned to your account. Contact an admin to set up your barangay.
        </p>
    </div>
<?php elseif (isSuperAdmin() && !$barangayId): ?>
    <div class="bg-blue-50 border border-blue-200 rounded-xl p-6 text-center">
        <p class="text-sm text-blue-800">Please select a barangay above to view and manage patrol schedules.</p>
    </div>
<?php else: ?>

    <div class="flex flex-wrap gap-4 items-center justify-between mb-6">
        <!-- Month Navigation -->
        <div class="flex items-center gap-3">
            <a href="?month=<?= $prevMonth ?>&year=<?= $prevYear ?><?= $brgyParam ?>"
                class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                <svg class="w-5 h-5 text-dark-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                </svg>
            </a>
            <h3 class="text-lg font-bold text-dark-800"><?= $monthName ?>     <?= $year ?></h3>
            <a href="?month=<?= $nextMonth ?>&year=<?= $nextYear ?><?= $brgyParam ?>"
                class="p-2 hover:bg-gray-100 rounded-lg transition-colors">
                <svg class="w-5 h-5 text-dark-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                </svg>
            </a>
        </div>

        <!-- Actions -->
        <div class="flex flex-wrap items-center gap-2">
            <!-- Schedule Generator Button (opens modal) -->
            <button type="button" onclick="document.getElementById('scheduleGeneratorModal').classList.remove('hidden')"
                class="inline-flex items-center gap-2 px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-medium hover:bg-indigo-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z">
                    </path>
                </svg>
                <span data-i18n="patrol.generate">Generate Schedule</span>
            </button>

            <?php if ($canFinalize): ?>
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <button type="submit" name="finalize_schedule" value="1"
                        onclick="event.preventDefault(); confirmAction({title:'Finalize Schedule', message:'Finalize and lock all past schedules for <?= $monthName ?> <?= $year ?>? This action cannot be undone.', confirmText:'Finalize', style:'success', submitName:'finalize_schedule', form:this.closest('form')})"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-emerald-600 text-white rounded-lg text-sm font-medium hover:bg-emerald-700 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
                        </svg>
                        <span data-i18n="patrol.finalize">Finalize</span>
                    </button>
                </form>
            <?php endif; ?>

            <?php if ($canUnfinalize): ?>
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <button type="submit" name="unfinalize_schedule" value="1"
                        onclick="event.preventDefault(); confirmAction({title:'Unfinalize Schedule', message:'Unfinalize schedules for <?= $monthName ?> <?= $year ?>? This will unlock them for editing.', confirmText:'Unfinalize', style:'warning', submitName:'unfinalize_schedule', form:this.closest('form')})"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-amber-500 text-white rounded-lg text-sm font-medium hover:bg-amber-600 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z" />
                        </svg>
                        <span data-i18n="patrol.unfinalize">Unfinalize</span>
                    </button>
                </form>
            <?php endif; ?>



            <?php if ($canReset): ?>
                <form method="POST" class="inline">
                    <?= csrfField() ?>
                    <button type="submit" name="reset_schedule" value="1"
                        onclick="event.preventDefault(); confirmAction({title:'Reset Schedule', message:'Reset ALL schedules (auto-generated and manual) from tomorrow onward for <?= $monthName ?> <?= $year ?>? Today\'s schedule, finalized, and Done patrols will be preserved.', confirmText:'Reset', style:'danger', submitName:'reset_schedule', form:this.closest('form')})"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 transition-colors">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                        </svg>
                        <span data-i18n="patrol.reset">Reset Schedule</span>
                    </button>
                </form>
            <?php endif; ?>

            <button onclick="document.getElementById('createPatrolModal').classList.remove('hidden')"
                class="inline-flex items-center gap-2 px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 transition-colors">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"></path>
                </svg>
                <span data-i18n="patrol.manual">Manual Schedule</span>
            </button>

            <?php if ($hasExistingSchedule): ?>
            <button onclick="openPdfPreviewModal()"
                class="inline-flex items-center gap-2 px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition-colors shadow-sm">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                </svg>
                Download PDF
            </button>
            <?php endif; ?>
        </div>
    </div>

    <!-- Legend -->
    <div class="flex flex-wrap items-center gap-4 mb-4 text-xs">
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-red-100 border border-red-300"></span> <span data-i18n="patrol.high_risk">High Risk Zone</span></span>
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-orange-100 border border-orange-300"></span>
            <span data-i18n="patrol.moderate_risk">Moderate Risk</span></span>
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-green-100 border border-green-300"></span> <span data-i18n="patrol.low_risk">Low Risk</span></span>
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-emerald-100 border border-emerald-300"></span>
            ✓ Done</span>
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-yellow-400"></span> Hard Conflict</span>
        <span class="flex items-center gap-1"><span class="w-3 h-3 rounded bg-gray-300 border border-gray-400"></span> 🔒
            Finalized</span>
    </div>

    <!-- Calendar Grid -->
    <div class="bg-white rounded-xl border border-gray-100 shadow-sm overflow-hidden">
        <div
            class="grid grid-cols-7 text-center text-xs font-semibold text-dark-400 uppercase tracking-wider bg-gray-50 border-b border-gray-100">
            <div class="py-3">Sun</div>
            <div class="py-3">Mon</div>
            <div class="py-3">Tue</div>
            <div class="py-3">Wed</div>
            <div class="py-3">Thu</div>
            <div class="py-3">Fri</div>
            <div class="py-3">Sat</div>
        </div>
        <div class="grid grid-cols-7">
            <?php
            // Empty cells before first day
            for ($i = 0; $i < $firstDayOfWeek; $i++) {
                echo '<div class="border-b border-r border-gray-50 min-h-[100px] bg-gray-50/50"></div>';
            }

            $todayStr = date('Y-m-d');
            ?>
            <?php for ($day = 1; $day <= $daysInMonth; $day++):
                $dateStr = sprintf('%04d-%02d-%02d', $year, $month, $day);
                $dayPatrols = $patrolsByDate[$dateStr] ?? [];
                $hasConflict = isset($conflicts[$dateStr]);
                $isToday = $dateStr === $todayStr;
                $isPast = $dateStr < $todayStr;
                $hasDonePatrols = $isPast && count($dayPatrols) > 0;
                $hasFinalized = false;
                foreach ($dayPatrols as $dp) {
                    if (!empty($dp['finalized'])) {
                        $hasFinalized = true;
                        break;
                    }
                }

                // Cell background classes
                $cellBg = '';
                if ($hasConflict)
                    $cellBg = 'bg-yellow-50';
                elseif ($hasDonePatrols)
                    $cellBg = 'bg-emerald-50/40';
                elseif ($isToday)
                    $cellBg = 'bg-blue-50/50';
                ?>
                <div class="border-b border-r border-gray-50 min-h-[100px] p-2 <?= $cellBg ?> relative group cursor-pointer hover:bg-gray-50/80 transition-colors"
                    onclick="openDayDetail('<?= $dateStr ?>')">
                    <div class="flex items-center justify-between mb-1">
                        <span
                            class="text-xs font-semibold <?= $isToday ? 'bg-blue-600 text-white w-6 h-6 rounded-full flex items-center justify-center' : 'text-dark-500' ?>"><?= $day ?></span>
                        <div class="flex items-center gap-1">
                            <?php if ($hasFinalized): ?>
                                <span class="text-[10px]" title="Finalized">🔒</span>
                            <?php endif; ?>
                            <?php if ($hasDonePatrols): ?>
                                <span
                                    class="inline-flex items-center gap-0.5 text-[10px] font-semibold text-emerald-700 bg-emerald-100 border border-emerald-200 px-1.5 py-0.5 rounded-full">
                                    <svg class="w-2.5 h-2.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd"
                                            d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z"
                                            clip-rule="evenodd" />
                                    </svg>
                                    Done
                                </span>
                            <?php endif; ?>
                            <?php if ($hasConflict): ?>
                                <span class="text-xs text-yellow-600" title="Schedule conflict">⚠️</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php foreach (array_slice($dayPatrols, 0, 3) as $p):
                        $riskClass = '';
                        switch ($p['zone_risk'] ?? '') {
                            case 'high':
                                $riskClass = 'bg-red-50 text-red-700 border-red-200';
                                break;
                            case 'moderate':
                                $riskClass = 'bg-orange-50 text-orange-700 border-orange-200';
                                break;
                            case 'low':
                                $riskClass = 'bg-green-50 text-green-700 border-green-200';
                                break;
                            default:
                                $riskClass = 'bg-blue-50 text-blue-700 border-blue-200';
                        }
                        $outcomeDot = '';
                        if (!empty($p['patrol_outcome'])) {
                            switch ($p['patrol_outcome']) {
                                case 'clear':
                                    $outcomeDot = '<span class="w-1.5 h-1.5 rounded-full bg-green-500 inline-block"></span>';
                                    break;
                                case 'near_miss':
                                    $outcomeDot = '<span class="w-1.5 h-1.5 rounded-full bg-yellow-500 inline-block"></span>';
                                    break;
                                case 'incident':
                                    $outcomeDot = '<span class="w-1.5 h-1.5 rounded-full bg-red-500 inline-block"></span>';
                                    break;
                            }
                        }
                        ?>
                        <div class="text-xs px-1.5 py-1 rounded border mb-1 truncate patrol-entry-text <?= $riskClass ?>"
                            onclick="event.stopPropagation(); openOutcomeModal(<?= $p['id'] ?>, '<?= h($p['tanod_name']) ?>', '<?= h($p['zone_name']) ?>', '<?= $p['patrol_outcome'] ?? '' ?>', '<?= addslashes($p['patrol_outcome_description'] ?? '') ?>', '<?= addslashes($p['patrol_outcome_notes'] ?? '') ?>', '<?= $p['patrol_outcome_approval'] ?? '' ?>')">
                            <span class="flex items-center gap-1">
                                <?= $outcomeDot ?>
                                <?php if (($p['patrol_outcome_approval'] ?? '') === 'pending'): ?><span
                                        class="text-[9px] text-amber-600">⏳</span><?php endif; ?>
                                <?php if (!empty($p['finalized'])): ?><span class="text-[9px]">🔒</span><?php endif; ?>
                                <?= h($p['tanod_name'] ?? 'TBD') ?> - <?= h($p['zone_name'] ?? '?') ?>
                                <span class="text-[10px] opacity-70"><?= formatTime12h($p['start_time']) ?></span>
                            </span>
                        </div>
                    <?php endforeach; ?>
                    <?php
                    // Mobile dot indicators (hidden on desktop, shown on ≤480px via CSS)
                    if (count($dayPatrols) > 0): ?>
                        <div class="patrol-dot-indicator flex-wrap gap-1 mt-1" style="display:none">
                            <?php foreach (array_slice($dayPatrols, 0, 6) as $dp):
                                $dotColor = 'bg-blue-400';
                                switch ($dp['zone_risk'] ?? '') {
                                    case 'high': $dotColor = 'bg-red-400'; break;
                                    case 'moderate': $dotColor = 'bg-orange-400'; break;
                                    case 'low': $dotColor = 'bg-green-400'; break;
                                }
                                if (!empty($dp['patrol_outcome'])) {
                                    switch ($dp['patrol_outcome']) {
                                        case 'clear': $dotColor = 'bg-emerald-500'; break;
                                        case 'near_miss': $dotColor = 'bg-yellow-500'; break;
                                        case 'incident': $dotColor = 'bg-red-600'; break;
                                    }
                                }
                            ?>
                                <span class="w-2 h-2 rounded-full <?= $dotColor ?> inline-block" title="<?= h($dp['tanod_name'] ?? '') ?> - <?= h($dp['zone_name'] ?? '') ?>"></span>
                            <?php endforeach; ?>
                            <?php if (count($dayPatrols) > 6): ?>
                                <span class="text-[8px] text-dark-400">+<?= count($dayPatrols) - 6 ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php if (count($dayPatrols) > 3): ?>
                        <div class="text-xs text-dark-400 patrol-entry-text patrol-more-badge">+<?= count($dayPatrols) - 3 ?> more</div>
                    <?php endif; ?>
                </div>
            <?php endfor; ?>

            <?php
            // Fill remaining cells
            $totalCells = $firstDayOfWeek + $daysInMonth;
            $remaining = 7 - ($totalCells % 7);
            if ($remaining < 7) {
                for ($i = 0; $i < $remaining; $i++) {
                    echo '<div class="border-b border-r border-gray-50 min-h-[100px] bg-gray-50/50"></div>';
                }
            }
            ?>
        </div>
    </div>

    <!-- Create Patrol Modal -->
    <div id="createPatrolModal" class="gov-modal-overlay hidden"
        onclick="if(event.target===this) document.getElementById('createPatrolModal').classList.add('hidden')">
        <div class="gov-modal gov-modal-lg">
            <div class="gov-modal-header">
                <h3 class="gov-modal-title">Schedule Manual Patrol</h3>
                <button class="gov-modal-close"
                    onclick="document.getElementById('createPatrolModal').classList.add('hidden')">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <form method="POST">
                <?= csrfField() ?>
                <div class="gov-modal-body" style="padding-bottom:8px">
                    <div class="gov-form-group">
                        <label class="gov-form-label">Zone *</label>
                        <select name="zone_id" required class="gov-form-input">
                            <option value="">Select zone</option>
                            <?php foreach ($zones as $z): ?>
                                <option value="<?= $z['id'] ?>"><?= h($z['name']) ?>
                                    (<?= h($z['effective_risk'] ?? 'unknown') ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gov-form-group">
                        <label class="gov-form-label">Tanod *</label>
                        <select name="tanod_id" required class="gov-form-input">
                            <option value="">Select tanod</option>
                            <?php foreach ($tanods as $t): ?>
                                <option value="<?= $t['id'] ?>"><?= h($t['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="gov-form-group">
                        <label class="gov-form-label">Date *</label>
                        <input type="date" name="date" required value="<?= date('Y-m-d') ?>" class="gov-form-input">
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px">
                        <div class="gov-form-group">
                            <label class="gov-form-label">Start Time *</label>
                            <input type="time" name="start_time" required value="20:00" class="gov-form-input">
                        </div>
                        <div class="gov-form-group">
                            <label class="gov-form-label">End Time *</label>
                            <input type="time" name="end_time" required value="00:00" class="gov-form-input">
                        </div>
                    </div>
                </div>
                <div class="gov-modal-footer">
                    <button type="button" onclick="document.getElementById('createPatrolModal').classList.add('hidden')"
                        class="gov-btn gov-btn-cancel">Cancel</button>
                    <button type="submit" name="create_patrol" value="1" class="gov-btn gov-btn-primary">Schedule</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Patrol Outcome Modal -->
    <div id="outcomeModal" class="gov-modal-overlay hidden"
        onclick="if(event.target===this) document.getElementById('outcomeModal').classList.add('hidden')">
        <div class="gov-modal gov-modal-lg" style="max-width:440px; max-height:85vh; overflow-y:auto">
            <div class="gov-modal-header">
                <h3 class="gov-modal-title" id="outcomeModalTitle">Record Patrol Outcome</h3>
                <button class="gov-modal-close" onclick="document.getElementById('outcomeModal').classList.add('hidden')">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <div class="gov-modal-body" style="padding-bottom:8px">
                <p class="text-xs text-dark-400 mb-1" id="outcomePatrolInfo"></p>
                <div id="outcomeApprovalBadge" class="mb-3"></div>

                <!-- View mode (read-only) -->
                <div id="outcomeViewMode" class="hidden space-y-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Outcome Type</label>
                        <span id="outcomeViewType"
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-sm font-medium"></span>
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-500 mb-1">Description</label>
                        <p id="outcomeViewDescription" class="text-sm text-dark-700 bg-gray-50 rounded-lg p-3"></p>
                    </div>
                    <div id="outcomeViewNotesWrapper" class="hidden">
                        <label class="block text-xs font-medium text-gray-500 mb-1">Notes</label>
                        <p id="outcomeViewNotes" class="text-sm text-dark-500 bg-gray-50 rounded-lg p-3"></p>
                    </div>
                </div>
                <div id="outcomeViewFooter" class="hidden">
                </div>
                <div id="outcomeViewActions" class="gov-modal-footer hidden">
                    <button type="button" onclick="switchOutcomeMode('edit')" class="gov-btn gov-btn-primary">Edit</button>
                    <form method="POST" class="inline" id="deleteOutcomeForm">
                        <?= csrfField() ?>
                        <input type="hidden" name="patrol_id" id="deleteOutcomePatrolId">
                        <button type="submit" name="delete_outcome" value="1"
                            onclick="event.preventDefault(); confirmAction({title:'Delete Outcome', message:'Delete this patrol outcome record? This cannot be undone.', confirmText:'Delete', style:'danger', submitName:'delete_outcome', form:this.closest('form')})"
                            class="gov-btn gov-btn-danger">Delete</button>
                    </form>
                    <button type="button" onclick="document.getElementById('outcomeModal').classList.add('hidden')"
                        class="gov-btn gov-btn-cancel">Close</button>
                </div>

                <!-- Edit/Create mode -->
                <div id="outcomeEditMode">
                    <form method="POST">
                        <?= csrfField() ?>
                        <input type="hidden" name="patrol_id" id="outcomePatrolId2">
                        <div class="gov-form-group">
                            <label class="gov-form-label">Outcome *</label>
                            <div class="grid grid-cols-3 gap-2">
                                <label
                                    class="flex flex-col items-center p-3 rounded-lg border-2 cursor-pointer transition-all hover:bg-green-50 outcome-option"
                                    data-value="clear">
                                    <input type="radio" name="outcome" value="clear" class="sr-only" required>
                                    <span class="w-5 h-5 rounded-full bg-green-500 mb-1.5"></span>
                                    <span class="text-xs font-medium text-gray-700">Clear</span>
                                </label>
                                <label
                                    class="flex flex-col items-center p-3 rounded-lg border-2 cursor-pointer transition-all hover:bg-yellow-50 outcome-option"
                                    data-value="near_miss">
                                    <input type="radio" name="outcome" value="near_miss" class="sr-only">
                                    <span class="w-5 h-5 rounded-full bg-yellow-500 mb-1.5"></span>
                                    <span class="text-xs font-medium text-gray-700">Near-Miss</span>
                                </label>
                                <label
                                    class="flex flex-col items-center p-3 rounded-lg border-2 cursor-pointer transition-all hover:bg-red-50 outcome-option"
                                    data-value="incident">
                                    <input type="radio" name="outcome" value="incident" class="sr-only">
                                    <span class="w-5 h-5 rounded-full bg-red-500 mb-1.5"></span>
                                    <span class="text-xs font-medium text-gray-700">Incident</span>
                                </label>
                            </div>
                        </div>
                        <div class="gov-form-group">
                            <label class="gov-form-label">Description (optional)</label>
                            <textarea name="outcome_description" id="outcomeDescriptionField" rows="3"
                                placeholder="Describe the patrol outcome..." class="gov-form-input"
                                style="resize:none"></textarea>
                        </div>
                        <?php if (($_SESSION['role'] ?? '') === 'clerk'): ?>
                            <div class="bg-amber-50 border border-amber-200 rounded-lg p-2.5 text-xs text-amber-700 mb-3">
                                <strong>Note:</strong> Your submission will require Barangay Admin approval before it is
                                finalized.
                            </div>
                        <?php endif; ?>
                        <div class="gov-modal-footer" style="border-top:none; padding:8px 0 0 0">
                            <button type="button" onclick="document.getElementById('outcomeModal').classList.add('hidden')"
                                class="gov-btn gov-btn-cancel">Cancel</button>
                            <button type="submit" name="record_outcome" value="1" class="gov-btn gov-btn-primary">Save
                                Outcome</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <!-- Day Detail Modal (with CRUD) -->
    <div id="dayDetailModal" class="fixed inset-0 bg-black bg-opacity-50 z-50 hidden flex items-center justify-center">
        <div class="bg-white rounded-xl shadow-xl p-6 w-full max-w-2xl mx-4 max-h-[85vh] overflow-y-auto">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-lg font-semibold text-dark-800" id="dayDetailTitle">Patrol Details</h3>
                <button onclick="document.getElementById('dayDetailModal').classList.add('hidden')"
                    class="p-1.5 hover:bg-gray-100 rounded-lg transition-colors">
                    <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12">
                        </path>
                    </svg>
                </button>
            </div>
            <div id="dayDetailStatus" class="mb-3"></div>
            <div id="dayDetailContent" class="space-y-2">
                <p class="text-sm text-gray-400">No patrols scheduled for this day.</p>
            </div>
        </div>
    </div>

    <!-- Edit Patrol Modal (change tanod assignment) -->
    <div id="editPatrolModal" class="gov-modal-overlay hidden"
        onclick="if(event.target===this) document.getElementById('editPatrolModal').classList.add('hidden')">
        <div class="gov-modal">
            <div class="gov-modal-header">
                <h3 class="gov-modal-title">Edit Tanod Assignment</h3>
                <button class="gov-modal-close"
                    onclick="document.getElementById('editPatrolModal').classList.add('hidden')">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                </button>
            </div>
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="patrol_id" id="editPatrolId">
                <div class="gov-modal-body" style="padding-bottom:8px">
                    <div class="gov-form-group">
                        <label class="gov-form-label">Zone</label>
                        <input type="text" id="editPatrolZone" disabled class="gov-form-input"
                            style="background:#f9fafb; color:#6b7280">
                    </div>
                    <div class="gov-form-group">
                        <label class="gov-form-label">Time (read-only)</label>
                        <input type="text" id="editPatrolTime" disabled class="gov-form-input"
                            style="background:#f9fafb; color:#6b7280">
                    </div>
                    <div class="gov-form-group">
                        <label class="gov-form-label">Assign Tanod *</label>
                        <select name="tanod_id" id="editPatrolTanod" required class="gov-form-input">
                            <?php foreach ($tanods as $t): ?>
                                <option value="<?= $t['id'] ?>"><?= h($t['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="gov-modal-footer">
                    <button type="button" onclick="document.getElementById('editPatrolModal').classList.add('hidden')"
                        class="gov-btn gov-btn-cancel">Cancel</button>
                    <button type="submit" name="edit_patrol" value="1" class="gov-btn gov-btn-primary">Save</button>
                </div>
            </form>
        </div>
    </div>

    <!-- Delete Patrol Form (hidden) -->
    <form id="deletePatrolForm" method="POST" class="hidden">
        <?= csrfField() ?>
        <input type="hidden" name="patrol_id" id="deletePatrolId">
        <input type="hidden" name="delete_patrol" value="1">
    </form>

    <script>
        // All patrol data keyed by date for the day detail modal
        const patrolsByDate = <?= json_encode($patrolsByDate) ?>;
        const todayStr = '<?= date('Y-m-d') ?>';
        const tanodsList = <?= json_encode(array_values($tanods)) ?>;
        const csrfToken = '<?= h(generateCSRFToken()) ?>';

        // Format 24h time to 12h
        function formatTime12h(timeStr) {
            if (!timeStr) return '?';
            const [h, m] = timeStr.split(':').map(Number);
            const ampm = h >= 12 ? 'PM' : 'AM';
            const hour12 = h % 12 || 12;
            return `${hour12}:${String(m).padStart(2, '0')} ${ampm}`;
        }

        // Open day detail modal with CRUD actions
        function openDayDetail(dateStr) {
            const modal = document.getElementById('dayDetailModal');
            const title = document.getElementById('dayDetailTitle');
            const content = document.getElementById('dayDetailContent');
            const statusDiv = document.getElementById('dayDetailStatus');

            const dateObj = new Date(dateStr + 'T00:00:00');
            const formatted = dateObj.toLocaleDateString('en-US', { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
            title.textContent = formatted;

            const isPast = dateStr < todayStr;
            const isToday = dateStr === todayStr;

            if (isPast) {
                statusDiv.innerHTML = '<span class="inline-flex items-center gap-1 text-xs font-semibold text-emerald-700 bg-emerald-100 border border-emerald-200 px-2.5 py-1 rounded-full"><svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414l-8 8a1 1 0 01-1.414 0l-4-4a1 1 0 011.414-1.414L8 12.586l7.293-7.293a1 1 0 011.414 0z" clip-rule="evenodd"/></svg> Completed</span>';
            } else if (isToday) {
                statusDiv.innerHTML = '<span class="inline-flex items-center gap-1 text-xs font-semibold text-blue-700 bg-blue-100 border border-blue-200 px-2.5 py-1 rounded-full"><svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm1-12a1 1 0 10-2 0v4a1 1 0 00.293.707l2.828 2.829a1 1 0 101.415-1.415L11 9.586V6z" clip-rule="evenodd"/></svg> Today</span>';
            } else {
                statusDiv.innerHTML = '<span class="inline-flex items-center gap-1 text-xs font-semibold text-gray-600 bg-gray-100 border border-gray-200 px-2.5 py-1 rounded-full"><svg class="w-3 h-3" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M6 2a1 1 0 00-1 1v1H4a2 2 0 00-2 2v10a2 2 0 002 2h12a2 2 0 002-2V6a2 2 0 00-2-2h-1V3a1 1 0 10-2 0v1H7V3a1 1 0 00-1-1zm0 5a1 1 0 000 2h8a1 1 0 100-2H6z" clip-rule="evenodd"/></svg> Scheduled</span>';
            }

            const patrols = patrolsByDate[dateStr] || [];
            if (patrols.length === 0) {
                content.innerHTML = '<p class="text-sm text-gray-400 py-4 text-center">No patrols scheduled for this day.</p>';
            } else {
                let html = '<div class="overflow-x-auto"><table class="w-full text-sm"><thead><tr class="text-left text-xs text-gray-500 uppercase tracking-wider border-b border-gray-200"><th class="pb-2 pr-3">Tanod</th><th class="pb-2 pr-3">Time</th><th class="pb-2 pr-3">Zone</th><th class="pb-2 pr-3">Priority</th><th class="pb-2 pr-3">Outcome</th><th class="pb-2 pr-3">Status</th><th class="pb-2">Actions</th></tr></thead><tbody>';
                patrols.forEach(p => {
                    const risk = p.zone_risk || 'unknown';
                    let priorityBadge = '';
                    if (risk === 'high') priorityBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-100 text-red-700 border border-red-200">High</span>';
                    else if (risk === 'moderate') priorityBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-orange-100 text-orange-700 border border-orange-200">Moderate</span>';
                    else if (risk === 'low') priorityBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-green-100 text-green-700 border border-green-200">Low</span>';
                    else priorityBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-100 text-gray-600 border border-gray-200">—</span>';

                    const isFinalized = p.finalized == 1;
                    let statusBadge = '';
                    if (isFinalized) {
                        statusBadge = '<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-gray-200 text-gray-700">🔒 Finalized</span>';
                    } else if (isPast) {
                        statusBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-700">Done</span>';
                    } else {
                        statusBadge = '<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-blue-100 text-blue-700">Scheduled</span>';
                    }

                    // Outcome column
                    let outcomeBadge = '';
                    const outcomeVal = p.patrol_outcome || '';
                    const outcomeDesc = (p.patrol_outcome_description || '').replace(/'/g, "\\'");
                    const outcomeNotes = (p.patrol_outcome_notes || '').replace(/'/g, "\\'");
                    const outcomeApproval = p.patrol_outcome_approval || '';
                    const tanodSafe = (p.tanod_name || 'TBD').replace(/'/g, "\\'");
                    const zoneSafe = (p.zone_name || '?').replace(/'/g, "\\'");

                    if (outcomeVal) {
                        let oBadgeClass = '';
                        let oLabel = '';
                        if (outcomeVal === 'clear') { oBadgeClass = 'bg-green-100 text-green-700'; oLabel = '✓ Clear'; }
                        else if (outcomeVal === 'near_miss') { oBadgeClass = 'bg-yellow-100 text-yellow-700'; oLabel = '⚠ Near-Miss'; }
                        else if (outcomeVal === 'incident') { oBadgeClass = 'bg-red-100 text-red-700'; oLabel = '✕ Incident'; }
                        let approvalIcon = '';
                        if (outcomeApproval === 'pending') approvalIcon = ' ⏳';
                        else if (outcomeApproval === 'pending_delete') approvalIcon = ' 🗑';
                        outcomeBadge = `<button onclick="event.stopPropagation(); openOutcomeModal(${p.id}, '${tanodSafe}', '${zoneSafe}', '${outcomeVal}', '${outcomeDesc}', '${outcomeNotes}', '${outcomeApproval}')" class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold ${oBadgeClass} hover:opacity-80 cursor-pointer">${oLabel}${approvalIcon}</button>`;
                    } else if (isPast || isToday) {
                        outcomeBadge = `<button onclick="event.stopPropagation(); openOutcomeModal(${p.id}, '${tanodSafe}', '${zoneSafe}', '', '', '', '')" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-100 text-amber-700 hover:bg-amber-200 cursor-pointer">📝 Record</button>`;
                    } else {
                        outcomeBadge = '<span class="text-xs text-gray-400">—</span>';
                    }

                    // Action buttons: edit and delete (only for non-finalized, future or today)
                    let actions = '';
                    if (!isFinalized && !isPast) {
                        actions = `
                    <button onclick="openEditPatrol(${p.id}, '${tanodSafe}', '${zoneSafe}', '${p.start_time || ''}', '${p.end_time || ''}', ${p.tanod_id})"
                        class="p-1 text-blue-600 hover:bg-blue-50 rounded transition-colors" title="Edit tanod assignment">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    </button>
                    <button onclick="deletePatrol(${p.id})"
                        class="p-1 text-red-600 hover:bg-red-50 rounded transition-colors" title="Delete patrol">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                    </button>`;
                    } else {
                        actions = '<span class="text-xs text-gray-400">—</span>';
                    }

                    html += `<tr class="border-b border-gray-50 hover:bg-gray-50">
                <td class="py-2.5 pr-3 font-medium text-dark-800">${p.tanod_name || 'TBD'}</td>
                <td class="py-2.5 pr-3 text-dark-500">${formatTime12h(p.start_time)} – ${formatTime12h(p.end_time)}</td>
                <td class="py-2.5 pr-3 text-dark-500">${p.zone_name || '?'}</td>
                <td class="py-2.5 pr-3">${priorityBadge}</td>
                <td class="py-2.5 pr-3">${outcomeBadge}</td>
                <td class="py-2.5 pr-3">${statusBadge}</td>
                <td class="py-2.5"><div class="flex items-center gap-1">${actions}</div></td>
            </tr>`;
                });
                html += '</tbody></table></div>';
                content.innerHTML = html;
            }

            modal.classList.remove('hidden');
        }

        // Open edit patrol modal
        function openEditPatrol(patrolId, tanodName, zoneName, startTime, endTime, tanodId) {
            document.getElementById('editPatrolId').value = patrolId;
            document.getElementById('editPatrolZone').value = zoneName;
            document.getElementById('editPatrolTime').value = formatTime12h(startTime) + ' – ' + formatTime12h(endTime);
            document.getElementById('editPatrolTanod').value = tanodId;
            document.getElementById('editPatrolModal').classList.remove('hidden');
        }

        // Delete patrol
        function deletePatrol(patrolId) {
            confirmAction({
                title: 'Remove Patrol Entry',
                message: 'Are you sure you want to remove this patrol entry?',
                confirmText: 'Remove',
                style: 'danger',
                onConfirm: function () {
                    document.getElementById('deletePatrolId').value = patrolId;
                    document.getElementById('deletePatrolForm').submit();
                }
            });
        }

        // Month-range schedule generator
        const targetMonth = <?= $month ?>;
        const targetYear = <?= $year ?>;
        const targetMonthName = '<?= $monthName ?>     <?= $year ?>';

        function openScheduleModal() {
            document.getElementById('scheduleGeneratorModal').classList.remove('hidden');
            document.getElementById('scheduleResultArea').classList.add('hidden');
            document.getElementById('scheduleModalInputs').classList.remove('hidden');
            document.getElementById('scheduleModalFooter').classList.remove('hidden');
            // Reset defaults
            document.getElementById('scheduleFrom').value = `${String(targetYear).padStart(4, '0')}-${String(targetMonth).padStart(2, '0')}`;
            const toMonth = targetMonth > 9 ? 12 : targetMonth + 2;
            const toYear = targetMonth > 9 ? targetYear + 1 : targetYear;
            document.getElementById('scheduleTo').value = `${String(toYear).padStart(4, '0')}-${String(toMonth).padStart(2, '0')}`;
        }

        function closeScheduleModal() {
            document.getElementById('scheduleGeneratorModal').classList.add('hidden');
        }

        function confirmAndGenerate() {
            confirmAction({
                title: 'Generate Patrol Schedule',
                message: 'This will auto-generate patrol schedules based on incident analysis for the selected date range. Finalized and past schedules will not be affected. Proceed?',
                confirmText: 'Generate',
                style: 'primary',
                onConfirm: function () {
                    generateMonthlySchedule();
                }
            });
        }

        function confirmAndClose() {
            confirmAction({
                title: 'Close Schedule Generator',
                message: 'Are you sure you want to close? Any unsaved settings will be lost.',
                confirmText: 'Close',
                style: 'warning',
                onConfirm: function () {
                    closeScheduleModal();
                }
            });
        }

        function confirmRegenerate() {
            confirmAction({
                title: 'Regenerate Schedule',
                message: 'Generate a new schedule? This will replace the schedule that was just created for unfinalized dates.',
                confirmText: 'Regenerate',
                style: 'warning',
                onConfirm: function () {
                    // Reset modal back to input state
                    document.getElementById('scheduleResultArea').classList.add('hidden');
                    document.getElementById('scheduleModalInputs').classList.remove('hidden');
                    document.getElementById('scheduleModalFooter').classList.remove('hidden');
                }
            });
        }

        function generateMonthlySchedule() {
            const from = document.getElementById('scheduleFrom').value;
            const to = document.getElementById('scheduleTo').value;

            if (!from || !to) {
                alert('Please select both From and To months.');
                return;
            }
            if (from > to) {
                alert('Start month must be before or equal to end month.');
                return;
            }

            const [sy, sm] = from.split('-').map(Number);
            const [ey, em] = to.split('-').map(Number);

            const btn = document.getElementById('btnGenerateSchedule');
            btn.disabled = true;
            btn.innerHTML = '<svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg> Generating...';

            fetch(`<?= APP_URL ?>/api/generate_schedule.php?start_month=${sm}&start_year=${sy}&end_month=${em}&end_year=${ey}&target_month=${targetMonth}&target_year=${targetYear}&barangay_id=<?= $barangayId ?>`)
                .then(r => r.json())
                .then(data => {
                    btn.disabled = false;
                    btn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg> Generate Schedule';

                    const resultArea = document.getElementById('scheduleResultArea');
                    const resultContent = document.getElementById('scheduleResultContent');
                    document.getElementById('scheduleModalInputs').classList.add('hidden');
                    document.getElementById('scheduleModalFooter').classList.add('hidden');
                    resultArea.classList.remove('hidden');

                    if (data.success) {
                        let html = `<div class="flex items-center gap-2 mb-3"><div class="w-8 h-8 bg-green-100 rounded-full flex items-center justify-center"><svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg></div><p class="text-sm font-semibold text-green-700">${data.message}</p></div>`;

                        // Algorithm badges
                        if (data.algorithms_used) {
                            html += '<div class="flex flex-wrap gap-1.5 mb-3">';
                            const algoIcons = { weighted_scoring: '⚖️', simple_moving_average: '📈', min_priority_queue: '⚡', constraint_satisfaction: '🛡️', temporal_risk_analysis: '📊', greedy_algorithm: '🎯' };
                            const algoNames = { weighted_scoring: 'Weighted Scoring', simple_moving_average: 'SMA Trend', min_priority_queue: 'Priority Queue', constraint_satisfaction: 'Constraint Check', temporal_risk_analysis: 'Temporal Risk', greedy_algorithm: 'Greedy Algorithm' };
                            for (const [key, desc] of Object.entries(data.algorithms_used)) {
                                html += `<span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 text-indigo-700 border border-indigo-200" title="${desc}">${algoIcons[key] || '⚙️'} ${algoNames[key] || key}</span>`;
                            }
                            html += '</div>';
                        }

                        // Zone Risk Summary (with weighted scores + trends)
                        if (data.priority_summary && data.priority_summary.length > 0) {
                            html += '<p class="text-xs font-semibold text-gray-600 uppercase tracking-wide mb-2">Zone Risk Analysis</p>';
                            html += '<div class="space-y-1.5">';
                            data.priority_summary.forEach(z => {
                                const priorityColor = z.priority === 'High' ? 'bg-red-100 text-red-700' : (z.priority === 'Moderate' ? 'bg-orange-100 text-orange-700' : 'bg-green-100 text-green-700');
                                const trendColor = z.trend === 'increasing' ? 'text-red-600' : (z.trend === 'decreasing' ? 'text-green-600' : 'text-gray-400');
                                const trendArrow = z.trend_arrow || '→';
                                html += `<div class="flex items-center justify-between p-2.5 bg-gray-50 rounded-lg border border-gray-100">
                        <div class="flex items-center gap-2">
                            <span class="text-sm font-medium text-gray-800">${z.zone}</span>
                            <span class="font-bold ${trendColor}" title="Trend: ${z.trend}">${trendArrow}</span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-bold ${priorityColor}">${z.priority}</span>
                            <span class="text-[10px] text-gray-500 font-mono" title="Weighted Score">${z.weighted_score} pts</span>
                            <span class="text-[10px] text-gray-400">${z.incidents} inc.</span>
                            <span class="text-[10px] text-indigo-500">${z.frequency}</span>
                        </div>
                    </div>`;
                            });
                            html += '</div>';
                        }

                        // Workload Distribution
                        if (data.workload_distribution && data.workload_distribution.length > 0) {
                            html += '<p class="text-xs font-semibold text-gray-600 uppercase tracking-wide mt-3 mb-2">Tanod Workload (This Month)</p>';
                            html += '<div class="grid grid-cols-2 gap-1.5">';
                            const maxHrs = Math.max(...data.workload_distribution.map(w => w.hours), 1);
                            data.workload_distribution.forEach(w => {
                                const pct = Math.round((w.hours / maxHrs) * 100);
                                html += `<div class="p-2 bg-gray-50 rounded-lg border border-gray-100">
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-[11px] font-medium text-gray-700 truncate">${w.tanod}</span>
                            <span class="text-[10px] font-mono text-gray-500">${w.hours}h</span>
                        </div>
                        <div class="w-full bg-gray-200 rounded-full h-1.5">
                            <div class="bg-indigo-500 h-1.5 rounded-full" style="width:${pct}%"></div>
                        </div>
                    </div>`;
                            });
                            html += '</div>';
                        }

                        // Action buttons: Confirm (done) + Regenerate
                        html += '<div class="mt-4 pt-3 border-t border-gray-200 flex gap-3">';
                        html += '<button onclick="location.reload()" class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-emerald-600 text-white rounded-xl text-sm font-semibold hover:bg-emerald-700 transition-colors shadow-sm"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Confirm</button>';
                        html += '<button onclick="confirmRegenerate()" class="inline-flex items-center justify-center gap-2 px-4 py-2.5 border border-gray-300 text-gray-600 rounded-xl text-sm font-medium hover:bg-gray-50 transition-colors"><svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path></svg>Regenerate</button>';
                        html += '</div>';
                        resultContent.innerHTML = html;
                    } else {
                        resultContent.innerHTML = `<div class="flex items-center gap-2"><div class="w-8 h-8 bg-red-100 rounded-full flex items-center justify-center"><svg class="w-4 h-4 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg></div><p class="text-sm font-semibold text-red-700">${data.error || 'An unknown error occurred.'}</p></div>`;
                    }
                })
                .catch(err => {
                    btn.disabled = false;
                    btn.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg> Generate Schedule';
                    document.getElementById('scheduleResultArea').classList.remove('hidden');
                    document.getElementById('scheduleModalInputs').classList.add('hidden');
                    document.getElementById('scheduleModalFooter').classList.add('hidden');
                    document.getElementById('scheduleResultContent').innerHTML = '<p class="text-sm text-red-700">Network error. Could not reach the scheduler.</p>';
                });
        }

        // Patrol outcome modal — enhanced with view/edit modes
        let currentOutcomePatrolId = null;
        let currentOutcomeData = {};

        function openOutcomeModal(patrolId, tanodName, zoneName, currentOutcome, description, notes, approvalStatus) {
            currentOutcomePatrolId = patrolId;
            currentOutcomeData = { outcome: currentOutcome, description: description || '', notes: notes || '', approval: approvalStatus || '' };

            // Set patrol IDs on both hidden inputs
            document.getElementById('outcomePatrolId2').value = patrolId;
            document.getElementById('deleteOutcomePatrolId').value = patrolId;
            document.getElementById('outcomePatrolInfo').textContent = tanodName + ' @ ' + zoneName;

            // Approval badge
            const badgeDiv = document.getElementById('outcomeApprovalBadge');
            if (approvalStatus === 'pending') {
                badgeDiv.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-amber-100 text-amber-700 border border-amber-200">⏳ Pending Approval</span>';
            } else if (approvalStatus === 'approved') {
                badgeDiv.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-green-100 text-green-700 border border-green-200">✓ Approved</span>';
            } else if (approvalStatus === 'rejected') {
                badgeDiv.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-red-100 text-red-700 border border-red-200">✗ Rejected</span>';
            } else if (approvalStatus === 'pending_delete') {
                badgeDiv.innerHTML = '<span class="inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-red-100 text-red-700 border border-red-200">🗑 Delete Pending Approval</span>';
            } else {
                badgeDiv.innerHTML = '';
            }

            if (currentOutcome && description) {
                // Has existing outcome — show view mode
                switchOutcomeMode('view');
                document.getElementById('outcomeModalTitle').textContent = 'Patrol Outcome';

                // Set view fields
                const typeSpan = document.getElementById('outcomeViewType');
                if (currentOutcome === 'clear') {
                    typeSpan.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-sm font-medium bg-green-100 text-green-700';
                    typeSpan.textContent = '✓ Clear';
                } else if (currentOutcome === 'near_miss') {
                    typeSpan.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-sm font-medium bg-yellow-100 text-yellow-700';
                    typeSpan.textContent = '⚠ Near-Miss';
                } else if (currentOutcome === 'incident') {
                    typeSpan.className = 'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-sm font-medium bg-red-100 text-red-700';
                    typeSpan.textContent = '✕ Incident';
                }

                document.getElementById('outcomeViewDescription').textContent = description;

                const notesWrapper = document.getElementById('outcomeViewNotesWrapper');
                const notesEl = document.getElementById('outcomeViewNotes');
                if (notes) {
                    notesEl.textContent = notes;
                    notesWrapper.classList.remove('hidden');
                } else {
                    notesWrapper.classList.add('hidden');
                }
            } else {
                // No outcome yet — show edit/create mode
                switchOutcomeMode('edit');
                document.getElementById('outcomeModalTitle').textContent = 'Record Patrol Outcome';
            }

            // Pre-fill edit form
            document.getElementById('outcomeDescriptionField').value = description || '';

            // Set radio buttons
            document.querySelectorAll('.outcome-option').forEach(opt => {
                opt.classList.remove('border-indigo-500', 'bg-indigo-50');
                opt.classList.add('border-gray-200');
                if (opt.dataset.value === currentOutcome) {
                    opt.querySelector('input').checked = true;
                    opt.classList.add('border-indigo-500', 'bg-indigo-50');
                    opt.classList.remove('border-gray-200');
                }
            });

            document.getElementById('outcomeModal').classList.remove('hidden');
        }

        function switchOutcomeMode(mode) {
            const viewMode = document.getElementById('outcomeViewMode');
            const editMode = document.getElementById('outcomeEditMode');
            const viewActions = document.getElementById('outcomeViewActions');
            if (mode === 'view') {
                viewMode.classList.remove('hidden');
                if (viewActions) viewActions.classList.remove('hidden');
                editMode.classList.add('hidden');
            } else {
                viewMode.classList.add('hidden');
                if (viewActions) viewActions.classList.add('hidden');
                editMode.classList.remove('hidden');
                document.getElementById('outcomeModalTitle').textContent = currentOutcomeData.outcome ? 'Edit Patrol Outcome' : 'Record Patrol Outcome';
            }
        }

        // Outcome radio visual feedback
        document.querySelectorAll('.outcome-option').forEach(opt => {
            opt.addEventListener('click', () => {
                document.querySelectorAll('.outcome-option').forEach(o => {
                    o.classList.remove('border-indigo-500', 'bg-indigo-50');
                    o.classList.add('border-gray-200');
                });
                opt.classList.add('border-indigo-500', 'bg-indigo-50');
                opt.classList.remove('border-gray-200');
            });
        });

        // Auto-notification: check for completed patrols without outcomes
        document.addEventListener('DOMContentLoaded', function () {
            const now = new Date();
            const currentTimeStr = now.getHours().toString().padStart(2, '0') + ':' + now.getMinutes().toString().padStart(2, '0');
            const todayPatrols = patrolsByDate[todayStr] || [];

            // Find the first completed patrol (end_time has passed) with no outcome
            for (const p of todayPatrols) {
                if (!p.patrol_outcome && p.end_time && p.end_time <= currentTimeStr) {
                    // Auto-open outcome modal for this patrol
                    setTimeout(() => {
                        openOutcomeModal(
                            p.id,
                            p.tanod_name || 'TBD',
                            p.zone_name || '?',
                            '',
                            '',
                            '',
                            ''
                        );
                    }, 800);
                    break; // Only prompt for one at a time
                }
            }
        });
    </script>

    <style>
        .border-t-3 {
            border-top-width: 3px;
        }
    </style>

    <!-- Generate Schedule Modal -->
    <div id="scheduleGeneratorModal"
        class="fixed inset-0 bg-black bg-opacity-60 z-50 hidden flex items-center justify-center"
        onclick="if(event.target===this)closeScheduleModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-lg mx-4 overflow-hidden flex flex-col" style="max-height:85vh" onclick="event.stopPropagation()">
            <!-- Modal Header (sticky) -->
            <div class="bg-gradient-to-r from-indigo-600 to-indigo-700 px-6 py-5 flex-shrink-0">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 bg-white bg-opacity-20 rounded-xl flex items-center justify-center">
                            <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z">
                                </path>
                            </svg>
                        </div>
                        <div>
                            <h2 class="text-base font-bold text-white">Generate Patrol Schedule</h2>
                            <p class="text-indigo-200 text-xs mt-0.5">Target: <strong class="text-white"><?= $monthName ?>
                                    <?= $year ?></strong></p>
                        </div>
                    </div>
                    <button onclick="closeScheduleModal()"
                        class="w-8 h-8 bg-white bg-opacity-20 hover:bg-opacity-30 rounded-lg flex items-center justify-center transition-colors">
                        <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12">
                            </path>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Modal Body (scrollable) -->
            <div class="px-6 py-5 flex-1 overflow-y-auto">
                <!-- Info banner -->
                <?php if ($hasExistingSchedule): ?>
                <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-4">
                    <div class="flex gap-3">
                        <svg class="w-5 h-5 text-amber-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path>
                        </svg>
                        <div class="text-xs text-amber-700">
                            <p><strong>Schedule already exists.</strong> Re-generating will only fill empty days; existing patrol assignments won't change.</p>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div class="bg-indigo-50 border border-indigo-200 rounded-xl p-4 mb-5">
                    <div class="flex gap-3">
                        <svg class="w-5 h-5 text-indigo-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor"
                            viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                        <div class="text-xs text-indigo-700 space-y-1">
                            <p><strong>How it works:</strong> The system analyzes incident history from the selected date
                                range to calculate zone risk scores, then automatically assigns tanods to patrol high-risk
                                zones more frequently.</p>
                            <p>✓ Finalized and past schedules are never overwritten<br>✓ Only future, non-finalized dates
                                will be scheduled<br>✓ Tanods are assigned by least workload first</p>
                        </div>
                    </div>
                </div>

                <!-- Risk rules (Weighted Scoring thresholds) -->
                <div class="grid grid-cols-3 gap-2 mb-5">
                    <div class="text-center p-3 bg-red-50 border border-red-200 rounded-xl">
                        <span
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-red-100 text-red-700 mb-1">High
                            Risk</span>
                        <p class="text-[10px] text-red-500 font-medium">Score ≥ 50 pts</p>
                        <p class="text-[10px] text-gray-500 mt-0.5">Patrol every day</p>
                    </div>
                    <div class="text-center p-3 bg-orange-50 border border-orange-200 rounded-xl">
                        <span
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-orange-100 text-orange-700 mb-1">Moderate
                            Risk</span>
                        <p class="text-[10px] text-orange-500 font-medium">Score 30–49 pts</p>
                        <p class="text-[10px] text-gray-500 mt-0.5">Patrol every 2 days</p>
                    </div>
                    <div class="text-center p-3 bg-green-50 border border-green-200 rounded-xl">
                        <span
                            class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold bg-green-100 text-green-700 mb-1">Low
                            Risk</span>
                        <p class="text-[10px] text-green-500 font-medium">Score < 30 pts</p>
                                <p class="text-[10px] text-gray-500 mt-0.5">Patrol every 3 days</p>
                    </div>
                </div>

                <!-- Date range pickers -->
                <div class="mb-5" id="scheduleModalInputs">
                    <label class="block text-sm font-semibold text-gray-700 mb-3">Incident Analysis Range</label>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">From Month</label>
                            <input type="month" id="scheduleFrom" value="<?= sprintf('%04d-%02d', $year, $month) ?>"
                                class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-500 mb-1">To Month</label>
                            <input type="month" id="scheduleTo"
                                value="<?= sprintf('%04d-%02d', $year, min(12, $month + 2)) ?>"
                                class="w-full px-3 py-2.5 border border-gray-300 rounded-xl text-sm focus:ring-2 focus:ring-indigo-500 outline-none">
                        </div>
                    </div>
                    <p class="text-xs text-gray-400 mt-2">Wider date ranges provide more accurate risk assessments. No limit
                        on how far back you can analyze.</p>
                </div>

                <!-- Result area (hidden until generation) -->
                <div id="scheduleResultArea" class="hidden">
                    <div id="scheduleResultContent" class="space-y-2"></div>
                </div>
            </div>

            <!-- Modal Footer (sticky) -->
            <div class="px-6 py-4 flex gap-3 flex-shrink-0 border-t border-gray-100 bg-white" id="scheduleModalFooter">
                <button id="btnGenerateSchedule" type="button" onclick="confirmAndGenerate()"
                    class="flex-1 inline-flex items-center justify-center gap-2 px-4 py-2.5 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 transition-colors shadow-sm">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                    </svg>
                    Generate Schedule
                </button>
                <button type="button" onclick="confirmAndClose()"
                    class="px-4 py-2.5 border border-gray-300 text-gray-600 rounded-xl text-sm hover:bg-gray-50 transition-colors">
                    Cancel
                </button>
            </div>
        </div>
    </div>

    <!-- PDF Preview Modal -->
    <?php if ($hasExistingSchedule): ?>
    <div id="pdfPreviewModal" class="fixed inset-0 bg-black bg-opacity-60 z-[9999] hidden flex items-center justify-center" onclick="if(event.target===this)closePdfPreviewModal()">
        <div class="bg-white rounded-2xl shadow-2xl w-full max-w-[95vw] mx-4 max-h-[92vh] flex flex-col overflow-hidden" onclick="event.stopPropagation()">
            <!-- Modal Header -->
            <div class="bg-gradient-to-r from-teal-600 to-teal-700 px-6 py-4 flex-shrink-0">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-3">
                        <div class="w-9 h-9 bg-white bg-opacity-20 rounded-xl flex items-center justify-center">
                            <svg class="w-5 h-5 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        </div>
                        <div>
                            <h2 class="text-base font-bold text-white">Schedule Preview</h2>
                            <p class="text-teal-200 text-xs mt-0.5"><?= $monthName ?> <?= $year ?> · Landscape PDF</p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <select id="pdfTanodFilter" onchange="buildPdfSchedule(this.value)" class="px-3 py-2 bg-white bg-opacity-20 text-white rounded-lg text-sm font-medium border border-white border-opacity-30 focus:outline-none focus:ring-2 focus:ring-white focus:ring-opacity-40 cursor-pointer" style="min-width:160px">
                            <option value="" style="color:#333">All Tanods</option>
                            <?php foreach ($tanods as $t): ?>
                                <option value="<?= $t['id'] ?>" style="color:#333"><?= h($t['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button id="btnDownloadPdf" onclick="downloadSchedulePdf()" class="inline-flex items-center gap-2 px-4 py-2 bg-white text-teal-700 rounded-lg text-sm font-semibold hover:bg-teal-50 transition-colors shadow-sm">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"></path></svg>
                            Download PDF
                        </button>
                        <button onclick="printScheduleDirectly()" class="inline-flex items-center gap-2 px-4 py-2 bg-white text-indigo-700 rounded-lg text-sm font-semibold hover:bg-indigo-50 transition-colors shadow-sm">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"></path></svg>
                            Direct Print
                        </button>
                        <button onclick="closePdfPreviewModal()" class="w-8 h-8 bg-white bg-opacity-20 hover:bg-opacity-30 rounded-lg flex items-center justify-center transition-colors">
                            <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path></svg>
                        </button>
                    </div>
                </div>
            </div>
            <!-- Modal Body: scrollable preview -->
            <div class="flex-1 overflow-auto p-6 bg-gray-100">
                <div class="bg-white rounded-lg shadow-md mx-auto" style="max-width:1200px; padding:20px;">
                    <div id="pdfPreviewContent" style="font-family:'Inter',sans-serif;">Loading preview...</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Hidden off-screen render area for PDF capture -->
    <div id="pdfRenderArea" style="position:absolute;left:-9999px;top:0;width:1400px;background:#fff;"></div>

    <!-- CDN: html2canvas + jsPDF -->
    <script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>

    <script>
    // ─── PDF Schedule Builder & Downloader ───
    const pdfMonthName = '<?= $monthName ?>';
    const pdfYear = <?= $year ?>;
    const pdfMonth = <?= $month ?>;
    const pdfDaysInMonth = <?= $daysInMonth ?>;
    const pdfFirstDayOfWeek = <?= $firstDayOfWeek ?>;
    const pdfBarangayName = '<?= addslashes($_SESSION['barangay_name'] ?? 'SmartTanod') ?>';
    const pdfBarangayLogoUrl = '<?= !empty($_SESSION['barangay_logo']) ? APP_URL . '/uploads/logos/' . $_SESSION['barangay_logo'] : '' ?>';

    function openPdfPreviewModal() {
        document.getElementById('pdfPreviewModal').classList.remove('hidden');
        buildPdfSchedule();
    }

    function closePdfPreviewModal() {
        document.getElementById('pdfPreviewModal').classList.add('hidden');
    }

    function buildPdfSchedule(filterTanodId) {
        filterTanodId = filterTanodId ? parseInt(filterTanodId) : 0;
        const filterTanodName = filterTanodId ? (tanodsList.find(t => t.id == filterTanodId) || {}).name || '' : '';
        const dayNames = ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'];
        const generatedDate = new Date().toLocaleDateString('en-US', { year:'numeric', month:'long', day:'numeric' });

        // ── Logo HTML
        let logoHtml = '';
        if (pdfBarangayLogoUrl) {
            logoHtml = `<img src="${pdfBarangayLogoUrl}" crossorigin="anonymous" style="width:70px;height:70px;object-fit:cover;border-radius:6px;border:1px solid #d1d5db;" alt="Logo">`;
        }

        // ── Letterhead
        let html = `
        <div style="display:flex;align-items:flex-start;gap:18px;margin-bottom:8px;">
            <div style="flex-shrink:0;">${logoHtml}</div>
            <div style="flex:1;">
                <div style="font-size:10px;color:#666;line-height:1.5;">
                    Republic of the Philippines<br>
                    Province of Quezon<br>
                    Municipality of Candelaria
                </div>
                <div style="font-size:16px;font-weight:700;color:#1f2937;margin-top:4px;">Barangay ${pdfBarangayName}</div>
                <div style="font-size:10px;color:#666;font-style:italic;">Office of the Punong Barangay</div>
            </div>
            <div style="text-align:right;font-size:11px;color:#666;">${generatedDate}</div>
        </div>
        <div style="border-top:2px solid #333;border-bottom:1px solid #333;padding:2px 0;margin-bottom:16px;"></div>
        <div style="text-align:center;margin-bottom:4px;">
            <div style="font-size:18px;font-weight:700;color:#111;letter-spacing:1px;">PATROL SCHEDULE</div>
            <div style="font-size:12px;color:#666;margin-top:2px;">${pdfMonthName} ${pdfYear}${filterTanodName ? ' — ' + filterTanodName : ''}</div>
        </div>
        `;

        // ── Calendar Table
        html += `<table style="width:100%;border-collapse:collapse;margin-top:12px;table-layout:fixed;">`;
        // Header row
        html += `<thead><tr>`;
        dayNames.forEach(d => {
            html += `<th style="background:#1e40af;color:#fff;font-size:10px;font-weight:600;text-align:center;padding:6px 4px;border:1px solid #b0b0b0;text-transform:uppercase;letter-spacing:0.5px;">${d}</th>`;
        });
        html += `</tr></thead><tbody>`;

        // Build calendar rows
        let cellIndex = 0;
        let html_row = '<tr>';

        // Empty leading cells
        for (let i = 0; i < pdfFirstDayOfWeek; i++) {
            html_row += `<td style="border:1px solid #d0d0d0;min-height:85px;vertical-align:top;padding:3px;background:#fafafa;"></td>`;
            cellIndex++;
        }

        for (let day = 1; day <= pdfDaysInMonth; day++) {
            const dateStr = `${String(pdfYear).padStart(4,'0')}-${String(pdfMonth).padStart(2,'0')}-${String(day).padStart(2,'0')}`;
            let dayPatrols = patrolsByDate[dateStr] || [];

            // Apply tanod filter if set
            if (filterTanodId) {
                dayPatrols = dayPatrols.filter(p => p.tanod_id == filterTanodId);
            }

            const isToday = dateStr === todayStr;

            let cellBg = '#fff';
            if (isToday) cellBg = '#eff6ff';

            let cellHtml = `<td style="border:1px solid #d0d0d0;min-height:90px;vertical-align:top;padding:4px 5px;background:${cellBg};word-break:break-word;">`;
            // Day number
            cellHtml += `<div style="font-size:11px;font-weight:700;color:${isToday ? '#2563eb' : '#374151'};margin-bottom:3px;">${day}</div>`;

            // Patrol entries (show up to 3, then +N more)
            const maxShow = 3;
            dayPatrols.slice(0, maxShow).forEach(p => {
                let riskBg = '#eff6ff'; let riskColor = '#1e40af'; let riskBorder = '#bfdbfe';
                const risk = p.zone_risk || '';
                if (risk === 'high') { riskBg = '#fef2f2'; riskColor = '#b91c1c'; riskBorder = '#fecaca'; }
                else if (risk === 'moderate') { riskBg = '#fff7ed'; riskColor = '#c2410c'; riskBorder = '#fed7aa'; }
                else if (risk === 'low') { riskBg = '#f0fdf4'; riskColor = '#15803d'; riskBorder = '#bbf7d0'; }

                const tanodName = p.tanod_name || 'TBD';
                const zoneName = p.zone_name || '?';
                const timeStr = formatTime12h(p.start_time);
                const finIcon = p.finalized == 1 ? '🔒 ' : '';

                cellHtml += `<div style="font-size:8px;line-height:1.4;padding:2px 4px;margin-bottom:2px;background:${riskBg};color:${riskColor};border:1px solid ${riskBorder};border-radius:2px;overflow:hidden;text-overflow:ellipsis;max-width:100%;word-break:break-word;">${finIcon}<b>${tanodName}</b> - ${zoneName} <span style="opacity:0.7;">${timeStr}</span></div>`;
            });
            if (dayPatrols.length > maxShow) {
                cellHtml += `<div style="font-size:8px;color:#6b7280;">+${dayPatrols.length - maxShow} more</div>`;
            }

            cellHtml += `</td>`;
            html_row += cellHtml;
            cellIndex++;

            // End of week row
            if (cellIndex % 7 === 0) {
                html_row += '</tr>';
                html += html_row;
                html_row = '<tr>';
            }
        }

        // Trailing empty cells
        if (cellIndex % 7 !== 0) {
            const remaining = 7 - (cellIndex % 7);
            for (let i = 0; i < remaining; i++) {
                html_row += `<td style="border:1px solid #d0d0d0;min-height:85px;vertical-align:top;padding:3px;background:#fafafa;"></td>`;
            }
            html_row += '</tr>';
            html += html_row;
        }

        html += `</tbody></table>`;

        // ── Legend
        html += `
        <div style="margin-top:10px;display:flex;gap:16px;align-items:center;font-size:9px;color:#555;">
            <span style="font-weight:600;margin-right:4px;">Legend:</span>
            <span style="display:inline-flex;align-items:center;gap:3px;"><span style="width:10px;height:10px;background:#fef2f2;border:1px solid #fecaca;border-radius:2px;"></span> High Risk</span>
            <span style="display:inline-flex;align-items:center;gap:3px;"><span style="width:10px;height:10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:2px;"></span> Moderate Risk</span>
            <span style="display:inline-flex;align-items:center;gap:3px;"><span style="width:10px;height:10px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:2px;"></span> Low Risk</span>
            <span style="display:inline-flex;align-items:center;gap:3px;">🔒 Finalized</span>
        </div>`;

        // ── Footer
        html += `
        <div style="margin-top:14px;padding-top:8px;border-top:1px solid #ddd;text-align:center;font-size:9px;color:#aaa;">
            Generated by SmartTanod &mdash; Barangay Incident Monitoring System &middot; ${new Date().getFullYear()}
        </div>`;

        // Render into both preview and offscreen area
        document.getElementById('pdfPreviewContent').innerHTML = html;
        document.getElementById('pdfRenderArea').innerHTML = html;
    }

    function downloadSchedulePdf() {
        const btn = document.getElementById('btnDownloadPdf');
        const origHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<svg class="w-4 h-4 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path></svg> Generating...';

        const renderArea = document.getElementById('pdfRenderArea');
        // Ensure render area is visible for capture
        renderArea.style.position = 'absolute';
        renderArea.style.left = '-9999px';
        renderArea.style.top = '0';
        renderArea.style.width = '1400px';
        renderArea.style.padding = '40px';
        renderArea.style.background = '#fff';

        html2canvas(renderArea, {
            scale: 2,
            useCORS: true,
            allowTaint: true,
            backgroundColor: '#ffffff',
            logging: false,
            width: 1400,
            windowWidth: 1400
        }).then(canvas => {
            const { jsPDF } = window.jspdf;
            // Landscape A4: 297mm x 210mm
            const pdf = new jsPDF({ orientation: 'landscape', unit: 'mm', format: 'a4' });

            const pageWidth = 297;
            const pageHeight = 210;
            const margin = 8;
            const contentWidth = pageWidth - (margin * 2);
            const contentHeight = pageHeight - (margin * 2);

            const imgWidth = canvas.width;
            const imgHeight = canvas.height;
            const ratio = Math.min(contentWidth / imgWidth, contentHeight / imgHeight);
            const scaledWidth = imgWidth * ratio;
            const scaledHeight = imgHeight * ratio;

            // Center on page
            const x = margin + (contentWidth - scaledWidth) / 2;
            const y = margin;

            const imgData = canvas.toDataURL('image/png', 1.0);
            pdf.addImage(imgData, 'PNG', x, y, scaledWidth, scaledHeight);

            const filename = `SmartTanod_Patrol_Schedule_${pdfMonthName}_${pdfYear}.pdf`;
            pdf.save(filename);

            btn.disabled = false;
            btn.innerHTML = origHtml;
        }).catch(err => {
            console.error('PDF generation failed:', err);
            alert('Failed to generate PDF. Please try again.');
            btn.disabled = false;
            btn.innerHTML = origHtml;
        });
    }
    function printScheduleDirectly() {
        const content = document.getElementById('pdfPreviewContent').innerHTML;
        // Use hidden iframe for printing (no popup blockers)
        let frame = document.getElementById('smarttanod-patrol-print-frame');
        if (!frame) {
            frame = document.createElement('iframe');
            frame.id = 'smarttanod-patrol-print-frame';
            frame.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:0;height:0;border:none;';
            document.body.appendChild(frame);
        }
        const doc = frame.contentDocument || frame.contentWindow.document;
        doc.open();
        doc.write('<!DOCTYPE html><html><head><title>SmartTanod - Patrol Schedule</title>');
        doc.write('<style>');
        doc.write('@page { size: landscape; margin: 0.4in; }');
        doc.write('body { margin: 0; padding: 20px 30px; font-family: "Inter", "Segoe UI", sans-serif; color: #111; }');
        doc.write('* { box-sizing: border-box; }');
        doc.write('table { border-collapse: collapse; width: 100%; table-layout: fixed; }');
        doc.write('td, th { border: 1px solid #d0d0d0; padding: 4px 5px; vertical-align: top; word-break: break-word; }');
        doc.write('img { max-width: 70px; max-height: 70px; }');
        doc.write('@media print { body { padding: 0; -webkit-print-color-adjust: exact; print-color-adjust: exact; } }');
        doc.write('</style>');
        doc.write('</head><body>');
        doc.write(content);
        doc.write('</body></html>');
        doc.close();
        // Wait for images then print
        const imgs = doc.querySelectorAll('img');
        let loaded = 0;
        const total = imgs.length;
        function tryPrint() {
            loaded++;
            if (loaded >= total) { setTimeout(function() { frame.contentWindow.print(); }, 200); }
        }
        if (total === 0) {
            setTimeout(function() { frame.contentWindow.print(); }, 200);
        } else {
            imgs.forEach(function(img) {
                if (img.complete) { tryPrint(); }
                else { img.onload = tryPrint; img.onerror = tryPrint; }
            });
        }
    }
    </script>
    <?php endif; ?>

<?php endif; ?>

<?php require_once dirname(__DIR__) . '/includes/footer.php'; ?>