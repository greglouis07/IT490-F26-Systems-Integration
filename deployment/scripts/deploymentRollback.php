<?php

require_once __DIR__ . "/deploymentLogger.php";
echo "Git Happens Deployment Rollback\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");

if ($baseDir === false) {
    exit("ERROR: Deployment directory not found.\n");
}

$backupDir = $baseDir . "/backups";
$targetDir = $baseDir . "/local-test/frontend-qa";

try {
    if (!is_dir($backupDir)) {
        throw new Exception("Backup directory not found.");
    }

    // Find full-directory backups only.
    $backups = glob($backupDir . "/frontend-qa-*");

    if ($backups === false) {
        throw new Exception("Unable to read backup directory.");
    }

    $backups = array_filter($backups, function ($path) {
        return is_dir($path) &&
               !is_link($path) &&
               preg_match(
                   '/^frontend-qa-\d{8}-\d{6}-[a-f0-9]{8}$/',
                   basename($path)
               );
    });

    if (empty($backups)) {
        throw new Exception("No directory backups available.");
    }

    rsort($backups, SORT_STRING);
    $latestBackup = $backups[0];

    echo "Backup found: " . basename($latestBackup) . "\n";

// Read deployment information from the backup manifest.
$backupManifestFile = $latestBackup . "/manifest.json";

$rollbackInfo = [
    "deployment_id" => "unknown",
    "bundle_name" => "unknown",
    "version" => "unknown",
    "environment" => "QA",
    "target_server" => "frontend-qa"
];

if (is_file($backupManifestFile)) {
    $backupManifest = json_decode(
        file_get_contents($backupManifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($backupManifest)) {
        throw new Exception("Invalid backup manifest.");
    }

    foreach ($rollbackInfo as $field => $default) {
        if (isset($backupManifest[$field]) &&
            is_string($backupManifest[$field]) &&
            trim($backupManifest[$field]) !== "") {
            $rollbackInfo[$field] = $backupManifest[$field];
        }
    }
}

if (
    $rollbackInfo["environment"] !== "QA" ||
    $rollbackInfo["target_server"] !== "frontend-qa"
) {
    throw new Exception("Backup target does not match frontend QA.");
}

    if (!is_dir($targetDir) || is_link($targetDir)) {
        throw new Exception("Current installation is missing or unsafe.");
    }

    if (!is_file($latestBackup . "/index.html")) {
        throw new Exception("Backup does not contain index.html.");
    }

    $recoveryDir = $baseDir . "/local-test/frontend-qa-recovery-" .
        bin2hex(random_bytes(4));

    // Preserve current installation.
    if (!rename($targetDir, $recoveryDir)) {
        throw new Exception("Could not preserve current installation.");
    }

    echo "SUCCESS: Current installation preserved\n";

    // Restore previous application.
    if (!rename($latestBackup, $targetDir)) {
        // Attempt recovery if restoration fails.
        if (!rename($recoveryDir, $targetDir)) {
            throw new Exception(
                "Rollback failed and automatic recovery failed. " .
                "Current installation is preserved at: " . $recoveryDir
            );
        }

        throw new Exception(
            "Rollback failed. Current installation restored."
        );
    }

    echo "SUCCESS: Previous application restored\n";
    echo "Recovery directory: " . basename($recoveryDir) . "\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";
    echo "Rollback completed.\n";

logDeployment(
    "QA-TEST-001",
    "qa-test-v1",
    "1.0.0",
    "QA",
    "frontend-qa",
    "ROLLBACK_SUCCESS",
    "Previous application restored from backup: " . basename($latestBackup)
);

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    try {
        logDeployment(
            $rollbackInfo["deployment_id"] ?? "unknown",
            $rollbackInfo["bundle_name"] ?? "unknown",
            $rollbackInfo["version"] ?? "unknown",
            $rollbackInfo["environment"] ?? "QA",
            $rollbackInfo["target_server"] ?? "frontend-qa",
            "ROLLBACK_FAILED",
            $e->getMessage()
        );

        echo "Rollback failure recorded in log.\n";

    } catch (Throwable $logError) {
        echo "WARNING: Could not record rollback failure: " .
            $logError->getMessage() . "\n";
    }

    exit(1);
}
