<?php
/**
 * SmartTanod — Database Migration: Rename priority Medium → Moderate
 * Also fixes the ENUM definition to include 'Moderate' instead of 'Medium'.
 *
 * Run this script once via browser to apply the migration.
 */
require_once __DIR__ . '/config.php';

try {
    // Step 1: Alter the ENUM to replace 'Medium' with 'Moderate'
    $pdo->exec("ALTER TABLE incidents MODIFY COLUMN priority ENUM('Low','Moderate','High','Urgent') DEFAULT 'Low'");
    echo "✅ Schema updated: priority ENUM now uses 'Moderate' instead of 'Medium'.<br>";

    // Step 2: Migrate any leftover 'Medium' values and fix blank/null values
    $count = $pdo->exec("UPDATE incidents SET priority = 'Moderate' WHERE priority = 'Medium' OR priority = '' OR priority IS NULL");
    echo "✅ Migration complete. Updated {$count} incident(s) to 'Moderate'.<br>";

    // Verify
    $col = $pdo->query("SHOW COLUMNS FROM incidents LIKE 'priority'")->fetch();
    echo "<br><strong>Verification:</strong><br>";
    echo "Column type: " . htmlspecialchars($col['Type']) . "<br>";
    echo "Default: " . htmlspecialchars($col['Default'] ?? 'NULL') . "<br>";

    $blankCount = $pdo->query("SELECT COUNT(*) FROM incidents WHERE priority = '' OR priority IS NULL OR priority = 'Medium'")->fetchColumn();
    echo "Remaining invalid priority values: {$blankCount}<br>";

    if ($blankCount === 0) {
        echo "<br>🎉 <strong>Migration successful!</strong> All priority values are valid.";
    } else {
        echo "<br>⚠️ Some invalid values remain. Please check manually.";
    }
} catch (PDOException $e) {
    echo "❌ Migration failed: " . htmlspecialchars($e->getMessage());
}
