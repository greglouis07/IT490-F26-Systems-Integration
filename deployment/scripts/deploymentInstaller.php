<?php

echo "Git Happens Deployment Installer\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$packageName = "qa-test-v1";

$packageDir = $baseDir . "/packages/" . $packageName;
$manifestFile = $packageDir . "/manifest.json";
$targetDir = $baseDir . "/local-test/frontend-qa";
$backupDir = $baseDir . "/backups";

try {
    // Validate package before installation
    if (!is_dir($packageDir) || !is_file($manifestFile)) {
        throw new Exception("Deployment package or manifest missing.");
    }

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($manifest) ||
        ($manifest["bundle_name"] ?? null) !== $packageName ||
        ($manifest["environment"] ?? null) !== "QA" ||
        ($manifest["target_server"] ?? null) !== "frontend-qa" ||
        ($manifest["entry_file"] ?? null) !== "index.html" ||
        !is_file($packageDir . "/index.html")
    ) {
        throw new Exception("Package validation failed.");
    }

    echo "SUCCESS: Deployment package validated\n";

    // Create target and backup directories
    if (!is_dir($targetDir) && !mkdir($targetDir, 0775, true)) {
        throw new Exception("Could not create target directory.");
    }

    if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true)) {
        throw new Exception("Could not create backup directory.");
    }

    // Back up existing application
    $existingFile = $targetDir . "/index.html";

    if (is_file($existingFile)) {
        $backupFile = $backupDir . "/frontend-qa-" .
            date("Ymd-His") . ".html";

        if (!copy($existingFile, $backupFile)) {
            throw new Exception("Backup failed.");
        }

        echo "SUCCESS: Previous installation backed up\n";
    } else {
        echo "INFO: No previous installation to back up\n";
    }

    // Install new application
    if (!copy($packageDir . "/index.html", $existingFile)) {
        throw new Exception("Installation failed.");
    }

    echo "SUCCESS: Application installed locally\n";
    echo "Version: " . $manifest["version"] . "\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";
    echo "Deployment completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
