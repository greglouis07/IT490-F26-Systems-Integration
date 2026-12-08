
<?php

// Git Happens Deployment Rollback
// Environment: QA
// Local simulation only.

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Deployment Rollback\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");

$rollbackInfo = [
    "deployment_id" => "unknown",
    "bundle_name" => "unknown",
    "version" => "unknown",
    "environment" => "QA",
    "target_server" => "frontend-qa"
];

$latestBackup = null;
$targetDir = null;
$recoveryDir = null;
$currentPreserved = false;
$rollbackCompleted = false;

try {
    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // Read deployment configuration.
    $configFile = $baseDir . "/config/deploymentTargets.ini";

    if (!is_file($configFile)) {
        throw new RuntimeException(
            "Deployment target configuration not found."
        );
    }

    $config = parse_ini_file(
        $configFile,
        true,
        INI_SCANNER_RAW
    );

    if ($config === false || !isset($config["QA"])) {
        throw new RuntimeException(
            "Invalid QA deployment configuration."
        );
    }

    $settings = $config["QA"];

    // Prevent rollback outside the local QA simulation.
    if (
        ($settings["DEPLOYMENT_MODE"] ?? "") !== "local" ||
        ($settings["ENVIRONMENT"] ?? "") !== "QA" ||
        ($settings["TARGET_SERVER"] ?? "") !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Local QA rollback is not enabled."
        );
    }

    $localTarget = trim(
        $settings["LOCAL_TARGET"] ?? "",
        "\"' "
    );

    if ($localTarget !== "local-test/frontend-qa") {
        throw new RuntimeException(
            "Unsafe rollback destination."
        );
    }

    $targetRoot = $baseDir . "/local-test";
    $targetDir = $baseDir . "/" . $localTarget;
    $backupDir = $baseDir . "/backups";

    // Verify local directories are safe.
    if (
        !is_dir($targetRoot) ||
        is_link($targetRoot) ||
        !is_dir($backupDir) ||
        is_link($backupDir)
    ) {
        throw new RuntimeException(
            "Local rollback directories missing or unsafe."
        );
    }

    if (!is_dir($targetDir) || is_link($targetDir)) {
        throw new RuntimeException(
            "Current QA installation missing or unsafe."
        );
    }

    echo "SUCCESS: Local QA rollback configuration verified\n";

    // Find available full-directory backups.
    $backups = glob($backupDir . "/frontend-qa-*");

    if ($backups === false) {
        throw new RuntimeException(
            "Could not read deployment backups."
        );
    }

    $validBackups = [];

    foreach ($backups as $backup) {
        if (
            !is_dir($backup) ||
            is_link($backup) ||
            !preg_match(
                '/^frontend-qa-\d{8}-\d{6}-[a-f0-9]{8,16}$/',
                basename($backup)
            )
        ) {
            continue;
        }

        // Only select backups containing a manifest.
        if (
            is_file($backup . "/manifest.json") &&
            !is_link($backup . "/manifest.json")
        ) {
            $validBackups[] = $backup;
        }
    }

    if (empty($validBackups)) {
        throw new RuntimeException(
            "No valid QA directory backups available."
        );
    }

    // Newest timestamped backup first.
    rsort($validBackups, SORT_STRING);

    $latestBackup = $validBackups[0];

    echo "SUCCESS: Deployment backup found\n";
    echo "Backup: " . basename($latestBackup) . "\n";

    // Read the backup manifest.
    $manifestFile = $latestBackup . "/manifest.json";

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($manifest)) {
        throw new RuntimeException(
            "Invalid backup manifest."
        );
    }

    $requiredFields = [
        "deployment_id",
        "bundle_name",
        "version",
        "environment",
        "target_server",
        "entry_file"
    ];

    foreach ($requiredFields as $field) {
        if (
            !isset($manifest[$field]) ||
            !is_string($manifest[$field]) ||
            trim($manifest[$field]) === ""
        ) {
            throw new RuntimeException(
                "Missing or invalid backup field: " . $field
            );
        }
    }

    // Verify backup belongs to frontend QA.
    if (
        $manifest["environment"] !== "QA" ||
        $manifest["target_server"] !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Backup does not belong to frontend QA."
        );
    }

    $entryFile = $manifest["entry_file"];

    if (
        !preg_match('/^[a-zA-Z0-9_.-]+$/', $entryFile) ||
        $entryFile === "." ||
        $entryFile === ".." ||
        !is_file($latestBackup . "/" . $entryFile) ||
        is_link($latestBackup . "/" . $entryFile)
    ) {
        throw new RuntimeException(
            "Backup entry file missing or unsafe."
        );
    }

    // Verify backup contents before changing the target.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $latestBackup,
            FilesystemIterator::SKIP_DOTS
        ),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        if (
            $item->isLink() ||
            (!$item->isFile() && !$item->isDir())
        ) {
            throw new RuntimeException(
                "Unsafe file found in rollback backup."
            );
        }
    }

    // Store backup metadata for deployment logging.
    foreach ($rollbackInfo as $field => $defaultValue) {
        if (isset($manifest[$field])) {
            $rollbackInfo[$field] = $manifest[$field];
        }
    }

    echo "SUCCESS: Backup manifest validated\n";
    echo "Restoring version: " . $rollbackInfo["version"] . "\n";

    // Preserve the current installation.
    $recoveryDir =
        $targetRoot . "/frontend-qa-recovery-" .
        bin2hex(random_bytes(8));

    if (file_exists($recoveryDir) || is_link($recoveryDir)) {
        throw new RuntimeException(
            "Recovery directory already exists."
        );
    }

    if (!rename($targetDir, $recoveryDir)) {
        throw new RuntimeException(
            "Could not preserve current installation."
        );
    }

    $currentPreserved = true;

    echo "SUCCESS: Current installation preserved\n";
    echo "Recovery: " . basename($recoveryDir) . "\n";

    // Restore the previous deployment.
    if (!rename($latestBackup, $targetDir)) {
        throw new RuntimeException(
            "Could not restore previous QA deployment."
        );
    }

    $rollbackCompleted = true;

    echo "SUCCESS: Previous application restored\n";
    echo "Version: " . $rollbackInfo["version"] . "\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";

    // Record successful rollback.
    try {
        logDeployment(
            $rollbackInfo["deployment_id"],
            $rollbackInfo["bundle_name"],
            $rollbackInfo["version"],
            "QA",
            "frontend-qa",
            "ROLLBACK_SUCCESS",
            "QA application restored from backup: " .
            basename($latestBackup)
        );

        echo "SUCCESS: Rollback logged\n";

    } catch (Throwable $logError) {
        echo "WARNING: Could not record rollback success: " .
             $logError->getMessage() . "\n";
    }

    echo "Rollback completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    // Recover the original application if restoration failed.
    if (
        $currentPreserved &&
        !$rollbackCompleted &&
        $recoveryDir !== null &&
        $targetDir !== null &&
        is_dir($recoveryDir)
    ) {
        echo "Attempting automatic recovery...\n";

        if (
            !file_exists($targetDir) &&
            !is_link($targetDir) &&
            rename($recoveryDir, $targetDir)
        ) {
            echo "SUCCESS: Original application restored\n";
        } else {
            echo "ERROR: Automatic recovery failed.\n";
            echo "Current application preserved at: " .
                 $recoveryDir . "\n";
        }
    }

    // Record failed rollback.
    try {
        logDeployment(
            $rollbackInfo["deployment_id"],
            $rollbackInfo["bundle_name"],
            $rollbackInfo["version"],
            "QA",
            "frontend-qa",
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
