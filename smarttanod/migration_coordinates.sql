-- ============================================================
-- SmartTanod — Backfill lat/lng coordinates on mock incidents
-- Required for DBSCAN spatial clustering to function
-- Safe to run multiple times (uses incident_id to target rows)
-- ============================================================

-- Ensure latitude/longitude columns exist
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'latitude');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN latitude DECIMAL(10,7) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incidents' AND COLUMN_NAME = 'longitude');
SET @query = IF(@col_exists = 0, 'ALTER TABLE incidents ADD COLUMN longitude DECIMAL(10,7) DEFAULT NULL', 'SELECT 1');
PREPARE stmt FROM @query; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Pahinga Norte (barangay 19) — centered around 13.9340, 121.4230
UPDATE incidents SET latitude = 13.9342, longitude = 121.4228 WHERE incident_id = 'INC-2026-101' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9338, longitude = 121.4235 WHERE incident_id = 'INC-2026-102' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9345, longitude = 121.4222 WHERE incident_id = 'INC-2026-103' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9340, longitude = 121.4230 WHERE incident_id = 'BLT-2026-101' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9335, longitude = 121.4240 WHERE incident_id = 'BLT-2026-102' AND (latitude IS NULL OR latitude = 0);

-- Pahinga Sur (barangay 20) — centered around 13.9280, 121.4200
UPDATE incidents SET latitude = 13.9282, longitude = 121.4198 WHERE incident_id = 'INC-2026-201' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9275, longitude = 121.4205 WHERE incident_id = 'INC-2026-202' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9288, longitude = 121.4195 WHERE incident_id = 'INC-2026-203' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9283, longitude = 121.4202 WHERE incident_id = 'BLT-2026-201' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9270, longitude = 121.4210 WHERE incident_id = 'BLT-2026-202' AND (latitude IS NULL OR latitude = 0);

-- Masin Sur (barangay 17) — centered around 13.9220, 121.4150
UPDATE incidents SET latitude = 13.9222, longitude = 121.4148 WHERE incident_id = 'INC-2026-301' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9218, longitude = 121.4155 WHERE incident_id = 'INC-2026-302' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9225, longitude = 121.4142 WHERE incident_id = 'INC-2026-303' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9220, longitude = 121.4152 WHERE incident_id = 'INC-2026-304' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9223, longitude = 121.4145 WHERE incident_id = 'BLT-2026-301' AND (latitude IS NULL OR latitude = 0);
UPDATE incidents SET latitude = 13.9215, longitude = 121.4158 WHERE incident_id = 'BLT-2026-302' AND (latitude IS NULL OR latitude = 0);
