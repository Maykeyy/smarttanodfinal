<?php
/**
 * SmartTanod - OTP Verification & Password Reset
 * Multi-step flow: Enter Email → Enter OTP → Set New Password
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

if (isLoggedIn()) {
    redirect('dashboard.php');
}

// Redirect all users to forgot_password.php since the OTP flow has been removed
setFlash('info', 'The password reset process has been simplified. Please request a new password here.');
redirect('auth/forgot_password.php');

$step = 'email'; // email | otp | password
$error = '';
$success = '';
$userEmail = '';
$userName = '';
$otpExpiry = '';

// Step 1: Email submission — check for valid approved OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['check_email'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $email = trim($_POST['email'] ?? '');

    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        // Check if user exists and has a valid OTP
        $stmt = $pdo->prepare(
            "SELECT o.*, u.name, u.email 
             FROM password_reset_otps o
             JOIN users u ON o.user_id = u.id
             WHERE u.email = ? AND o.verified = 0 AND o.expires_at > NOW()
             ORDER BY o.created_at DESC LIMIT 1"
        );
        $stmt->execute([$email]);
        $otpRecord = $stmt->fetch();

        if ($otpRecord) {
            $step = 'otp';
            $userEmail = $otpRecord['email'];
            $userName = $otpRecord['name'];
            $otpExpiry = $otpRecord['expires_at'];
        } else {
            $error = 'No valid OTP found for this email. Please request a password reset first and wait for admin approval.';
        }
    }
}

// Step 2: OTP verification
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['verify_otp'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $otpInput = trim($_POST['otp_code'] ?? '');

    if (empty($otpInput) || strlen($otpInput) !== 6) {
        $error = 'Please enter a valid 6-digit OTP code.';
        $step = 'otp';
        $userEmail = $email;
    } else {
        $stmt = $pdo->prepare(
            "SELECT o.*, u.name, u.email 
             FROM password_reset_otps o
             JOIN users u ON o.user_id = u.id
             WHERE u.email = ? AND o.otp_code = ? AND o.verified = 0 AND o.expires_at > NOW()
             ORDER BY o.created_at DESC LIMIT 1"
        );
        $stmt->execute([$email, $otpInput]);
        $otpRecord = $stmt->fetch();

        if ($otpRecord) {
            // Mark OTP as verified
            $pdo->prepare("UPDATE password_reset_otps SET verified = 1 WHERE id = ?")->execute([$otpRecord['id']]);
            $step = 'password';
            $userEmail = $otpRecord['email'];
            $userName = $otpRecord['name'];
        } else {
            $error = 'Invalid or expired OTP code. Please try again.';
            $step = 'otp';
            $userEmail = $email;
            // Fetch name for display
            $uStmt = $pdo->prepare("SELECT name FROM users WHERE email = ?");
            $uStmt->execute([$email]);
            $uRow = $uStmt->fetch();
            $userName = $uRow['name'] ?? '';
        }
    }
}

// Step 3: Set new password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['set_password'])) {
    validateCSRFToken($_POST['csrf_token'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters.';
        $step = 'password';
        $userEmail = $email;
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
        $step = 'password';
        $userEmail = $email;
    } else {
        // Verify that OTP was verified for this user
        $stmt = $pdo->prepare(
            "SELECT o.*, u.id as uid
             FROM password_reset_otps o
             JOIN users u ON o.user_id = u.id
             WHERE u.email = ? AND o.verified = 1
             ORDER BY o.created_at DESC LIMIT 1"
        );
        $stmt->execute([$email]);
        $otpRecord = $stmt->fetch();

        if ($otpRecord) {
            // Update password — NO pending status change, user can login immediately
            $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?")
                ->execute([$hashedPassword, $otpRecord['uid']]);

            // Clean up: delete all OTPs for this user
            $pdo->prepare("DELETE FROM password_reset_otps WHERE user_id = ?")->execute([$otpRecord['uid']]);

            // Mark approval request as completed
            if ($otpRecord['approval_request_id']) {
                $pdo->prepare("UPDATE approval_requests SET status = 'approved', reviewed_at = NOW() WHERE id = ? AND status != 'approved'")
                    ->execute([$otpRecord['approval_request_id']]);
            }

            $step = 'done';
            $success = 'Your password has been reset successfully! You can now log in with your new password.';
        } else {
            $error = 'OTP verification expired. Please request a new password reset.';
            $step = 'email';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify OTP - SmartTanod</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; }
        .login-bg { background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 50%, #1e40af 100%); }
        .glass-card { background: rgba(255,255,255,0.95); backdrop-filter: blur(20px); }
        .float-animation { animation: float 6s ease-in-out infinite; }
        @keyframes float { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-10px); } }
        .otp-input {
            width: 48px; height: 56px;
            text-align: center; font-size: 24px; font-weight: 700;
            border: 2px solid #d1d5db; border-radius: 12px;
            outline: none; transition: all 0.2s;
        }
        .otp-input:focus { border-color: #3b82f6; box-shadow: 0 0 0 3px rgba(59,130,246,0.15); }
        .step-dot { width: 10px; height: 10px; border-radius: 50%; transition: all 0.3s; }
        .step-dot.active { background: #3b82f6; transform: scale(1.3); }
        .step-dot.done { background: #22c55e; }
        .step-dot.pending { background: #d1d5db; }
    </style>
</head>
<body class="login-bg min-h-screen flex items-center justify-center px-4">
    <div class="absolute inset-0 overflow-hidden">
        <div class="absolute -top-40 -right-40 w-80 h-80 bg-blue-500 opacity-10 rounded-full blur-3xl"></div>
        <div class="absolute -bottom-40 -left-40 w-80 h-80 bg-indigo-500 opacity-10 rounded-full blur-3xl"></div>
    </div>

    <div class="glass-card rounded-2xl shadow-2xl p-8 w-full max-w-md relative z-10">
        <!-- Logo -->
        <div class="text-center mb-6">
            <img src="<?= APP_URL ?>/uploads/logos/smarttanod_logo.jpg" alt="SmartTanod Logo"
                class="w-20 h-20 rounded-full mx-auto mb-4 shadow-lg shadow-blue-200 float-animation object-cover border-2 border-white">
        </div>

        <!-- Step Indicator -->
        <?php if ($step !== 'done'): ?>
        <div class="flex items-center justify-center gap-3 mb-6">
            <div class="step-dot <?= $step === 'email' ? 'active' : 'done' ?>"></div>
            <div class="w-8 h-0.5 <?= in_array($step, ['otp','password']) ? 'bg-blue-400' : 'bg-gray-200' ?>"></div>
            <div class="step-dot <?= $step === 'otp' ? 'active' : ($step === 'password' ? 'done' : 'pending') ?>"></div>
            <div class="w-8 h-0.5 <?= $step === 'password' ? 'bg-blue-400' : 'bg-gray-200' ?>"></div>
            <div class="step-dot <?= $step === 'password' ? 'active' : 'pending' ?>"></div>
        </div>
        <?php endif; ?>

        <?php if ($error): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm"><?= h($error) ?></div>
        <?php endif; ?>

        <!-- ========== STEP: EMAIL ========== -->
        <?php if ($step === 'email'): ?>
        <div class="text-center mb-6">
            <h1 class="text-2xl font-bold text-gray-800">Verify OTP</h1>
            <p class="text-gray-500 text-sm mt-1">Enter your email to start</p>
        </div>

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
            <button type="submit" name="check_email" value="1"
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Continue
            </button>
        </form>
        <?php endif; ?>

        <!-- ========== STEP: OTP ========== -->
        <?php if ($step === 'otp'): ?>
        <div class="text-center mb-6">
            <h1 class="text-2xl font-bold text-gray-800">Enter OTP Code</h1>
            <p class="text-gray-500 text-sm mt-1">Check your email for the 6-digit code</p>
        </div>

        <?php if ($userEmail): ?>
        <div class="mb-4 px-3 py-2.5 rounded-lg bg-blue-50 border border-blue-100 text-xs text-blue-700 text-center">
            OTP sent to <strong><?= h($userEmail) ?></strong>
        </div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="email" value="<?= h($userEmail) ?>">

            <div class="flex justify-center gap-2 mb-6" id="otpContainer">
                <input type="text" maxlength="1" class="otp-input" data-index="0" inputmode="numeric" pattern="[0-9]" autofocus>
                <input type="text" maxlength="1" class="otp-input" data-index="1" inputmode="numeric" pattern="[0-9]">
                <input type="text" maxlength="1" class="otp-input" data-index="2" inputmode="numeric" pattern="[0-9]">
                <input type="text" maxlength="1" class="otp-input" data-index="3" inputmode="numeric" pattern="[0-9]">
                <input type="text" maxlength="1" class="otp-input" data-index="4" inputmode="numeric" pattern="[0-9]">
                <input type="text" maxlength="1" class="otp-input" data-index="5" inputmode="numeric" pattern="[0-9]">
            </div>
            <input type="hidden" name="otp_code" id="otpHidden">

            <?php if ($otpExpiry): ?>
            <p class="text-xs text-gray-400 text-center mb-4" id="expiryTimer" data-expiry="<?= h($otpExpiry) ?>">
                Code expires in <span id="countdown" class="font-semibold text-amber-600"></span>
            </p>
            <?php endif; ?>

            <button type="submit" name="verify_otp" value="1" id="verifyBtn"
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Verify OTP
            </button>
        </form>

        <script>
        (function() {
            const inputs = document.querySelectorAll('.otp-input');
            const hidden = document.getElementById('otpHidden');
            const form = document.querySelector('form');

            function updateHidden() {
                hidden.value = Array.from(inputs).map(i => i.value).join('');
            }

            inputs.forEach((input, idx) => {
                input.addEventListener('input', (e) => {
                    const val = e.target.value.replace(/[^0-9]/g, '');
                    e.target.value = val;
                    if (val && idx < inputs.length - 1) inputs[idx + 1].focus();
                    updateHidden();
                });
                input.addEventListener('keydown', (e) => {
                    if (e.key === 'Backspace' && !e.target.value && idx > 0) {
                        inputs[idx - 1].focus();
                        inputs[idx - 1].value = '';
                        updateHidden();
                    }
                });
                input.addEventListener('paste', (e) => {
                    e.preventDefault();
                    const data = (e.clipboardData || window.clipboardData).getData('text').replace(/[^0-9]/g, '').slice(0, 6);
                    data.split('').forEach((ch, i) => { if (inputs[i]) inputs[i].value = ch; });
                    if (data.length > 0) inputs[Math.min(data.length, inputs.length - 1)].focus();
                    updateHidden();
                });
            });

            // Countdown timer
            const timerEl = document.getElementById('expiryTimer');
            if (timerEl) {
                const expiry = new Date(timerEl.dataset.expiry).getTime();
                const countdownEl = document.getElementById('countdown');
                function tick() {
                    const now = Date.now();
                    const diff = Math.max(0, Math.floor((expiry - now) / 1000));
                    const min = Math.floor(diff / 60);
                    const sec = diff % 60;
                    countdownEl.textContent = min + ':' + String(sec).padStart(2, '0');
                    if (diff <= 0) {
                        countdownEl.textContent = 'Expired';
                        countdownEl.className = 'font-semibold text-red-600';
                        document.getElementById('verifyBtn').disabled = true;
                        document.getElementById('verifyBtn').classList.add('opacity-50');
                    } else {
                        requestAnimationFrame(() => setTimeout(tick, 1000));
                    }
                }
                tick();
            }
        })();
        </script>
        <?php endif; ?>

        <!-- ========== STEP: PASSWORD ========== -->
        <?php if ($step === 'password'): ?>
        <div class="text-center mb-6">
            <h1 class="text-2xl font-bold text-gray-800">Set New Password</h1>
            <p class="text-gray-500 text-sm mt-1">OTP verified! Create your new password</p>
        </div>

        <div class="mb-4 px-3 py-2.5 rounded-lg bg-green-50 border border-green-100 text-xs text-green-700">
            <div class="flex items-center gap-2">
                <svg class="w-4 h-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                <span>OTP verified for <strong><?= h($userEmail) ?></strong></span>
            </div>
        </div>

        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="email" value="<?= h($userEmail) ?>">

            <div class="mb-4">
                <label for="password" class="block text-sm font-medium text-gray-700 mb-1.5">New Password</label>
                <div class="relative">
                    <input type="password" id="password" name="password" required minlength="6"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm pr-10"
                        placeholder="Min. 6 characters">
                    <button type="button" onclick="togglePw('password', this)" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600">
                        <svg class="w-5 h-5 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        <svg class="w-5 h-5 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path></svg>
                    </button>
                </div>
            </div>

            <div class="mb-6">
                <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-1.5">Confirm Password</label>
                <div class="relative">
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="6"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm pr-10"
                        placeholder="••••••••">
                    <button type="button" onclick="togglePw('confirm_password', this)" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600">
                        <svg class="w-5 h-5 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        <svg class="w-5 h-5 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path></svg>
                    </button>
                </div>
            </div>

            <button type="submit" name="set_password" value="1"
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
                Set New Password
            </button>
        </form>

        <script>
        function togglePw(id, btn) {
            const inp = document.getElementById(id);
            const show = btn.querySelector('.eye-show');
            const hide = btn.querySelector('.eye-hide');
            if (inp.type === 'password') { inp.type = 'text'; show.classList.add('hidden'); hide.classList.remove('hidden'); }
            else { inp.type = 'password'; show.classList.remove('hidden'); hide.classList.add('hidden'); }
        }
        </script>
        <?php endif; ?>

        <!-- ========== STEP: DONE ========== -->
        <?php if ($step === 'done'): ?>
        <div class="text-center mb-6">
            <div class="w-16 h-16 bg-green-100 rounded-full flex items-center justify-center mx-auto mb-4">
                <svg class="w-8 h-8 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
            </div>
            <h1 class="text-2xl font-bold text-gray-800">Password Reset</h1>
            <p class="text-gray-500 text-sm mt-1">Successfully completed</p>
        </div>

        <div class="mb-6 px-4 py-3 rounded-lg bg-green-50 border border-green-200 text-green-700 text-sm">
            <?= h($success) ?>
        </div>

        <a href="<?= APP_URL ?>/index.php"
            class="block w-full text-center bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200">
            Go to Login
        </a>
        <?php endif; ?>

        <!-- Back to login (except on done step) -->
        <?php if ($step !== 'done'): ?>
        <div class="mt-6 text-center">
            <p class="text-sm text-gray-500">Remember your password?
                <a href="<?= APP_URL ?>/index.php" class="text-blue-600 font-medium hover:text-blue-700">Sign In</a>
            </p>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
