<?php
/**
 * SmartTanod - Change Password (Forced)
 * Shown when a user's password reset was approved by the Super Admin.
 * After setting a new password, the account goes back to 'pending' status
 * and requires Super Admin re-approval.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

// Must have the temp session flag from login
if (empty($_SESSION['must_change_password']) || empty($_SESSION['temp_user_id'])) {
    redirect('index.php');
}

$tempUserId = $_SESSION['temp_user_id'];
$error = '';
$success = '';

// Fetch user info for display
$stmt = $pdo->prepare("SELECT name, email FROM users WHERE id = ?");
$stmt->execute([$tempUserId]);
$user = $stmt->fetch();

if (!$user) {
    session_destroy();
    redirect('index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRFToken($_POST['csrf_token'] ?? '');

    $password = $_POST['password'] ?? '';
    $confirm  = $_POST['confirm_password'] ?? '';

    if (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        // Update password
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        $pdo->prepare(
            "UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?"
        )->execute([$hashedPassword, $tempUserId]);

        // Clear the session
        session_destroy();

        $success = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Set New Password - SmartTanod</title>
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
            <h1 class="text-2xl font-bold text-gray-800">Set New Password</h1>
            <p class="text-gray-500 text-sm mt-1">Your password reset was approved</p>
        </div>

        <?php if ($success): ?>
        <div class="mb-4 px-4 py-4 rounded-lg bg-green-50 border border-green-200 text-green-700 text-sm">
            <div class="flex items-start gap-3">
                <div class="w-8 h-8 bg-green-100 rounded-full flex items-center justify-center flex-shrink-0">
                    <svg class="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                </div>
                <div>
                    <p class="font-semibold mb-1">Password changed successfully!</p>
                    <p class="text-xs text-green-600">You can now log in with your new password.</p>
                </div>
            </div>
        </div>
        <div class="text-center mt-4">
            <a href="<?= APP_URL ?>/index.php" class="inline-flex items-center gap-2 px-6 py-2.5 bg-gradient-to-r from-blue-600 to-blue-700 text-white rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Go to Login
            </a>
        </div>
        <?php else: ?>

        <?php if ($error): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm"><?= h($error) ?></div>
        <?php endif; ?>

        <!-- User info banner -->
        <div class="mb-5 px-4 py-3 rounded-lg bg-blue-50 border border-blue-200 text-blue-700 text-xs">
            <div class="flex items-start gap-2">
                <svg class="w-4 h-4 text-blue-500 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <div>
                    <p>Logged in as <strong><?= h($user['email']) ?></strong></p>
                    <p class="mt-1">Please set a new password to continue using the system.</p>
                </div>
            </div>
        </div>

        <form method="POST">
            <?= csrfField() ?>

            <div class="mb-4">
                <label for="password" class="block text-sm font-medium text-gray-700 mb-1.5">New Password</label>
                <div class="relative">
                    <input type="password" id="password" name="password" required minlength="6"
                        class="w-full px-4 py-2.5 pr-10 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="Min. 6 characters" oninput="updateStrength(this.value)">
                    <button type="button" onclick="togglePasswordVisibility('password', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 transition-colors" tabindex="-1">
                        <svg class="w-4 h-4 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        <svg class="w-4 h-4 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.542-7a9.97 9.97 0 012.345-3.951m3.07-2.37A9.956 9.956 0 0112 5c4.478 0 8.268 2.943 9.542 7a10.025 10.025 0 01-4.132 5.411M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3l18 18"/></svg>
                    </button>
                </div>
                <!-- Password Strength Indicator -->
                <div class="mt-2">
                    <div class="flex gap-1 mb-1">
                        <div id="str-bar-1" class="h-1 flex-1 rounded-full bg-gray-200 transition-all duration-300"></div>
                        <div id="str-bar-2" class="h-1 flex-1 rounded-full bg-gray-200 transition-all duration-300"></div>
                        <div id="str-bar-3" class="h-1 flex-1 rounded-full bg-gray-200 transition-all duration-300"></div>
                        <div id="str-bar-4" class="h-1 flex-1 rounded-full bg-gray-200 transition-all duration-300"></div>
                    </div>
                    <p id="str-label" class="text-xs text-gray-400 transition-all"></p>
                </div>
            </div>

            <div class="mb-6">
                <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-1.5">Confirm Password</label>
                <div class="relative">
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="6"
                        class="w-full px-4 py-2.5 pr-10 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="••••••••">
                    <button type="button" onclick="togglePasswordVisibility('confirm_password', this)" class="absolute right-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 transition-colors" tabindex="-1">
                        <svg class="w-4 h-4 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                        <svg class="w-4 h-4 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.542-7a9.97 9.97 0 012.345-3.951m3.07-2.37A9.956 9.956 0 0112 5c4.478 0 8.268 2.943 9.542 7a10.025 10.025 0 01-4.132 5.411M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3l18 18"/></svg>
                    </button>
                </div>
            </div>

            <button type="submit"
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Set New Password
            </button>
        </form>

        <script>
        function togglePasswordVisibility(inputId, btn) {
            const input = document.getElementById(inputId);
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.querySelector('.eye-show').classList.toggle('hidden', !isPassword);
            btn.querySelector('.eye-hide').classList.toggle('hidden', isPassword);
        }
        function updateStrength(pw) {
            let score = 0;
            if (pw.length >= 6) score++;
            if (pw.length >= 8 && /[A-Z]/.test(pw)) score++;
            if (/[0-9]/.test(pw)) score++;
            if (/[^A-Za-z0-9]/.test(pw)) score++;
            const colors = ['', '#ef4444', '#f59e0b', '#22c55e', '#059669'];
            const labels = ['', 'Weak', 'Fair', 'Good', 'Strong'];
            for (let i = 1; i <= 4; i++) {
                const bar = document.getElementById('str-bar-' + i);
                bar.style.backgroundColor = i <= score ? colors[score] : '#e5e7eb';
            }
            const label = document.getElementById('str-label');
            label.textContent = score > 0 ? labels[score] : '';
            label.style.color = colors[score] || '#9ca3af';
        }
        </script>
        <?php endif; ?>
    </div>
</body>
</html>
