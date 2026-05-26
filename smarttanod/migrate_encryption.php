<?php
/**
 * SmartTanod — One-Time Data Encryption Migration
 * 
 * Encrypts existing plaintext PII data in the incidents table.
 * Safe to run multiple times — checks isEncrypted() before encrypting.
 * 
 * Usage: php migrate_encryption.php (CLI) or visit in browser.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/helpers.php';

// CLI or browser output
$isCli = (php_sapi_name() === 'cli');
function out($msg, $isCli) {
    echo $isCli ? $msg . "\n" : "<p>{$msg}</p>";
}

if (!$isCli) echo '<html><body style="font-family:monospace;padding:20px;">';
out('═══ SmartTanod Encryption Migration ═══', $isCli);
out('', $isCli);

$fields = getEncryptedFields();
out('Fields to encrypt: ' . implode(', ', $fields), $isCli);
out('', $isCli);

// Fetch all incidents
$stmt = $pdo->query("SELECT id, " . implode(', ', $fields) . " FROM incidents");
$rows = $stmt->fetchAll();
out("Total incidents found: " . count($rows), $isCli);

$encrypted = 0;
$skipped = 0;
$errors = 0;

foreach ($rows as $row) {
    $updates = [];
    $params = [];
    $needsUpdate = false;

    foreach ($fields as $field) {
        $value = $row[$field] ?? '';
        if ($value === '' || $value === null) {
            continue; // Skip empty fields
        }
        if (isEncrypted($value)) {
            $skipped++;
            continue; // Already encrypted
        }
        // Encrypt the plaintext value
        $encryptedValue = encryptData($value);
        $updates[] = "{$field} = ?";
        $params[] = $encryptedValue;
        $needsUpdate = true;
    }

    if ($needsUpdate && !empty($updates)) {
        $params[] = $row['id'];
        $sql = "UPDATE incidents SET " . implode(', ', $updates) . " WHERE id = ?";
        try {
            $pdo->prepare($sql)->execute($params);
            $encrypted++;
        } catch (Exception $e) {
            $errors++;
            out("ERROR encrypting incident #{$row['id']}: " . $e->getMessage(), $isCli);
        }
    }
}

out('', $isCli);
out("═══ Migration Complete ═══", $isCli);
out("Incidents updated: {$encrypted}", $isCli);
out("Fields already encrypted (skipped): {$skipped}", $isCli);
out("Errors: {$errors}", $isCli);

// Verification — decrypt a random row to verify round-trip
if ($encrypted > 0) {
    out('', $isCli);
    out('── Verification ──', $isCli);
    $verifyStmt = $pdo->query("SELECT id, " . implode(', ', $fields) . " FROM incidents ORDER BY RAND() LIMIT 1");
    $verifyRow = $verifyStmt->fetch();
    if ($verifyRow) {
        out("Checking incident #{$verifyRow['id']}:", $isCli);
        foreach ($fields as $field) {
            $val = $verifyRow[$field] ?? '';
            if ($val === '') continue;
            $isEnc = isEncrypted($val) ? 'YES' : 'NO';
            $decrypted = decryptData($val);
            $preview = mb_substr($decrypted, 0, 30) . (mb_strlen($decrypted) > 30 ? '...' : '');
            out("  {$field}: encrypted={$isEnc}, decrypted=\"{$preview}\"", $isCli);
        }
    }
}

if (!$isCli) echo '</body></html>';
