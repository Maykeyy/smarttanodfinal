<?php
/**
 * SmartTanod - Configuration
 */

// Database Configuration
define('DB_HOST', 'localhost');
define('DB_NAME', 'u657648637_smarttanod');
define('DB_USER', 'u657648637_smarttanod');
define('DB_PASS', 'SmartTanod67');

// Application Configuration
define('APP_NAME', 'SmartTanod');
define('APP_URL', '');
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('LOGO_DIR', __DIR__ . '/uploads/logos/');
define('TEMPLATE_DIR', __DIR__ . '/uploads/templates/');
define('MAX_FILE_SIZE', 25 * 1024 * 1024); // 25MB
define('MAIL_FROM', 'noreply@smarttanod.site');
define('MAIL_FROM_NAME', 'SmartTanod');

// Data Privacy — AES-256-CBC Encryption
define('ENCRYPTION_KEY', hash('sha256', 'SmartTanod_DataPrivacy_2024_SecureKey', true)); // 32-byte key
define('ENCRYPTION_METHOD', 'aes-256-cbc');

// SMTP Configuration (for PHPMailer OTP emails)
define('SMTP_HOST', 'smtp.hostinger.com');
define('SMTP_PORT', 465);
define('SMTP_SECURE', 'ssl');
define('SMTP_USER', 'noreply@smarttanod.site');  // Update with your SMTP username
define('SMTP_PASS', 'SmartTanod67!');                          // Update with your SMTP password

// Allowed file types for evidence upload
define('ALLOWED_EXTENSIONS', ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'avi', 'mov', 'pdf']);
define('ALLOWED_MIME_TYPES', [
    'image/jpeg',
    'image/png',
    'image/gif',
    'image/webp',
    'video/mp4',
    'video/avi',
    'video/quicktime',
    'application/pdf'
]);

// Database Connection
try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER,
        DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $e) {
    die("Database connection failed: " . $e->getMessage());
}

// Start session if not already started
if (session_status() === PHP_SESSION_NONE) {
    // Session security for multi-user on Hostinger (HTTPS)
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Strict');
    ini_set('session.use_strict_mode', '1');
    if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on') {
        ini_set('session.cookie_secure', '1');
    }
    session_start();
}
