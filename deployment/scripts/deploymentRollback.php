<?php

echo "Git Happens Deployment Rollback\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$backupDir = $baseDir . "/backups";
$targetDir = $baseDir . "/local-test/frontend-qa";
$targetFile = $targetDir . "/index.html";

try {
    if (!is_dir($backupDir)) {
        throw new Exception("Backup directory not found.");
    }

    // Find available frontend QA backups
    $backups = glob($backupDir . "/frontend-qa-*.html");

    if (empty($backups)) {
        throw new Exception("No backup files available.");
    }

    // Sort backup filenames and select the latest
    rsort($backups, SORT_STRING);
    $latestBackup = $backups[0];

    echo "Backup found: " . basename($latestBackup) . "\n";

    if (!is_file($latestBackup)) {
        throw new Exception("Backup file not found.");
    }

    if (!is_dir($targetDir)) {
        throw new Exception("Target directory not found.");
    }

    // Restore the previous application
    if (!copy($latestBackup, $targetFile)) {
        throw new Exception("Rollback failed.");
    }

    echo "SUCCESS: Previous application restored\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";
    echo "Rollback completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
