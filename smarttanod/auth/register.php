<?php
/**
 * SmartTanod - Register Page
 * Role selection (Barangay Admin / Clerk), auto-approve, auto-login.
 * Enforces: 1 Barangay Admin + 1 Clerk per barangay.
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/helpers.php';

if (isLoggedIn()) {
    redirect('dashboard.php');
}

// Fetch barangays for dropdown — only official Candelaria, Quezon barangays
$candelariaBrgys = "'Buenavista East','Buenavista West','Bukal Norte','Bukal Sur','Kinatihan I','Kinatihan II','Malabanban Norte','Malabanban Sur','Mangilag Norte','Mangilag Sur','Masalukot I','Masalukot II','Masalukot III','Masalukot IV','Masalukot V','Masin Norte','Masin Sur','Mayabobo','Pahinga Norte','Pahinga Sur','Poblacion','San Andres','San Isidro','Santa Catalina Norte','Santa Catalina Sur'";
$barangays = $pdo->query("SELECT id, name FROM barangays WHERE name IN ({$candelariaBrgys}) ORDER BY name")->fetchAll();

$error = '';
$success = '';
$roleConflict = false; // triggers modal popup

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRFToken($_POST['csrf_token'] ?? '');

    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $barangay_id = intval($_POST['barangay_id'] ?? 0);
    $barangay_name_input = trim($_POST['barangay_name_input'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $role = $_POST['role'] ?? 'clerk';

    // Validate role
    if (!in_array($role, ['barangay_admin', 'clerk'])) {
        $role = 'clerk';
    }

    // Only allow selecting existing Candelaria barangays — no freeform creation
    if (!$barangay_id && $barangay_name_input) {
        $stmt = $pdo->prepare("SELECT id FROM barangays WHERE name = ?");
        $stmt->execute([$barangay_name_input]);
        $existing = $stmt->fetch();
        if ($existing) {
            $barangay_id = $existing['id'];
        } else {
            $error = 'Please select a valid Candelaria barangay from the list.';
        }
    }

    if (empty($name) || empty($email) || empty($password) || empty($barangay_id)) {
        $error = 'All fields are required.';
    } elseif (!validateName($name)) {
        $error = 'Invalid name. Only letters, spaces, periods, and hyphens are allowed.';
    } elseif (empty($_POST['agree_terms'])) {
        $error = 'You must agree to the Terms of Service and Privacy Policy.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        // Check if email already exists
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) {
            $error = 'Email already registered.';
        } else {
            // Check role+barangay limits: 1 Barangay Admin, max 2 Clerks per barangay
            $roleLabel = $role === 'barangay_admin' ? 'Barangay Admin' : 'Clerk';
            $maxAllowed = $role === 'clerk' ? 2 : 1;
            $roleCheck = $pdo->prepare("SELECT COUNT(*) FROM users WHERE barangay_id = ? AND role = ? AND status = 'active'");
            $roleCheck->execute([$barangay_id, $role]);
            $currentCount = (int)$roleCheck->fetchColumn();
            if ($currentCount >= $maxAllowed) {
                // Role limit reached for this barangay
                $roleConflict = true;
                $brgyNameForMsg = '';
                foreach ($barangays as $b) {
                    if ($b['id'] == $barangay_id) { $brgyNameForMsg = $b['name']; break; }
                }
                $limitText = $role === 'clerk' ? 'up to 2 Clerks' : '1 Barangay Admin';
                $error = "The selected barangay ({$brgyNameForMsg}) already has the maximum number of {$roleLabel}(s). Each barangay can have 1 Barangay Admin and up to 2 Clerks.";
            } else {
                // Handle logo upload
                $logoPath = null;
                if (!empty($_FILES['barangay_logo']) && $_FILES['barangay_logo']['error'] === UPLOAD_ERR_OK) {
                    $logoFile = $_FILES['barangay_logo'];
                    $logoExt = strtolower(pathinfo($logoFile['name'], PATHINFO_EXTENSION));
                    $allowedLogoExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

                    if (in_array($logoExt, $allowedLogoExts) && $logoFile['size'] <= MAX_FILE_SIZE) {
                        if (!is_dir(LOGO_DIR)) mkdir(LOGO_DIR, 0755, true);
                        $logoFilename = 'logo_brgy_' . $barangay_id . '_' . time() . '.' . $logoExt;
                        if (move_uploaded_file($logoFile['tmp_name'], LOGO_DIR . $logoFilename)) {
                            $logoPath = $logoFilename;
                            // Update barangay logo
                            $pdo->prepare("UPDATE barangays SET logo_path = ? WHERE id = ?")->execute([$logoPath, $barangay_id]);
                        }
                    }
                }

                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (name, email, password, role, barangay_id, status) VALUES (?, ?, ?, ?, ?, 'active')");
                $stmt->execute([sanitizeInput($name, 'name'), sanitizeInput($email, 'email'), $hashedPassword, $role, $barangay_id]);
                $newUserId = $pdo->lastInsertId();

                // Auto-login: populate session and redirect to dashboard
                $loginStmt = $pdo->prepare("SELECT u.id, u.name, u.email, u.role, u.barangay_id, b.name as barangay_name, b.logo_path as barangay_logo FROM users u LEFT JOIN barangays b ON u.barangay_id = b.id WHERE u.id = ?");
                $loginStmt->execute([$newUserId]);
                $user = $loginStmt->fetch();

                if ($user) {
                    session_regenerate_id(true);
                    $_SESSION['user_id'] = $user['id'];
                    $_SESSION['name'] = $user['name'];
                    $_SESSION['email'] = $user['email'];
                    $_SESSION['role'] = $user['role'];
                    $_SESSION['barangay_id'] = $user['barangay_id'];
                    $_SESSION['barangay_name'] = $user['barangay_name'];
                    $_SESSION['barangay_logo'] = $user['barangay_logo'];
                    redirect('dashboard.php');
                }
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
    <title>Register - SmartTanod</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; }
        .login-bg { background: linear-gradient(135deg, #0f172a 0%, #1e3a5f 50%, #1e40af 100%); }
        .glass-card { background: rgba(255,255,255,0.95); backdrop-filter: blur(20px); }
        .brgy-dropdown {
            position: absolute; top: 100%; left: 0; right: 0;
            background: white; border: 1px solid #d1d5db; border-radius: 0.75rem;
            max-height: 220px; overflow-y: auto; z-index: 50;
            box-shadow: 0 10px 25px rgba(0,0,0,0.12);
            display: none;
        }
        .brgy-dropdown.visible { display: block; }
        .brgy-dropdown .brgy-item {
            padding: 10px 16px; cursor: pointer; font-size: 0.875rem;
            transition: all 0.15s; display: flex; align-items: center; gap: 8px;
            border-left: 3px solid transparent;
        }
        .brgy-dropdown .brgy-item:hover,
        .brgy-dropdown .brgy-item.active {
            background: #eff6ff; color: #2563eb;
            border-left-color: #2563eb;
        }
        .brgy-dropdown .brgy-item::before {
            content: ''; width: 6px; height: 6px;
            border-radius: 50%; background: #94a3b8;
            flex-shrink: 0; transition: background 0.15s;
        }
        .brgy-dropdown .brgy-item:hover::before,
        .brgy-dropdown .brgy-item.active::before {
            background: #2563eb;
        }
        .brgy-selected {
            border-color: #22c55e !important;
            box-shadow: 0 0 0 2px rgba(34,197,94,0.15) !important;
        }
        .brgy-check {
            position: absolute; right: 12px; top: 50%; transform: translateY(-50%);
            color: #22c55e; opacity: 0; transition: opacity 0.2s;
        }
        .brgy-check.visible { opacity: 1; }
        .float-animation {
            animation: float 6s ease-in-out infinite;
        }
        @keyframes float {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-10px); }
        }
    </style>
</head>
<body class="login-bg min-h-screen flex items-center justify-center px-4">
    <div class="absolute inset-0 overflow-hidden">
        <div class="absolute -top-40 -right-40 w-80 h-80 bg-blue-500 opacity-10 rounded-full blur-3xl"></div>
        <div class="absolute -bottom-40 -left-40 w-80 h-80 bg-indigo-500 opacity-10 rounded-full blur-3xl"></div>
    </div>

    <div class="glass-card rounded-2xl shadow-2xl p-8 w-full max-w-md relative z-10">
        <!-- SmartTanod Logo -->
        <div class="text-center mb-8">
            <img src="<?= APP_URL ?>/uploads/logos/smarttanod_logo.jpg" alt="SmartTanod Logo"
                class="w-20 h-20 rounded-full mx-auto mb-4 shadow-lg shadow-blue-200 float-animation object-cover border-2 border-white">
            <h1 class="text-2xl font-bold text-gray-800">Create Account</h1>
            <p class="text-gray-500 text-sm mt-1">Join the SmartTanod system</p>
        </div>

        <?php if ($error && !$roleConflict): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm"><?= h($error) ?></div>
        <?php endif; ?>

        <?php if ($success): ?>
        <div class="mb-4 px-4 py-3 rounded-lg bg-green-50 border border-green-200 text-green-700 text-sm"><?= h($success) ?></div>
        <?php endif; ?>

        <form method="POST" enctype="multipart/form-data">
            <?= csrfField() ?>

            <div class="mb-4">
                <label for="name" class="block text-sm font-medium text-gray-700 mb-1.5">Full Name</label>
                <input type="text" id="name" name="name" required data-validate="name"
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                    placeholder="Juan Dela Cruz" value="<?= h($_POST['name'] ?? '') ?>">
            </div>

            <div class="mb-4">
                <label for="email" class="block text-sm font-medium text-gray-700 mb-1.5">Email Address</label>
                <input type="email" id="email" name="email" required data-validate="email"
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                    placeholder="you@example.com" value="<?= h($_POST['email'] ?? '') ?>">
            </div>

            <!-- Role Selection -->
            <div class="mb-4">
                <label for="role" class="block text-sm font-medium text-gray-700 mb-1.5">Role *</label>
                <select id="role" name="role" required
                    class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm">
                    <option value="clerk" <?= ($_POST['role'] ?? 'clerk') === 'clerk' ? 'selected' : '' ?>>Clerk</option>
                    <option value="barangay_admin" <?= ($_POST['role'] ?? '') === 'barangay_admin' ? 'selected' : '' ?>>Barangay Admin</option>
                </select>
            </div>

            <div class="mb-4 relative">
                <label for="barangay_search" class="block text-sm font-medium text-gray-700 mb-1.5">Barangay *</label>
                <div class="relative">
                    <input type="text" id="barangay_search" autocomplete="off"
                        class="w-full px-4 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="Type to search barangay..." value="<?= h($_POST['barangay_name_input'] ?? '') ?>">
                    <svg id="brgyCheckIcon" class="brgy-check" width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                </div>
                <input type="hidden" id="barangay_id" name="barangay_id" value="<?= h($_POST['barangay_id'] ?? '') ?>">
                <input type="hidden" id="barangay_name_input" name="barangay_name_input" value="<?= h($_POST['barangay_name_input'] ?? '') ?>">
                <div id="brgyDropdown" class="brgy-dropdown"></div>
                <p class="text-xs text-gray-400 mt-1">Select your barangay from the list</p>
            </div>

            <div class="mb-4">
                <label for="barangay_logo" class="block text-sm font-medium text-gray-700 mb-1.5">Barangay Logo <span class="text-gray-400">(optional)</span></label>
                <div class="flex items-center gap-3">
                    <div id="logoPreviewContainer" class="w-12 h-12 bg-gray-100 rounded-xl flex items-center justify-center overflow-hidden border border-gray-200 flex-shrink-0">
                        <svg id="logoPlaceholder" class="w-6 h-6 text-gray-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"></path></svg>
                        <img id="logoPreview" class="w-full h-full object-cover hidden" alt="Logo preview">
                    </div>
                    <input type="file" id="barangay_logo" name="barangay_logo" accept="image/*"
                        class="flex-1 text-sm text-gray-500 file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:text-sm file:font-medium file:bg-blue-50 file:text-blue-700 hover:file:bg-blue-100 transition-all">
                </div>
            </div>

            <div class="mb-4">
                <label for="password" class="block text-sm font-medium text-gray-700 mb-1.5">Password</label>
                <div class="relative">
                    <input type="password" id="password" name="password" required minlength="6"
                        class="w-full px-4 pr-10 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="••••••••">
                    <button type="button" onclick="togglePassword('password', this)" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600 transition-colors">
                        <svg class="w-5 h-5 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        <svg class="w-5 h-5 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path></svg>
                    </button>
                </div>
            </div>

            <div class="mb-6">
                <label for="confirm_password" class="block text-sm font-medium text-gray-700 mb-1.5">Confirm Password</label>
                <div class="relative">
                    <input type="password" id="confirm_password" name="confirm_password" required minlength="6"
                        class="w-full px-4 pr-10 py-2.5 border border-gray-300 rounded-xl focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition-all text-sm"
                        placeholder="••••••••">
                    <button type="button" onclick="togglePassword('confirm_password', this)" class="absolute inset-y-0 right-0 pr-3 flex items-center text-gray-400 hover:text-gray-600 transition-colors">
                        <svg class="w-5 h-5 eye-show" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>
                        <svg class="w-5 h-5 eye-hide hidden" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"></path></svg>
                    </button>
                </div>
            </div>

            <!-- Terms of Service -->
            <div class="mb-4">
                <button type="button" onclick="toggleSection('tosSection', this)" class="w-full flex items-center justify-between px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all">
                    <span class="flex items-center gap-2">
                        <svg class="w-4 h-4 text-blue-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path></svg>
                        Terms of Service
                    </span>
                    <svg class="w-4 h-4 text-gray-400 transition-transform" id="tosArrow" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                </button>
                <div id="tosSection" class="hidden mt-2 max-h-48 overflow-y-auto border border-gray-200 rounded-xl p-4 bg-white text-xs text-gray-600 leading-relaxed space-y-2">
                    <p class="font-semibold text-gray-800">SmartTanod System — Terms of Service</p>
                    <p>By creating an account on the SmartTanod system, you agree to the following terms and conditions:</p>
                    <p><strong>1. Account Use.</strong> Your account is for authorized barangay tanod management purposes only. You are responsible for keeping your login credentials confidential. You must not share your account with any third party.</p>
                    <p><strong>2. Acceptable Use.</strong> You agree to use the system solely for lawful purposes related to barangay safety and tanod coordination. Unauthorized access, misuse, or tampering with system data is strictly prohibited and may result in account suspension or legal action.</p>
                    <p><strong>3. Data Accuracy.</strong> You agree to provide accurate, truthful, and complete information when submitting incidents, evidence, patrol outcomes, and any other system records. False reporting may lead to disciplinary measures.</p>
                    <p><strong>4. Role-Based Access.</strong> Your access to system features depends on your assigned role (Clerk, Barangay Admin, or Super Admin). Attempting to circumvent access controls or perform actions beyond your authorized permissions is not allowed.</p>
                    <p><strong>5. Content Responsibility.</strong> You are responsible for all content you upload, including evidence files (images, videos, documents). Uploading illegal, offensive, or irrelevant content is prohibited.</p>
                    <p><strong>6. System Availability.</strong> We strive to keep the system available at all times, but we do not guarantee uninterrupted access. Maintenance, updates, and unforeseen issues may cause temporary downtime.</p>
                    <p><strong>7. Termination.</strong> The system administrator may suspend or terminate your account at any time for violation of these terms, security concerns, or administrative reasons.</p>
                    <p><strong>8. Amendments.</strong> These Terms of Service may be updated periodically. Continued use of the SmartTanod system after changes constitutes acceptance of the updated terms.</p>
                </div>
            </div>

            <!-- Privacy Policy -->
            <div class="mb-4">
                <button type="button" onclick="toggleSection('privacySection', this)" class="w-full flex items-center justify-between px-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-medium text-gray-700 hover:bg-gray-100 transition-all">
                    <span class="flex items-center gap-2">
                        <svg class="w-4 h-4 text-green-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                        Privacy Policy
                    </span>
                    <svg class="w-4 h-4 text-gray-400 transition-transform" id="privacyArrow" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                </button>
                <div id="privacySection" class="hidden mt-2 max-h-48 overflow-y-auto border border-gray-200 rounded-xl p-4 bg-white text-xs text-gray-600 leading-relaxed space-y-2">
                    <p class="font-semibold text-gray-800">SmartTanod System — Privacy Policy</p>
                    <p>This Privacy Policy describes how the SmartTanod system collects, uses, and protects your personal information in compliance with the Data Privacy Act of 2012 (Republic Act No. 10173).</p>
                    <p><strong>1. Information We Collect.</strong> We collect: your full name, email address, barangay assignment, and account credentials. We also collect data you submit through the system, including incident reports, evidence files, patrol schedules, and patrol outcomes.</p>
                    <p><strong>2. How We Use Information.</strong> Your personal information is used to: authenticate your identity and manage access control; assign, track, and manage tanod patrol schedules; record and investigate barangay incidents; manage evidence and documentation; and facilitate approval workflows within the system.</p>
                    <p><strong>3. Data Storage & Security.</strong> Your data is stored on secured servers with access restricted to authorized personnel only. Passwords are encrypted using industry-standard hashing algorithms. We implement CSRF protection, input validation, and role-based access controls.</p>
                    <p><strong>4. Data Sharing.</strong> Your personal data will not be shared with third parties except: when required by law or court order; when necessary for official barangay operations; or with your explicit consent.</p>
                    <p><strong>5. Your Rights.</strong> Under the Data Privacy Act, you have the right to: access your personal data held in the system; request correction of inaccurate information; request deletion of your data, subject to legal retention requirements; and withdraw consent for data processing.</p>
                    <p><strong>6. Contact.</strong> For privacy-related concerns, please contact your Barangay Admin or the system Super Admin through the SmartTanod platform.</p>
                </div>
            </div>

            <!-- Agreement Checkbox -->
            <div class="mb-6">
                <label class="flex items-start gap-3 cursor-pointer group">
                    <input type="checkbox" name="agree_terms" id="agreeTerms" value="1"
                        class="mt-0.5 w-4 h-4 text-blue-600 border-gray-300 rounded focus:ring-blue-500 cursor-pointer">
                    <span class="text-xs text-gray-600 leading-relaxed">
                        I have read and agree to the <a href="javascript:void(0)" onclick="toggleSection('tosSection')" class="text-blue-600 font-medium hover:underline">Terms of Service</a>
                        and <a href="javascript:void(0)" onclick="toggleSection('privacySection')" class="text-blue-600 font-medium hover:underline">Privacy Policy</a>.
                        I understand that my data will be processed as described above.
                    </span>
                </label>
            </div>

            <button type="submit" id="submitBtn" disabled
                class="w-full bg-gradient-to-r from-blue-600 to-blue-700 text-white py-2.5 rounded-xl font-semibold text-sm hover:from-blue-700 hover:to-blue-800 transition-all shadow-lg shadow-blue-200 disabled:opacity-50 disabled:cursor-not-allowed disabled:hover:from-blue-600 disabled:hover:to-blue-700">
                Create Account
            </button>
        </form>

        <div class="mt-6 text-center">
            <p class="text-sm text-gray-500">Already have an account?
                <a href="<?= APP_URL ?>/index.php" class="text-blue-600 font-medium hover:text-blue-700">Sign In</a>
            </p>
        </div>
    </div>

<!-- Role Conflict Modal -->
<?php if ($roleConflict): ?>
<div id="roleConflictModal" class="fixed inset-0 z-50 flex items-center justify-center px-4" style="background:rgba(0,0,0,0.5);backdrop-filter:blur(4px)">
    <div class="bg-white rounded-2xl shadow-2xl p-8 max-w-sm w-full text-center animate-bounce-in">
        <div class="w-16 h-16 bg-red-100 rounded-full flex items-center justify-center mx-auto mb-4">
            <svg class="w-8 h-8 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"></path></svg>
        </div>
        <h3 class="text-lg font-bold text-gray-800 mb-2">Registration Not Allowed</h3>
        <p class="text-sm text-gray-600 mb-6"><?= h($error) ?></p>
        <button onclick="document.getElementById('roleConflictModal').remove()" class="w-full px-4 py-2.5 bg-blue-600 text-white rounded-xl font-semibold text-sm hover:bg-blue-700 transition-all">
            Understood
        </button>
    </div>
</div>
<?php endif; ?>

<script>
// Toggle password visibility
function togglePassword(inputId, btn) {
    const input = document.getElementById(inputId);
    const showIcon = btn.querySelector('.eye-show');
    const hideIcon = btn.querySelector('.eye-hide');
    if (input.type === 'password') {
        input.type = 'text';
        showIcon.classList.add('hidden');
        hideIcon.classList.remove('hidden');
    } else {
        input.type = 'password';
        showIcon.classList.remove('hidden');
        hideIcon.classList.add('hidden');
    }
}

// Toggle collapsible sections
function toggleSection(id, btn) {
    const section = document.getElementById(id);
    section.classList.toggle('hidden');
    // Rotate arrow icon if button was clicked
    if (btn) {
        const arrow = btn.querySelector('svg:last-child');
        if (arrow) arrow.style.transform = section.classList.contains('hidden') ? '' : 'rotate(180deg)';
    }
}

// Enable/disable submit button based on checkbox
const agreeCheckbox = document.getElementById('agreeTerms');
const submitBtn = document.getElementById('submitBtn');
agreeCheckbox.addEventListener('change', function() {
    submitBtn.disabled = !this.checked;
});

// Searchable barangay dropdown
const searchInput = document.getElementById('barangay_search');
const brgyIdInput = document.getElementById('barangay_id');
const brgyNameInput = document.getElementById('barangay_name_input');
const dropdown = document.getElementById('brgyDropdown');
const checkIcon = document.getElementById('brgyCheckIcon');
let debounceTimer;
let activeIndex = -1;

function selectBarangay(id, name) {
    searchInput.value = name;
    brgyIdInput.value = id;
    brgyNameInput.value = name;
    dropdown.classList.remove('visible');
    // Green confirmation feedback
    searchInput.classList.add('brgy-selected');
    checkIcon.classList.add('visible');
    setTimeout(() => {
        searchInput.classList.remove('brgy-selected');
    }, 1500);
}

function renderDropdown(items) {
    dropdown.innerHTML = '';
    activeIndex = -1;
    if (items.length > 0) {
        items.forEach((b, idx) => {
            const div = document.createElement('div');
            div.className = 'brgy-item';
            div.textContent = b.name;
            div.setAttribute('data-idx', idx);
            div.addEventListener('mousedown', (e) => {
                e.preventDefault();
                selectBarangay(b.id, b.name);
            });
            div.addEventListener('mouseenter', () => {
                setActiveItem(idx);
            });
            dropdown.appendChild(div);
        });
        dropdown.classList.add('visible');
    } else {
        dropdown.classList.remove('visible');
    }
}

function setActiveItem(idx) {
    const items = dropdown.querySelectorAll('.brgy-item');
    items.forEach(el => el.classList.remove('active'));
    if (idx >= 0 && idx < items.length) {
        items[idx].classList.add('active');
        items[idx].scrollIntoView({ block: 'nearest' });
        activeIndex = idx;
    }
}

let lastResults = [];

searchInput.addEventListener('input', function() {
    const q = this.value.trim();
    brgyNameInput.value = q;
    brgyIdInput.value = '';
    checkIcon.classList.remove('visible');

    clearTimeout(debounceTimer);
    if (q.length < 1) {
        dropdown.classList.remove('visible');
        lastResults = [];
        return;
    }

    debounceTimer = setTimeout(() => {
        fetch('<?= APP_URL ?>/api/barangays.php?q=' + encodeURIComponent(q))
            .then(r => r.json())
            .then(data => {
                lastResults = data.barangays || [];
                renderDropdown(lastResults);
            })
            .catch(() => { dropdown.classList.remove('visible'); lastResults = []; });
    }, 200);
});

// Keyboard navigation
searchInput.addEventListener('keydown', function(e) {
    const items = dropdown.querySelectorAll('.brgy-item');
    if (!items.length) return;

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        setActiveItem(Math.min(activeIndex + 1, items.length - 1));
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        setActiveItem(Math.max(activeIndex - 1, 0));
    } else if (e.key === 'Enter' && activeIndex >= 0 && activeIndex < lastResults.length) {
        e.preventDefault();
        selectBarangay(lastResults[activeIndex].id, lastResults[activeIndex].name);
    }
});

searchInput.addEventListener('blur', () => {
    setTimeout(() => dropdown.classList.remove('visible'), 200);
});
searchInput.addEventListener('focus', () => {
    if (dropdown.children.length > 0) dropdown.classList.add('visible');
});

// Logo preview
document.getElementById('barangay_logo').addEventListener('change', function() {
    const file = this.files[0];
    if (file && file.type.startsWith('image/')) {
        const reader = new FileReader();
        reader.onload = function(e) {
            const preview = document.getElementById('logoPreview');
            preview.src = e.target.result;
            preview.classList.remove('hidden');
            document.getElementById('logoPlaceholder').classList.add('hidden');
        };
        reader.readAsDataURL(file);
    }
});
</script>
</body>
</html>
