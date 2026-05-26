<?php
/**
 * SmartTanod - Forgot Password
 * Clerk users: sends approval request to Barangay Admin → OTP email flow
 * Other users: sends approval request to Super Admin → must_change_password on login
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

if (isLoggedIn()) {
    redirect('dashboard.php');
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRFToken($_POST['csrf_token'] ?? '');

    // Handle new password submission
    if (isset($_POST['new_password']) && isset($_SESSION['reset_authorized_user_id'])) {
        $newPassword = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $userId = $_SESSION['reset_authorized_user_id'];

        if (strlen($newPassword) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'Passwords do not match.';
        } else {
            $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?")->execute([$hashed, $userId]);
            $pdo->prepare("DELETE FROM approval_requests WHERE entity_type = 'password_reset' AND entity_id = ?")->execute([$userId]);
            
            unset($_SESSION['reset_authorized_user_id']);
            setFlash('success', 'Your password has been reset successfully. You can now log in.');
            redirect('index.php');
        }
    } 
    // Handle email submission
    elseif (isset($_POST['email'])) {
        $email = trim($_POST['email'] ?? '');

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $stmt = $pdo->prepare("SELECT id, name, role, barangay_id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user) {
                // Check if there's already a password reset request
                $existCheck = $pdo->prepare(
                    "SELECT id, status FROM approval_requests 
                     WHERE entity_type = 'password_reset' AND entity_id = ?"
                );
                $existCheck->execute([$user['id']]);
                $request = $existCheck->fetch();

                if ($request) {
                    if ($request['status'] === 'approved') {
                        // Request is approved! Allow reset
                        $_SESSION['reset_authorized_user_id'] = $user['id'];
                        $success = "Your request is approved! Please enter a new password below.";
                    } elseif ($request['status'] === 'pending') {
                        $approver = ($user['role'] === 'clerk') ? 'Barangay Admin' : 'Super Admin';
                        $success = "A password reset request is already pending. Please wait for the {$approver} to approve it.";
                    } else { // rejected or other
                        // allow to request again by deleting the old one
                        $pdo->prepare("DELETE FROM approval_requests WHERE id = ?")->execute([$request['id']]);
                        $error = 'Your previous request was rejected. Please submit a new one if needed.';
                    }
                } else {
                    // Create an approval request
                    $requestData = json_encode([
                        'user_id'    => $user['id'],
                        'user_name'  => $user['name'],
                        'user_email' => $email,
                        'user_role'  => $user['role'],
                        'reason'     => 'User requested password reset via forgot password form.',
                    ]);

                    $pdo->prepare(
                        "INSERT INTO approval_requests (entity_type, entity_id, action, request_data, requested_by, barangay_id, status, created_at)
                         VALUES ('password_reset', ?, 'create', ?, ?, ?, 'pending', NOW())"
                    )->execute([
                        $user['id'],
                        $requestData,
                        $user['id'],
                        $user['barangay_id']
                    ]);

                    if ($user['role'] === 'clerk') {
                        $success = 'Your password reset request has been sent to the Barangay Admin for approval. Check back here once approved to set a new password.';
                    } else {
                        $success = 'Your password reset request has been sent to the Super Admin for approval. Once approved, you will be able to set a new password on your next login.';
                    }
                }
            } else {
                // Don't reveal if email exists or not
                $success = 'If that email is registered, a password reset request has been submitted for approval.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forgot Password - SmartTanod</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; }
        .login-bg { background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 50%, #1e40af 100%); }
        .glass-card { background: rgba(255,255,255,0.95); backdrop-filter: blur(20px); }
        .float-animation { animation: float 6s ease-in-out infinite; }
        @keyframes float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-10px); } }
    </style>
</head>
<body class="login-bg min-h-screen flex items-center justify-center px-4">
    <div class="absolute inset-0 overflow-hidden">
        <div class="absolute -top-40 -right-40 w-80 h-80 bg-blue-500 opacity-10 rounded-full blur-3xl"></div>
        <div class="absolute -bottom-40 -left-40 w-80 h-80 bg-indigo-500 opacity-10 rounded-full blur-3xl"></div>
    </div>

    <div class="glass-card rounded-2xl shadow-2xl p-8 w-full max-w-md relative z-10">
        <div class="text-center mb-8">
            <img src="<?= APP_URL ?>/uploads/logos/smarttanod_logo.jpg" alt="SmartTanod Logo"
                class="w-20 h-20 rounded-full mx-auto mb-4 shadow-lg shadow-blue-200 float-animation object-cover border-2 border-white">
            <h1 class="text-2xl font-bold text-gray-800">Forgot Password</h1>
            <p class="text-gray-500 text-sm mt-1">Request a password reset</p>
        </div>

        <?php if ($error): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-green-50 border border-green-200 text-green-700 text-sm">
            <div class="flex items-start gap-2">
                <svg class="w-5 h-5 text-green-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <span><?= h($success) ?></span>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!$success): ?>
        <!-- Visual Workflow Diagram -->
        <div class="mb-5 px-4 py-4 rounded-xl bg-gradient-to-b from-blue-50 to-indigo-50 border border-blue-200">
            <p class="text-xs font-semibold text-blue-800 mb-3 flex items-center gap-1.5">
                <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                How it works
            </p>
            <div class="flex items-center justify-between gap-1">
                <!-- Step 1 -->
                <div class="flex flex-col items-center text-center flex-1">
                    <div class="w-8 h-8 bg-blue-600 rounded-full flex items-center justify-center mb-1 shadow-sm">
                        <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12a4 4 0 10-8 0 4 4 0 008 0zm0 0v1.5a2.5 2.5 0 005 0V12a9 9 0 10-9 9m4.5-1.206a8.959 8.959 0 01-4.5 1.207"/></svg>
                    </div>
                    <p class="text-[10px] font-medium text-gray-700 leading-tight">Submit<br>Request</p>
                </div>
                <svg class="w-4 h-4 text-blue-300 flex-shrink-0 mt-[-12px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                <!-- Step 2 -->
                <div class="flex flex-col items-center text-center flex-1">
                    <div class="w-8 h-8 bg-amber-500 rounded-full flex items-center justify-center mb-1 shadow-sm">
                        <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <p class="text-[10px] font-medium text-gray-700 leading-tight">Admin<br>Approval</p>
                </div>
                <svg class="w-4 h-4 text-blue-300 flex-shrink-0 mt-[-12px]" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                <!-- Step 3 -->
                <div class="flex flex-col items-center text-center flex-1">
                    <div class="w-8 h-8 bg-emerald-500 rounded-full flex items-center justify-center mb-1 shadow-sm">
                        <svg class="w-4 h-4 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
                    </div>
                    <p class="text-[10px] font-medium text-gray-700 leading-tight">Set New<br>Password</p>
                </div>
            </div>
            <p class="text-[10px] text-gray-500 mt-2.5 text-center">Clerks → Admin approval → Set Password · Others → Reset on login</p>
        </div>
        <?php endif; ?>

        <?php if (!isset($_SESSION['reset_authorized_user_id'])): ?>
        <form method="POST">
            <?= csrfField() ?>

            <div class="mb-6">
                <label for="email" class="block text-sm font-medium text-gray-700 mb-1.5">Email Address</label>
                <div class="relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                        <svg class="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 12a4 4 0 10-8 0 4 4 0 008 0zm0 0v1.5a2.5 2.5 0 005 0V12a9 9 0 10-9 9m4.5-1.206a8.959 8.959 0 01-4.5 1.207"></path></svg>
                    </div>
                    <input type="email" id="email" name="email" required
                        class="w-full pl-10 pr-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="you@example.com" value="<?= h($_POST['email'] ?? '') ?>">
                </div>
            </div>

            <button type="submit"
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Check Request Status
            </button>
        </form>
        <?php else: ?>
        <form method="POST" class="mt-4">
            <?= csrfField() ?>
            <div class="space-y-4 mb-6">
                <div>
                    <label for="new_password" class="block text-sm font-medium text-gray-700 mb-1.5">New Password</label>
                    <input type="password" id="new_password" name="new_password" required minlength="8"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="Enter new password">
                </div>
                <div>
                    <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-1.5">Confirm Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="8"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="Confirm new password">
                </div>
            </div>
            <button type="submit"
                class="w-full bg-gradient-to-r from-emerald-500 to-emerald-600 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-emerald-600 hover:to-emerald-700 transition-all shadow-lg shadow-emerald-200">
                Save New Password
            </button>
        </form>
        <?php endif; ?>

        <div class="mt-4 text-center">
            <p class="text-sm text-gray-500">Remember your password?
                <a href="<?= APP_URL ?>/index.php" class="text-blue-600 font-medium hover:text-blue-700">Sign In</a>
            </p>
        </div>
    </div>
</body>
</html>
