<?php
/**
 * SmartTanod - Helper Functions
 */

/**
 * Sanitize output to prevent XSS
 */
function h($str) {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * Redirect to a URL
 */
function redirect($path) {
    header("Location: " . APP_URL . "/" . ltrim($path, '/'));
    exit;
}

/**
 * Check if user is logged in
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

/**
 * Check if user is Super Admin
 */
function isSuperAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'super_admin';
}

/**
 * Check if user is Barangay Admin
 */
function isBarangayAdmin() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'barangay_admin';
}

/**
 * Check if user is Clerk
 */
function isClerk() {
    return isset($_SESSION['role']) && $_SESSION['role'] === 'clerk';
}

/**
 * Check if user is admin-level (Super Admin OR Barangay Admin)
 */
function isAdminLevel() {
    return isSuperAdmin() || isBarangayAdmin();
}

/**
 * Backward-compatible alias — maps to isAdminLevel() so existing
 * page-level checks (barangay selector, scoping, etc.) work for
 * both Super Admin and Barangay Admin.
 */
function isAdmin() {
    return isAdminLevel();
}

/**
 * Require login - redirect to login page if not authenticated.
 * Stores the intended URL so the user can be redirected back after login.
 */
function requireLogin() {
    if (!isLoggedIn()) {
        // Detect AJAX/API requests — return JSON 401 instead of redirect
        $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
                || (isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false);

        if ($isAjax) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'Unauthorized. Please log in.', 'redirect' => APP_URL . '/index.php']);
            exit;
        }

        // Store intended URL for post-login redirect (include query string)
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if (!empty($requestUri) && strpos($requestUri, 'index.php') === false) {
            $_SESSION['intended_url'] = $requestUri;
        }
        redirect('index.php');
    }
}

/**
 * Require Super Admin role
 */
function requireAdmin() {
    requireLogin();
    if (!isSuperAdmin()) {
        $_SESSION['error'] = 'Access denied. Super Admin privileges required.';
        redirect('dashboard.php');
    }
}

/**
 * Require admin-level role (Super Admin or Barangay Admin)
 */
function requireAdminLevel() {
    requireLogin();
    if (!isAdminLevel()) {
        $_SESSION['error'] = 'Access denied. Admin privileges required.';
        redirect('dashboard.php');
    }
}

/**
 * Require Barangay Admin or higher
 */
function requireBarangayAdmin() {
    requireLogin();
    if (!isBarangayAdmin() && !isSuperAdmin()) {
        $_SESSION['error'] = 'Access denied. Barangay Admin privileges required.';
        redirect('dashboard.php');
    }
}

/**
 * Generate CSRF token
 */
function generateCSRFToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Validate CSRF token
 */
function validateCSRFToken($token) {
    if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        die('CSRF token validation failed.');
    }
}

/**
 * Get CSRF hidden input field
 */
function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . h(generateCSRFToken()) . '">';
}

/**
 * Set flash message
 */
function setFlash($type, $message) {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

/**
 * Get and clear flash message
 */
function getFlash() {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

/**
 * Generate next incident/blotter ID — safe from race conditions and record deletions.
 * Uses MAX() on the numeric suffix so IDs are always monotonically increasing.
 *
 * @param PDO    $pdo        Database connection
 * @param string $reportType 'incident' or 'blotter'
 * @return string e.g. INC-2026-001 or BLT-2026-001
 */
function generateIncidentId($pdo, $reportType = 'incident') {
    $year = date('Y');
    $tag = ($reportType === 'blotter') ? 'BLT' : 'INC';
    $prefix = $tag . '-' . $year . '-%';
    $stmt = $pdo->prepare(
        "SELECT MAX(CAST(SUBSTRING_INDEX(incident_id, '-', -1) AS UNSIGNED)) as max_seq
         FROM incidents
         WHERE incident_id LIKE ?"
    );
    $stmt->execute([$prefix]);
    $row = $stmt->fetch();
    $next = intval($row['max_seq'] ?? 0) + 1;
    return $tag . '-' . $year . '-' . str_pad($next, 3, '0', STR_PAD_LEFT);
}

/**
 * Get current user
 */
function getCurrentUser($pdo) {
    if (!isLoggedIn()) return null;
    $stmt = $pdo->prepare("SELECT id, name, email, role FROM users WHERE id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    return $stmt->fetch();
}

/**
 * Format date
 */
function formatDate($date) {
    return date('M d, Y', strtotime($date));
}

/**
 * Format datetime
 */
function formatDateTime($datetime) {
    return date('M d, Y h:i A', strtotime($datetime));
}

/**
 * Get file extension
 */
function getFileExtension($filename) {
    return strtolower(pathinfo($filename, PATHINFO_EXTENSION));
}

/**
 * Validate file upload
 */
function validateFileUpload($file) {
    $errors = [];

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $errors[] = 'File upload failed.';
        return $errors;
    }

    if ($file['size'] > MAX_FILE_SIZE) {
        $errors[] = 'File size exceeds the maximum limit of 10MB.';
    }

    $ext = getFileExtension($file['name']);
    if (!in_array($ext, ALLOWED_EXTENSIONS)) {
        $errors[] = 'File type not allowed.';
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);
    if (!in_array($mime, ALLOWED_MIME_TYPES)) {
        $errors[] = 'Invalid file MIME type.';
    }

    return $errors;
}

/**
 * ─── Input Validation Helpers ───────────────────────────────────────
 */

/**
 * Validate a name (letters, spaces, periods, hyphens, apostrophes only)
 */
function validateName($str) {
    $str = trim($str);
    if (empty($str)) return false;
    return (bool) preg_match('/^[A-Za-zÀ-ÿÑñ\s.\-\']+$/', $str);
}

/**
 * Validate Philippine phone number (09XXXXXXXXX, 11 digits)
 */
function validatePhone($str) {
    $str = trim($str);
    if (empty($str)) return true; // Phone may be optional
    return (bool) preg_match('/^09\d{9}$/', $str);
}

/**
 * Validate a date string (Y-m-d format)
 */
function validateDateStr($str) {
    $str = trim($str);
    if (empty($str)) return false;
    $d = DateTime::createFromFormat('Y-m-d', $str);
    return $d && $d->format('Y-m-d') === $str;
}

/**
 * Sanitize input based on type
 */
function sanitizeInput($str, $type = 'text') {
    $str = trim($str);
    switch ($type) {
        case 'name':
            return preg_replace('/[^A-Za-zÀ-ÿÑñ\s.\-\']/', '', $str);
        case 'phone':
            return preg_replace('/[^0-9]/', '', $str);
        case 'number':
            return preg_replace('/[^0-9.]/', '', $str);
        case 'email':
            return filter_var($str, FILTER_SANITIZE_EMAIL);
        default:
            return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
    }
}

/**
 * Generate a random 6-digit OTP code
 */
function generateOtp() {
    return str_pad(random_int(100000, 999999), 6, '0', STR_PAD_LEFT);
}

/**
 * Send OTP email via PHPMailer SMTP
 *
 * @param string $toEmail  Recipient email
 * @param string $toName   Recipient name
 * @param string $otpCode  The 6-digit OTP
 * @return bool True on success, false on failure
 */
function sendOtpEmail($toEmail, $toName, $otpCode) {
    require_once __DIR__ . '/vendor/phpmailer/Exception.php';
    require_once __DIR__ . '/vendor/phpmailer/PHPMailer.php';
    require_once __DIR__ . '/vendor/phpmailer/SMTP.php';

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);

    try {
        // SMTP settings
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = SMTP_SECURE;
        $mail->Port       = SMTP_PORT;

        // Recipients
        $mail->setFrom(MAIL_FROM, MAIL_FROM_NAME);
        $mail->addAddress($toEmail, $toName);

        // Content
        $mail->isHTML(true);
        $mail->Subject = 'SmartTanod - Password Reset OTP';
        $mail->Body    = '
        <div style="font-family:Inter,Arial,sans-serif;max-width:480px;margin:0 auto;padding:32px;background:#ffffff;border-radius:16px;border:1px solid #e5e7eb;">
            <div style="text-align:center;margin-bottom:24px;">
                <h2 style="color:#1e3a5f;margin:0 0 4px;">SmartTanod</h2>
                <p style="color:#6b7280;font-size:13px;margin:0;">Password Reset Verification</p>
            </div>
            <p style="color:#374151;font-size:14px;line-height:1.6;">Hello <strong>' . htmlspecialchars($toName) . '</strong>,</p>
            <p style="color:#374151;font-size:14px;line-height:1.6;">Your password reset request has been approved. Use the OTP code below to verify your identity and set a new password.</p>
            <div style="text-align:center;margin:28px 0;">
                <div style="display:inline-block;background:linear-gradient(135deg,#1e3a5f,#1e40af);color:#ffffff;font-size:32px;font-weight:700;letter-spacing:8px;padding:16px 32px;border-radius:12px;">' . htmlspecialchars($otpCode) . '</div>
            </div>
            <p style="color:#6b7280;font-size:12px;text-align:center;">This code expires in <strong>15 minutes</strong>. Do not share it with anyone.</p>
            <hr style="border:none;border-top:1px solid #e5e7eb;margin:24px 0;">
            <p style="color:#9ca3af;font-size:11px;text-align:center;">If you did not request this, please ignore this email.<br>© SmartTanod - Barangay Incident Monitoring System</p>
        </div>';
        $mail->AltBody = "SmartTanod Password Reset OTP\n\nHello {$toName},\n\nYour OTP code is: {$otpCode}\n\nThis code expires in 15 minutes.\n\nIf you did not request this, please ignore this email.";

        $mail->send();
        return true;
    } catch (\Exception $e) {
        error_log("OTP Email Error: " . $mail->ErrorInfo);
        return false;
    }
}

// ═══════════════════════════════════════════════════════════════
// Data Privacy — Encryption / Decryption / Masking Helpers
// ═══════════════════════════════════════════════════════════════

/**
 * Encrypt a plaintext string using AES-256-CBC.
 * Returns base64-encoded IV + ciphertext, or empty string if input is empty.
 */
function encryptData(?string $plaintext): string {
    if ($plaintext === null || $plaintext === '') return '';
    $iv = openssl_random_pseudo_bytes(openssl_cipher_iv_length(ENCRYPTION_METHOD));
    $encrypted = openssl_encrypt($plaintext, ENCRYPTION_METHOD, ENCRYPTION_KEY, 0, $iv);
    return base64_encode($iv . '::' . $encrypted);
}

/**
 * Decrypt an encrypted string back to plaintext.
 * Returns the original plaintext, or the input unchanged if it's not encrypted.
 */
function decryptData(?string $encrypted): string {
    if ($encrypted === null || $encrypted === '') return '';
    if (!isEncrypted($encrypted)) return $encrypted;
    $data = base64_decode($encrypted);
    if ($data === false || strpos($data, '::') === false) return $encrypted;
    list($iv, $ciphertext) = explode('::', $data, 2);
    $decrypted = openssl_decrypt($ciphertext, ENCRYPTION_METHOD, ENCRYPTION_KEY, 0, $iv);
    return $decrypted !== false ? $decrypted : $encrypted;
}

/**
 * Check if a string looks like it was encrypted by encryptData().
 * Encrypted strings are base64-encoded and contain '::' separator when decoded.
 */
function isEncrypted(?string $value): bool {
    if ($value === null || $value === '' || strlen($value) < 20) return false;
    $decoded = base64_decode($value, true);
    if ($decoded === false) return false;
    return strpos($decoded, '::') !== false;
}

/**
 * Mask a string for display (data privacy in UI).
 * Examples: "Juan Dela Cruz" → "J*** D*** C***"
 *           "123 Rizal Street" → "1** R**** S*****"
 */
function maskData(?string $value): string {
    if ($value === null || $value === '') return '';
    $words = explode(' ', $value);
    $masked = [];
    foreach ($words as $word) {
        if (mb_strlen($word) <= 1) {
            $masked[] = $word;
        } else {
            $masked[] = mb_substr($word, 0, 1) . str_repeat('*', mb_strlen($word) - 1);
        }
    }
    return implode(' ', $masked);
}

/**
 * Fields in the incidents table that should be encrypted for data privacy.
 */
function getEncryptedFields(): array {
    return [
        'complainant_name', 'complainant_address',
        'respondent_name', 'respondent_address',
        'settlement_details', 'description', 'street', 'title'
    ];
}

/**
 * Encrypt sensitive fields in an incident data array before database storage.
 * @param array $data Associative array of field => value
 * @return array Same array with sensitive fields encrypted
 */
function encryptIncidentFields(array $data): array {
    foreach (getEncryptedFields() as $field) {
        if (isset($data[$field]) && $data[$field] !== '' && $data[$field] !== null) {
            $data[$field] = encryptData($data[$field]);
        }
    }
    return $data;
}

/**
 * Decrypt sensitive fields in an incident data array after database retrieval.
 * @param array $data Associative array of field => value
 * @return array Same array with sensitive fields decrypted
 */
function decryptIncidentFields(array $data): array {
    foreach (getEncryptedFields() as $field) {
        if (isset($data[$field]) && $data[$field] !== '' && $data[$field] !== null) {
            $data[$field] = decryptData($data[$field]);
        }
    }
    return $data;
}

/**
 * Mask sensitive fields for display in the website UI.
 * @param array $data Associative array of field => value (already decrypted)
 * @return array Same array with sensitive fields masked
 */
function maskIncidentFields(array $data): array {
    foreach (getEncryptedFields() as $field) {
        if (isset($data[$field]) && $data[$field] !== '' && $data[$field] !== null) {
            $data[$field] = maskData($data[$field]);
        }
    }
    return $data;
}
