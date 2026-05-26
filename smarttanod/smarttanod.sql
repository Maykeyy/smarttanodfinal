-- ============================================================
-- SmartTanod - Complete Database Setup
-- Includes: Schema creation, migrations, and mock data
-- Safe to run multiple times (idempotent)
-- ============================================================


-- ============================================================
-- PART 1: SCHEMA & MIGRATIONS
-- ============================================================


-- ============================================================
-- Barangays table
-- ============================================================
CREATE TABLE IF NOT EXISTS barangays (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    boundary_geojson LONGTEXT DEFAULT NULL,
    logo_path VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Ensure columns exist (safe to run multiple times)
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'barangays' AND COLUMN_NAME = 'boundary_geojson');
SET @query = IF(@col_exists = 0, 'ALTER TABLE barangays ADD COLUMN boundary_geojson LONGTEXT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'barangays' AND COLUMN_NAME = 'logo_path');
SET @query = IF(@col_exists = 0, 'ALTER TABLE barangays ADD COLUMN logo_path VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'barangays' AND COLUMN_NAME = 'report_template_path');
SET @query = IF(@col_exists = 0, 'ALTER TABLE barangays ADD COLUMN report_template_path VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Users table - ensure barangay_id column
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'barangay_id');
SET @query = IF(@col_exists = 0, 'ALTER TABLE users ADD COLUMN barangay_id INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Zones table - ensure new columns
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'barangay_id');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN barangay_id INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'geojson');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN geojson TEXT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'risk_level');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN risk_level VARCHAR(20) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'risk_override');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN risk_override VARCHAR(20) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'incident_score');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN incident_score INT DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Password reset tokens
-- ============================================================
CREATE TABLE IF NOT EXISTS password_reset_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    token VARCHAR(64) NOT NULL UNIQUE,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_token (token),
    INDEX idx_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Incidents - ensure resolved_at column
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'resolved_at');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN resolved_at DATETIME DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Evidence table (ensure exists)
-- ============================================================
CREATE TABLE IF NOT EXISTS evidence (
    id INT AUTO_INCREMENT PRIMARY KEY,
    incident_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    file_type VARCHAR(20) NOT NULL,
    uploaded_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- ML Feature columns on incidents
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'weather_condition');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN weather_condition VARCHAR(50) DEFAULT ''clear''', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'day_of_week');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN day_of_week TINYINT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Patrol Outcomes - feedback loop
-- ============================================================
CREATE TABLE IF NOT EXISTS patrol_outcomes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    patrol_id INT NOT NULL,
    outcome ENUM('incident','near_miss','clear') NOT NULL DEFAULT 'clear',
    notes TEXT DEFAULT NULL,
    reported_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_patrol (patrol_id),
    INDEX idx_outcome (outcome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Patrols - ensure status and barangay_id columns exist
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND COLUMN_NAME = 'status');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrols ADD COLUMN status VARCHAR(20) DEFAULT ''Scheduled''', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND COLUMN_NAME = 'barangay_id');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrols ADD COLUMN barangay_id INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Tanods - ensure barangay_id column exists
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tanods' AND COLUMN_NAME = 'barangay_id');
SET @query = IF(@col_exists = 0, 'ALTER TABLE tanods ADD COLUMN barangay_id INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Incidents - ensure deletion_requested column exists
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'deletion_requested');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN deletion_requested TINYINT(1) DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Incidents - ensure incident_date and incident_time columns exist
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'incident_date');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN incident_date DATE DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'incident_time');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN incident_time TIME DEFAULT NULL AFTER incident_date', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Evidence - ensure deletion_requested column exists
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'evidence' AND COLUMN_NAME = 'deletion_requested');
SET @query = IF(@col_exists = 0, 'ALTER TABLE evidence ADD COLUMN deletion_requested TINYINT(1) DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Tanods - ensure mobile_number and address columns exist
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tanods' AND COLUMN_NAME = 'mobile_number');
SET @query = IF(@col_exists = 0, 'ALTER TABLE tanods ADD COLUMN mobile_number VARCHAR(20) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tanods' AND COLUMN_NAME = 'address');
SET @query = IF(@col_exists = 0, 'ALTER TABLE tanods ADD COLUMN address VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Patrols - ensure finalized column exists
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND COLUMN_NAME = 'finalized');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrols ADD COLUMN finalized TINYINT(1) DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Role System: admin → super_admin, add barangay_admin
-- ============================================================
ALTER TABLE users MODIFY COLUMN role ENUM('super_admin','barangay_admin','clerk') NOT NULL DEFAULT 'clerk';
UPDATE users SET role = 'super_admin' WHERE role = 'admin' OR (id = 1 AND (role = '' OR role IS NULL));

-- ============================================================
-- Patrol Outcomes - description, approval workflow columns
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrol_outcomes' AND COLUMN_NAME = 'description');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrol_outcomes ADD COLUMN description TEXT DEFAULT NULL AFTER outcome', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrol_outcomes' AND COLUMN_NAME = 'approval_status');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrol_outcomes ADD COLUMN approval_status VARCHAR(20) DEFAULT ''approved''', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrol_outcomes' AND COLUMN_NAME = 'approved_by');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrol_outcomes ADD COLUMN approved_by INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrol_outcomes' AND COLUMN_NAME = 'approved_at');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrol_outcomes ADD COLUMN approved_at DATETIME DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Approval Requests - generic approval workflow table
-- ============================================================
CREATE TABLE IF NOT EXISTS approval_requests (
    id INT AUTO_INCREMENT PRIMARY KEY,
    entity_type VARCHAR(50) NOT NULL DEFAULT 'patrol_outcome',
    entity_id INT DEFAULT NULL,
    action VARCHAR(20) NOT NULL DEFAULT 'create',
    requested_by INT NOT NULL,
    request_data JSON DEFAULT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    reviewed_by INT DEFAULT NULL,
    reviewed_at DATETIME DEFAULT NULL,
    barangay_id INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_status (status),
    INDEX idx_entity (entity_type, entity_id),
    INDEX idx_barangay (barangay_id),
    INDEX idx_requested_by (requested_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================
-- Users - status column for registration approval workflow
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'status');
SET @query = IF(@col_exists = 0, 'ALTER TABLE users ADD COLUMN status ENUM(''pending'',''active'',''rejected'') NOT NULL DEFAULT ''active''', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE users SET status = 'active' WHERE status IS NULL OR status = '';
UPDATE users SET status = 'active' WHERE role = 'super_admin';

-- ============================================================
-- Super Admin default account (Password: 123123)
-- ============================================================
INSERT INTO users (name, email, password, role, status)
VALUES ('Super Admin', 'superadmin@gmail.com', '$2y$10$56WAjAfZ8Ez2axRcPqdJX.IroityEILtqnji3Zmo9AEYV3dg0hx5W', 'super_admin', 'active')
ON DUPLICATE KEY UPDATE role = 'super_admin', status = 'active';

-- ============================================================
-- Remove unused tables
-- ============================================================
DROP TABLE IF EXISTS ml_risk_scores;
DROP TABLE IF EXISTS ml_model_metadata;
DROP TABLE IF EXISTS sms_notifications;
DROP TABLE IF EXISTS scheduler_snapshots;

-- ============================================================
-- Incidents - ensure incident_id VARCHAR column exists
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'incident_id');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN incident_id VARCHAR(50) DEFAULT NULL AFTER id', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Backfill incident_id from incident_code if incident_code exists
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'incident_code');
SET @query = IF(@col_exists > 0, 'UPDATE incidents SET incident_id = incident_code WHERE incident_id IS NULL AND incident_code IS NOT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'incident_code');
SET @query = IF(@col_exists > 0, 'ALTER TABLE incidents DROP COLUMN incident_code', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Zones - algorithm output columns (weighted scoring + SMA)
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'weighted_score');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN weighted_score DECIMAL(8,2) DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND COLUMN_NAME = 'risk_trend');
SET @query = IF(@col_exists = 0, 'ALTER TABLE zones ADD COLUMN risk_trend VARCHAR(20) DEFAULT ''stable''', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Users - must_change_password flag (forgot password flow)
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'must_change_password');
SET @query = IF(@col_exists = 0, 'ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) DEFAULT 0', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Evidence - thumbnail_path for optimized gallery loading
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'evidence' AND COLUMN_NAME = 'thumbnail_path');
SET @query = IF(@col_exists = 0, 'ALTER TABLE evidence ADD COLUMN thumbnail_path VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Incidents - title, report_type, blotter fields
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'title');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN title VARCHAR(255) DEFAULT NULL AFTER incident_id', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'report_type');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN report_type VARCHAR(20) NOT NULL DEFAULT ''incident'' AFTER title', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'complainant_name');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN complainant_name VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'respondent_name');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN respondent_name VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'settlement_details');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN settlement_details TEXT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'conversion_history');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN conversion_history JSON DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Patrols - risk_level column
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND COLUMN_NAME = 'risk_level');
SET @query = IF(@col_exists = 0, 'ALTER TABLE patrols ADD COLUMN risk_level VARCHAR(20) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

UPDATE patrols p JOIN zones z ON p.zone_id = z.id
SET p.risk_level = COALESCE(z.risk_override, z.risk_level)
WHERE p.risk_level IS NULL;

-- ============================================================
-- Incidents - extra blotter and incident fields
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'blotter_type');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN blotter_type VARCHAR(50) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'complainant_address');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN complainant_address VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'respondent_address');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN respondent_address VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'responding_unit');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN responding_unit VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'num_victims');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN num_victims INT DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Barangays - captain_name
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'barangays' AND COLUMN_NAME = 'captain_name');
SET @query = IF(@col_exists = 0, 'ALTER TABLE barangays ADD COLUMN captain_name VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ============================================================
-- Cleanup: remove admin@gmail.com system account
-- ============================================================
DELETE FROM users WHERE email = 'admin@gmail.com' AND role = 'super_admin';

-- ============================================================
-- Priority Enum Fix: Rename 'Medium' → 'Moderate'
-- ============================================================
ALTER TABLE incidents MODIFY COLUMN priority ENUM('Low','Moderate','High','Urgent') DEFAULT 'Low';
UPDATE incidents SET priority = 'Moderate' WHERE priority = 'Medium' OR priority = '' OR priority IS NULL;

-- ============================================================
-- Password Reset OTPs
-- ============================================================
CREATE TABLE IF NOT EXISTS password_reset_otps (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    otp_code VARCHAR(6) NOT NULL,
    approval_request_id INT NOT NULL,
    expires_at DATETIME NOT NULL,
    verified TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user (user_id),
    INDEX idx_otp (otp_code),
    INDEX idx_approval (approval_request_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ============================================================
-- PART 2: MOCK DATA FOR DEMO
-- Barangays: Pahinga Norte (19), Pahinga Sur (20), Masin Sur (17)
-- Password for all users: 123123
-- ============================================================

SET @pw = '$2y$10$56WAjAfZ8Ez2axRcPqdJX.IroityEILtqnji3Zmo9AEYV3dg0hx5W';


-- ────────────────────────────────────────
-- USERS (UNIQUE on email prevents duplicates)
-- ────────────────────────────────────────

-- Pahinga Norte (19): keep existing clerk ID 8, add admin + 1 clerk
INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Maria Santos', 'admin.pahinganorte@smarttanod.site', @pw, 'barangay_admin', 19, 'active');

INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Ana Reyes', 'clerk2.pahinganorte@smarttanod.site', @pw, 'clerk', 19, 'active');

-- Pahinga Sur (20)
INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Roberto Villanueva', 'admin.pahingasur@smarttanod.site', @pw, 'barangay_admin', 20, 'active');

INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Elena Garcia', 'clerk1.pahingasur@smarttanod.site', @pw, 'clerk', 20, 'active');

INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Carlos Mendoza', 'clerk2.pahingasur@smarttanod.site', @pw, 'clerk', 20, 'active');

-- Masin Sur (17)
INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Patricia Aquino', 'admin.masinsur@smarttanod.site', @pw, 'barangay_admin', 17, 'active');

INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Miguel Torres', 'clerk1.masinsur@smarttanod.site', @pw, 'clerk', 17, 'active');

INSERT IGNORE INTO users (name, email, password, role, barangay_id, status)
VALUES ('Rosario Bautista', 'clerk2.masinsur@smarttanod.site', @pw, 'clerk', 17, 'active');


-- ────────────────────────────────────────
-- ZONES (Pahinga Norte already has 13-16)
-- ────────────────────────────────────────

-- Pahinga Sur (20)
INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone South-West', 'South-Western', 20, 'low', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 20 AND direction = 'South-Western');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone South-East', 'South-Eastern', 20, 'low', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 20 AND direction = 'South-Eastern');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone North-West', 'North-Western', 20, 'moderate', 'increasing' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 20 AND direction = 'North-Western');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone North-East', 'North-Eastern', 20, 'low', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 20 AND direction = 'North-Eastern');

-- Masin Sur (17)
INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone South-West', 'South-Western', 17, 'low', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 17 AND direction = 'South-Western');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone South-East', 'South-Eastern', 17, 'moderate', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 17 AND direction = 'South-Eastern');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone North-West', 'North-Western', 17, 'low', 'stable' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 17 AND direction = 'North-Western');

INSERT INTO zones (name, direction, barangay_id, risk_level, risk_trend)
SELECT 'Zone North-East', 'North-Eastern', 17, 'high', 'increasing' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM zones WHERE barangay_id = 17 AND direction = 'North-Eastern');


-- ────────────────────────────────────────
-- TANODS
-- ────────────────────────────────────────

-- Pahinga Norte (19)
INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Ricardo Dimaculangan', 19, '09171234501', 'Purok 1, Pahinga Norte', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Ricardo Dimaculangan' AND barangay_id = 19);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Pedro Magpantay', 19, '09281234502', 'Purok 2, Pahinga Norte', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Pedro Magpantay' AND barangay_id = 19);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Jose Manalo', 19, '09351234503', 'Purok 3, Pahinga Norte', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Jose Manalo' AND barangay_id = 19);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Ernesto Ramos', 19, '09451234504', 'Purok 4, Pahinga Norte', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Ernesto Ramos' AND barangay_id = 19);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Rolando Castillo', 19, '09551234505', 'Purok 5, Pahinga Norte', 'Inactive' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Rolando Castillo' AND barangay_id = 19);

-- Pahinga Sur (20)
INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Antonio Salazar', 20, '09171234601', 'Purok 1, Pahinga Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Antonio Salazar' AND barangay_id = 20);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Manuel Ignacio', 20, '09281234602', 'Purok 2, Pahinga Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Manuel Ignacio' AND barangay_id = 20);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Danilo Perez', 20, '09351234603', 'Purok 3, Pahinga Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Danilo Perez' AND barangay_id = 20);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Ramon Gutierrez', 20, '09451234604', 'Purok 4, Pahinga Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Ramon Gutierrez' AND barangay_id = 20);

-- Masin Sur (17)
INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Fernando Lacsamana', 17, '09171234701', 'Sitio Maligaya, Masin Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Fernando Lacsamana' AND barangay_id = 17);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Leonardo Buenaventura', 17, '09281234702', 'Sitio Mabuhay, Masin Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Leonardo Buenaventura' AND barangay_id = 17);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Roberto Pangilinan', 17, '09351234703', 'Purok 1, Masin Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Roberto Pangilinan' AND barangay_id = 17);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Alfredo Macapagal', 17, '09451234704', 'Purok 2, Masin Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Alfredo Macapagal' AND barangay_id = 17);

INSERT INTO tanods (name, barangay_id, mobile_number, address, status)
SELECT 'Sergio Dimaguila', 17, '09551234705', 'Purok 3, Masin Sur', 'Active' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM tanods WHERE name = 'Sergio Dimaguila' AND barangay_id = 17);


-- ────────────────────────────────────────
-- INCIDENTS & BLOTTERS
-- ────────────────────────────────────────

-- Resolve zone IDs
SET @pn_z1 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1);
SET @pn_z2 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 1);
SET @pn_z3 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 2);
SET @pn_z4 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 3);

SET @ps_z1 = (SELECT id FROM zones WHERE barangay_id = 20 ORDER BY id LIMIT 1);
SET @ps_z2 = (SELECT id FROM zones WHERE barangay_id = 20 ORDER BY id LIMIT 1 OFFSET 1);
SET @ps_z3 = (SELECT id FROM zones WHERE barangay_id = 20 ORDER BY id LIMIT 1 OFFSET 2);
SET @ps_z4 = (SELECT id FROM zones WHERE barangay_id = 20 ORDER BY id LIMIT 1 OFFSET 3);

SET @ms_z1 = (SELECT id FROM zones WHERE barangay_id = 17 ORDER BY id LIMIT 1);
SET @ms_z2 = (SELECT id FROM zones WHERE barangay_id = 17 ORDER BY id LIMIT 1 OFFSET 1);
SET @ms_z3 = (SELECT id FROM zones WHERE barangay_id = 17 ORDER BY id LIMIT 1 OFFSET 2);
SET @ms_z4 = (SELECT id FROM zones WHERE barangay_id = 17 ORDER BY id LIMIT 1 OFFSET 3);

-- ── Pahinga Norte ──

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-101', 'Theft at Purok 1 Sari-Sari Store', 'incident', 'Theft',
  'Suspect stole merchandise worth PHP 2,500 from a local sari-sari store at approximately 10 PM. Store owner identified the suspect as a male teenager wearing a black hoodie.',
  @pn_z1, 'Rizal St., Purok 1', 'High', 'Resolved', '2026-03-15', '22:00:00', 'clear'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-101');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, resolved_at)
SELECT 'INC-2026-102', 'Public Disturbance near Basketball Court', 'incident', 'Complaint',
  'Loud altercation between two groups of young adults near the barangay basketball court. No physical injuries reported. Both parties were counseled by barangay officials.',
  @pn_z2, 'Mabini St., Purok 2', 'Moderate', 'Resolved', '2026-03-20', '21:30:00', 'clear', '2026-03-21 08:00:00'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-102');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-103', 'Suspicious Persons Loitering', 'incident', 'Robbery',
  'Three unidentified males observed loitering near residential area with suspicious behavior. Residents reported feeling unsafe. Tanod patrol was dispatched to investigate.',
  @pn_z3, 'Bonifacio Ave., Purok 3', 'High', 'In Progress', '2026-04-05', '23:15:00', 'cloudy'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-103');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name, settlement_details)
SELECT 'BLT-2026-101', 'Neighbor Dispute - Property Boundary', 'blotter', 'Complaint',
  'Complainant filed a blotter regarding encroachment on property boundary by neighbor. Respondent allegedly built a fence extending 1 meter into complainant property.',
  @pn_z1, 'Luna St., Purok 1', 'Moderate', 'Pending', '2026-04-10', '09:00:00', 'clear',
  'Roberto Cruz', 'Mario Santillan', 'Mediation scheduled for April 15, 2026. Both parties agreed to attend barangay hearing.'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-101');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name)
SELECT 'BLT-2026-102', 'Noise Complaint - Karaoke', 'blotter', 'Complaint',
  'Multiple residents complained about excessive karaoke noise past 10 PM on weekdays. Respondent household operates karaoke machine regularly until midnight.',
  @pn_z4, 'Sampaguita St., Purok 4', 'Low', 'Pending', '2026-04-12', '22:30:00', 'clear',
  'Elena Magpantay', 'Carlos Enriquez'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-102');

-- ── Pahinga Sur ──

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-201', 'Assault at Waiting Shed', 'incident', 'Assault',
  'Victim was physically assaulted by two unidentified males at the barangay waiting shed. Victim sustained minor injuries and was brought to the nearest health center.',
  @ps_z1, 'National Highway, Purok 1', 'High', 'In Progress', '2026-03-18', '20:45:00', 'rainy'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-201');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, resolved_at)
SELECT 'INC-2026-202', 'Flood Warning at Low-lying Area', 'incident', 'Flood',
  'Water level rose to 1.5 feet in the low-lying residential area near the creek after 3 hours of continuous rain. Five households were temporarily evacuated to the barangay hall.',
  @ps_z2, 'Creek Side Rd., Purok 2', 'Urgent', 'Resolved', '2026-04-01', '16:00:00', 'rainy', '2026-04-02 06:00:00'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-202');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-203', 'Vehicular Accident near School Zone', 'incident', 'Traffic',
  'Minor collision between a tricycle and motorcycle near the elementary school. No serious injuries. Traffic was rerouted by tanod patrol for approximately 30 minutes.',
  @ps_z3, 'School Rd., Purok 3', 'Moderate', 'Resolved', '2026-04-08', '07:30:00', 'clear'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-203');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name, settlement_details)
SELECT 'BLT-2026-201', 'Domestic Dispute', 'blotter', 'Complaint',
  'Wife filed a blotter against husband for verbal abuse and threatening behavior. No physical violence occurred. Both parties were separated and counseled.',
  @ps_z1, 'Mahogany St., Purok 1', 'High', 'Pending', '2026-04-11', '19:00:00', 'clear',
  'Rosalinda Perez', 'Danilo Perez Jr.', 'Both parties agreed to undergo barangay-level mediation. Follow-up scheduled for April 18.'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-201');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name)
SELECT 'BLT-2026-202', 'Stray Animal Complaint', 'blotter', 'Complaint',
  'Resident complained about multiple stray dogs in the area causing disturbance and posing safety risks to children. Requested barangay intervention for animal control.',
  @ps_z4, 'Acacia St., Purok 4', 'Low', 'Pending', '2026-04-13', '10:00:00', 'clear',
  'Lorna Gutierrez', 'N/A'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-202');

-- ── Masin Sur ──

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-301', 'Robbery at Residence', 'incident', 'Robbery',
  'Unknown suspects forcibly entered a residence while the family was away. Cash amounting to PHP 15,000 and electronic devices were stolen. Case was referred to local police.',
  @ms_z1, 'Narra St., Sitio Maligaya', 'Urgent', 'In Progress', '2026-03-22', '03:00:00', 'clear'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-301');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, resolved_at)
SELECT 'INC-2026-302', 'Fire Incident at Vacant Lot', 'incident', 'Fire',
  'Small grass fire at a vacant lot spread toward nearby residences. Tanod patrol and volunteer firefighters responded. Fire was extinguished before reaching any structures.',
  @ms_z2, 'Purok 1, Main Rd.', 'High', 'Resolved', '2026-04-02', '14:30:00', 'hot', '2026-04-02 16:00:00'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-302');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-303', 'Youth Gang Altercation', 'incident', 'Assault',
  'Physical altercation between two groups of teenagers at the back of the public market. Two minors sustained bruises. Parents were contacted and case is under barangay mediation.',
  @ms_z3, 'Market Area, Purok 2', 'High', 'Pending', '2026-04-09', '17:45:00', 'cloudy'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-303');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-304', 'Illegal Gambling Report', 'incident', 'Complaint',
  'Anonymous tip about illegal gambling activity (tong-its) operating every weekend night at a private residence. Tanod patrol confirmed activity and issued warning.',
  @ms_z4, 'Interior, Purok 3', 'Moderate', 'In Progress', '2026-04-14', '21:00:00', 'clear'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-304');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name, settlement_details)
SELECT 'BLT-2026-301', 'Business Permit Dispute', 'blotter', 'Complaint',
  'Complainant alleges that respondent is operating a welding shop without proper barangay clearance and causing noise pollution in the residential area.',
  @ms_z1, 'Sitio Mabuhay', 'Moderate', 'Pending', '2026-04-06', '08:30:00', 'clear',
  'Gregorio Lacsamana', 'Vicente Buenaventura', 'Respondent agreed to apply for business permit and limit operating hours to 8AM-5PM on weekdays only.'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-301');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name)
SELECT 'BLT-2026-302', 'Water Supply Dispute', 'blotter', 'Complaint',
  'Complainant alleges respondent illegally tapped into the community water supply line, causing reduced water pressure for neighboring households.',
  @ms_z2, 'Purok 1', 'Moderate', 'Pending', '2026-04-15', '11:00:00', 'clear',
  'Beatriz Macapagal', 'Rodolfo Dimaguila'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-302');


-- ────────────────────────────────────────
-- PATROLS
-- ────────────────────────────────────────

-- Resolve tanod IDs
SET @pn_t1 = (SELECT id FROM tanods WHERE barangay_id = 19 AND status = 'Active' ORDER BY id LIMIT 1);
SET @pn_t2 = (SELECT id FROM tanods WHERE barangay_id = 19 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 1);
SET @pn_t3 = (SELECT id FROM tanods WHERE barangay_id = 19 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 2);
SET @pn_t4 = (SELECT id FROM tanods WHERE barangay_id = 19 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 3);

SET @ps_t1 = (SELECT id FROM tanods WHERE barangay_id = 20 AND status = 'Active' ORDER BY id LIMIT 1);
SET @ps_t2 = (SELECT id FROM tanods WHERE barangay_id = 20 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 1);
SET @ps_t3 = (SELECT id FROM tanods WHERE barangay_id = 20 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 2);
SET @ps_t4 = (SELECT id FROM tanods WHERE barangay_id = 20 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 3);

SET @ms_t1 = (SELECT id FROM tanods WHERE barangay_id = 17 AND status = 'Active' ORDER BY id LIMIT 1);
SET @ms_t2 = (SELECT id FROM tanods WHERE barangay_id = 17 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 1);
SET @ms_t3 = (SELECT id FROM tanods WHERE barangay_id = 17 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 2);
SET @ms_t4 = (SELECT id FROM tanods WHERE barangay_id = 17 AND status = 'Active' ORDER BY id LIMIT 1 OFFSET 3);

-- Pahinga Norte
INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z1, @pn_t1, '18:00:00', '00:00:00', '2026-04-01', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z1 AND tanod_id = @pn_t1 AND date = '2026-04-01');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z2, @pn_t2, '18:00:00', '00:00:00', '2026-04-01', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z2 AND tanod_id = @pn_t2 AND date = '2026-04-01');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z3, @pn_t3, '20:00:00', '02:00:00', '2026-04-05', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z3 AND tanod_id = @pn_t3 AND date = '2026-04-05');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z1, @pn_t1, '20:00:00', '02:00:00', '2026-04-08', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z1 AND tanod_id = @pn_t1 AND date = '2026-04-08');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z4, @pn_t4, '18:00:00', '00:00:00', '2026-04-10', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z4 AND tanod_id = @pn_t4 AND date = '2026-04-10');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z2, @pn_t2, '20:00:00', '02:00:00', '2026-04-12', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z2 AND tanod_id = @pn_t2 AND date = '2026-04-12');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z3, @pn_t3, '18:00:00', '00:00:00', '2026-04-15', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z3 AND tanod_id = @pn_t3 AND date = '2026-04-15');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @pn_z1, @pn_t1, '20:00:00', '02:00:00', '2026-04-18', 1, 'Scheduled', 19, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @pn_z1 AND tanod_id = @pn_t1 AND date = '2026-04-18');

-- Pahinga Sur
INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z1, @ps_t1, '18:00:00', '00:00:00', '2026-04-02', 1, 'Scheduled', 20, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z1 AND tanod_id = @ps_t1 AND date = '2026-04-02');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z2, @ps_t2, '18:00:00', '00:00:00', '2026-04-02', 1, 'Scheduled', 20, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z2 AND tanod_id = @ps_t2 AND date = '2026-04-02');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z3, @ps_t3, '20:00:00', '02:00:00', '2026-04-05', 1, 'Scheduled', 20, 'moderate' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z3 AND tanod_id = @ps_t3 AND date = '2026-04-05');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z1, @ps_t1, '20:00:00', '02:00:00', '2026-04-08', 1, 'Scheduled', 20, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z1 AND tanod_id = @ps_t1 AND date = '2026-04-08');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z4, @ps_t4, '18:00:00', '00:00:00', '2026-04-11', 1, 'Scheduled', 20, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z4 AND tanod_id = @ps_t4 AND date = '2026-04-11');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z2, @ps_t2, '20:00:00', '02:00:00', '2026-04-14', 1, 'Scheduled', 20, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z2 AND tanod_id = @ps_t2 AND date = '2026-04-14');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ps_z3, @ps_t3, '18:00:00', '00:00:00', '2026-04-17', 1, 'Scheduled', 20, 'moderate' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ps_z3 AND tanod_id = @ps_t3 AND date = '2026-04-17');

-- Masin Sur
INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z1, @ms_t1, '18:00:00', '00:00:00', '2026-04-03', 1, 'Scheduled', 17, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z1 AND tanod_id = @ms_t1 AND date = '2026-04-03');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z2, @ms_t2, '18:00:00', '00:00:00', '2026-04-03', 1, 'Scheduled', 17, 'moderate' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z2 AND tanod_id = @ms_t2 AND date = '2026-04-03');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z3, @ms_t3, '20:00:00', '02:00:00', '2026-04-06', 1, 'Scheduled', 17, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z3 AND tanod_id = @ms_t3 AND date = '2026-04-06');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z4, @ms_t4, '20:00:00', '02:00:00', '2026-04-06', 1, 'Scheduled', 17, 'high' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z4 AND tanod_id = @ms_t4 AND date = '2026-04-06');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z1, @ms_t1, '18:00:00', '00:00:00', '2026-04-09', 1, 'Scheduled', 17, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z1 AND tanod_id = @ms_t1 AND date = '2026-04-09');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z2, @ms_t2, '20:00:00', '02:00:00', '2026-04-12', 1, 'Scheduled', 17, 'moderate' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z2 AND tanod_id = @ms_t2 AND date = '2026-04-12');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z3, @ms_t3, '18:00:00', '00:00:00', '2026-04-15', 1, 'Scheduled', 17, 'low' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z3 AND tanod_id = @ms_t3 AND date = '2026-04-15');

INSERT INTO patrols (zone_id, tanod_id, start_time, end_time, date, auto_generated, status, barangay_id, risk_level)
SELECT @ms_z4, @ms_t4, '20:00:00', '02:00:00', '2026-04-18', 1, 'Scheduled', 17, 'high' FROM dual
WHERE NOT EXISTS (SELECT 1 FROM patrols WHERE zone_id = @ms_z4 AND tanod_id = @ms_t4 AND date = '2026-04-18');


-- ============================================================
-- Blotter Hearings - hearing management for blotter records
-- ============================================================
CREATE TABLE IF NOT EXISTS blotter_hearings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    incident_id INT NOT NULL,
    hearing_number TINYINT NOT NULL,
    hearing_date DATE DEFAULT NULL,
    hearing_time TIME DEFAULT NULL,
    hearing_venue VARCHAR(255) DEFAULT NULL,
    hearing_status VARCHAR(20) DEFAULT 'Scheduled',
    notes TEXT DEFAULT NULL,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_incident (incident_id),
    INDEX idx_hearing_number (hearing_number)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;


-- ============================================================
-- Incidents - captain_name_snapshot (data integrity)
-- ============================================================
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'captain_name_snapshot');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN captain_name_snapshot VARCHAR(255) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;


-- ============================================================
-- PART 3: PERFORMANCE INDEXES
-- Idempotent: uses CREATE INDEX IF NOT EXISTS pattern
-- ============================================================

-- Speed up barangay-scoped incident queries
SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND INDEX_NAME = 'idx_incidents_zone_id');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_incidents_zone_id ON incidents(zone_id)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND INDEX_NAME = 'idx_incidents_report_type');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_incidents_report_type ON incidents(report_type)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND INDEX_NAME = 'idx_incidents_status');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_incidents_status ON incidents(status)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND INDEX_NAME = 'idx_incidents_incident_date');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_incidents_incident_date ON incidents(incident_date)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- Speed up zone lookups by barangay
SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'zones' AND INDEX_NAME = 'idx_zones_barangay_id');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_zones_barangay_id ON zones(barangay_id)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- Speed up patrol queries
SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND INDEX_NAME = 'idx_patrols_date');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_patrols_date ON patrols(date)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND INDEX_NAME = 'idx_patrols_tanod_id');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_patrols_tanod_id ON patrols(tanod_id)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'patrols' AND INDEX_NAME = 'idx_patrols_zone_id');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_patrols_zone_id ON patrols(zone_id)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;

-- Speed up evidence lookups
SET @idx = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'evidence' AND INDEX_NAME = 'idx_evidence_incident_id');
SET @q = IF(@idx = 0, 'CREATE INDEX idx_evidence_incident_id ON evidence(incident_id)', 'SELECT 1');
PREPARE s FROM @q; EXECUTE s; DEALLOCATE PREPARE s;


-- ============================================================
-- PART 4: ADDITIONAL MOCK DATA — Pahinga Norte (Demo Ready)
-- ============================================================

-- Additional recent incidents for Pahinga Norte demo
SET @pn_z1 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1);
SET @pn_z2 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 1);
SET @pn_z3 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 2);
SET @pn_z4 = (SELECT id FROM zones WHERE barangay_id = 19 ORDER BY id LIMIT 1 OFFSET 3);

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-104', 'Vandalism at Community Park', 'incident', 'Vandalism',
  'Park benches and signage were found vandalized with spray paint early morning. Security camera footage is being reviewed by barangay officials. Estimated damage: PHP 3,000.',
  @pn_z2, 'Park Ave., Purok 2', 'Moderate', 'In Progress', '2026-04-15', '06:30:00', 'clear'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-104');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition)
SELECT 'INC-2026-105', 'Stray Dog Attack on Pedestrian', 'incident', 'Complaint',
  'Resident was bitten by a stray dog while walking along the barangay road. Victim received first aid and was advised to get anti-rabies vaccination. Barangay animal control was notified.',
  @pn_z3, 'Aguinaldo St., Purok 3', 'High', 'In Progress', '2026-04-17', '15:20:00', 'cloudy'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'INC-2026-105');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name)
SELECT 'BLT-2026-103', 'Physical Assault Complaint', 'blotter', 'Assault',
  'Complainant reported being physically assaulted by respondent during a verbal argument over unpaid debts. Complainant sustained minor bruises on the left arm. Witnesses confirm the incident.',
  @pn_z1, 'Luna St., Purok 1', 'High', 'Pending', '2026-04-16', '19:45:00', 'clear',
  'Jose Martinez', 'Alberto Ramos'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-103');

INSERT INTO incidents (incident_id, title, report_type, category, description, zone_id, street, priority, status, incident_date, incident_time, weather_condition, complainant_name, respondent_name, settlement_details)
SELECT 'BLT-2026-104', 'Trespassing Complaint', 'blotter', 'Complaint',
  'Complainant reported repeated trespassing by respondent through their private property as a shortcut. Despite verbal warnings, the respondent continues to use the path.',
  @pn_z4, 'Dahlia St., Purok 4', 'Low', 'Pending', '2026-04-18', '08:00:00', 'clear',
  'Linda Castillo', 'Ramon Diaz', 'Both parties to be summoned for mediation hearing.'
FROM dual WHERE NOT EXISTS (SELECT 1 FROM incidents WHERE incident_id = 'BLT-2026-104');


-- ────────────────────────────────────────
-- BLOTTER HEARINGS — for BLT-2026-101 (Neighbor Dispute)
-- ────────────────────────────────────────
SET @blt101_id = (SELECT id FROM incidents WHERE incident_id = 'BLT-2026-101' LIMIT 1);

INSERT INTO blotter_hearings (incident_id, hearing_number, hearing_date, hearing_time, hearing_venue, hearing_status, notes)
SELECT @blt101_id, 1, '2026-04-15', '10:00:00', 'Barangay Hall - Conference Room', 'Completed', 'Both parties attended. Respondent denies encroachment. Site inspection scheduled.'
FROM dual WHERE @blt101_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM blotter_hearings WHERE incident_id = @blt101_id AND hearing_number = 1);

INSERT INTO blotter_hearings (incident_id, hearing_number, hearing_date, hearing_time, hearing_venue, hearing_status, notes)
SELECT @blt101_id, 2, '2026-04-22', '10:00:00', 'Barangay Hall - Conference Room', 'Scheduled', 'Follow-up hearing with site inspection results.'
FROM dual WHERE @blt101_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM blotter_hearings WHERE incident_id = @blt101_id AND hearing_number = 2);


-- ============================================================
-- DONE! SmartTanod database is ready.
-- ============================================================
