-- ═══════════════════════════════════════════════════════════════
-- SmartTanod — Database Migration for Predictive & Security Updates
-- Run this on your Hostinger database BEFORE running migrate_encryption.php
-- ═══════════════════════════════════════════════════════════════

-- 1. Expand encrypted fields to accommodate base64-encoded ciphertext
-- AES-256-CBC encrypted values are ~4x larger than plaintext
-- Run these ALTER statements to expand column sizes:

ALTER TABLE `incidents` 
    MODIFY `title` TEXT NULL,
    MODIFY `description` TEXT NULL,
    MODIFY `street` TEXT NULL,
    MODIFY `complainant_name` TEXT NULL,
    MODIFY `complainant_address` TEXT NULL,
    MODIFY `respondent_name` TEXT NULL,
    MODIFY `respondent_address` TEXT NULL,
    MODIFY `settlement_details` TEXT NULL;

-- 2. Add 'Not Resolved' to hearing_status ENUM (if using ENUM)
-- If hearing_status is VARCHAR, this is not needed.
-- Check your column type first with: SHOW COLUMNS FROM blotter_hearings LIKE 'hearing_status';
-- If it's ENUM, run:
-- ALTER TABLE `blotter_hearings` MODIFY `hearing_status` ENUM('Scheduled','Completed','Not Attended','Not Resolved','Cancelled') NOT NULL DEFAULT 'Scheduled';

-- If hearing_status is already VARCHAR (most likely), no change needed.
-- The PHP code stores string values directly.

-- 3. Verify the blotter_hearings table has the required columns
-- (These should already exist from prior migrations)
-- SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS 
-- WHERE TABLE_NAME = 'blotter_hearings' AND TABLE_SCHEMA = DATABASE();

-- ═══════════════════════════════════════════════════════════════
-- AFTER running the SQL above, visit migrate_encryption.php in your browser
-- to encrypt all existing plaintext data.
-- URL: https://yourdomain.com/migrate_encryption.php
-- ═══════════════════════════════════════════════════════════════
