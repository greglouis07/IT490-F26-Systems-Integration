
<?php

// Git Happens Local Deployment Installer
// Environment: QA
// Local simulation only.

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Deployment Installer\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$packageName = $argv[1] ?? "";
$manifest = [];

$stagingDir = null;
$backupPath = null;
$targetDir = null;
$backupCreated = false;
$activated = false;

// Simulation switch for recovery testing.
$simulateFailure = false;

// Copy a complete directory, including subdirectories.
function copyDeploymentDirectory($source, $destination)
{
    if (!is_dir($source) || is_link($source)) {
        throw new RuntimeException("Invalid source directory.");
    }

    if (!mkdir($destination, 0775)) {
        throw new RuntimeException(
            "Cannot create destination directory."
        );
    }

    foreach (new FilesystemIterator($source) as $item) {
        $sourcePath = $item->getPathname();
        $destinationPath = $destination . "/" . $item->getFilename();

        if ($item->isLink()) {
            throw new RuntimeException(
                "Symbolic links are not allowed."
            );
        }

        if ($item->isDir()) {
            copyDeploymentDirectory(
                $sourcePath,
                $destinationPath
            );
        } elseif ($item->isFile()) {
            if (!copy($sourcePath, $destinationPath)) {
                throw new RuntimeException(
                    "Could not copy: " . $item->getFilename()
                );
            }
        } else {
            throw new RuntimeException(
                "Unsupported deployment package item."
            );
        }
    }
}

// Remove an incomplete staging directory.
function cleanupDeploymentStaging($path)
{
    if (!is_dir($path) || is_link($path)) {
        throw new RuntimeException(
            "Staging directory is missing or unsafe."
        );
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $path,
            FilesystemIterator::SKIP_DOTS
        ),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        $itemPath = $item->getPathname();

        if ($item->isDir() && !$item->isLink()) {
            if (!rmdir($itemPath)) {
                throw new RuntimeException(
                    "Could not remove staging subdirectory."
                );
            }
        } else {
            if (!unlink($itemPath)) {
                throw new RuntimeException(
                    "Could not remove staging file."
                );
            }
        }
    }

    if (!rmdir($path)) {
        throw new RuntimeException(
            "Could not remove staging directory."
        );
    }
}

// Execute an existing PHP deployment script.
function runLocalValidator($script, $packageName)
{
    if (!is_file($script)) {
        throw new RuntimeException(
            "Deployment validator not found."
        );
    }

    $command =
        escapeshellarg(PHP_BINARY) . " " .
        escapeshellarg($script) . " " .
        escapeshellarg($packageName);

    $output = [];
    $exitCode = 0;

    exec($command . " 2>&1", $output, $exitCode);

    echo implode("\n", $output) . "\n";

    if ($exitCode !== 0) {
        throw new RuntimeException(
            "Deployment package validation failed."
        );
    }
}

try {
    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // Read local deployment configuration.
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

    // This installer must never execute a remote deployment.
    if (
        ($settings["DEPLOYMENT_MODE"] ?? "") !== "local" ||
        ($settings["ENVIRONMENT"] ?? "") !== "QA" ||
        ($settings["TARGET_SERVER"] ?? "") !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Local QA deployment is not enabled."
        );
    }

    // Restrict installations to the known local test path.
    $localTarget = trim(
        $settings["LOCAL_TARGET"] ?? "",
        "\"' "
    );

    if ($localTarget !== "local-test/frontend-qa") {
        throw new RuntimeException(
            "Unsafe local deployment destination."
        );
    }

    $targetDir = $baseDir . "/" . $localTarget;
    $backupDir = $baseDir . "/backups";
    $stagingRoot = $baseDir . "/staging";

    // Validate the requested package.
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)) {
        throw new RuntimeException(
            "Invalid or missing deployment package name."
        );
    }

    $packageDir = $baseDir . "/packages/" . $packageName;
    $manifestFile = $packageDir . "/manifest.json";

    if (
        !is_dir($packageDir) ||
        is_link($packageDir) ||
        !is_file($manifestFile) ||
        is_link($manifestFile)
    ) {
        throw new RuntimeException(
            "Deployment package or manifest missing or unsafe."
        );
    }

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($manifest) ||
        ($manifest["bundle_name"] ?? null) !== $packageName ||
        ($manifest["environment"] ?? null) !== "QA" ||
        ($manifest["target_server"] ?? null) !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Deployment manifest validation failed."
        );
    }

    // Run the shared validator.
    runLocalValidator(
        __DIR__ . "/deploymentValidator.php",
        $packageName
    );

    echo "SUCCESS: Deployment package validated\n";

    // Prepare local-only directories.
    foreach (
        [
            $baseDir . "/local-test",
            $backupDir,
            $stagingRoot
        ] as $directory
    ) {
        if (is_link($directory)) {
            throw new RuntimeException(
                "Unsafe deployment directory."
            );
        }

        if (
            !is_dir($directory) &&
            !mkdir($directory, 0775, true)
        ) {
            throw new RuntimeException(
                "Could not create deployment directory."
            );
        }
    }

    if (is_link($targetDir)) {
        throw new RuntimeException(
            "Target directory cannot be a symbolic link."
        );
    }

    if (file_exists($targetDir) && !is_dir($targetDir)) {
        throw new RuntimeException(
            "Local deployment target is not a directory."
        );
    }

    // Create unique staging and backup paths.
    $uniqueId = bin2hex(random_bytes(8));

    $stagingDir =
        $stagingRoot . "/frontend-qa-" . $uniqueId;

    $backupPath =
        $backupDir . "/frontend-qa-" .
        date("Ymd-His") . "-" . $uniqueId;

    if (
        file_exists($stagingDir) ||
        file_exists($backupPath)
    ) {
        throw new RuntimeException(
            "Deployment directory already exists."
        );
    }

    // Copy all package files to staging.
    copyDeploymentDirectory(
        $packageDir,
        $stagingDir
    );

    echo "SUCCESS: Package copied to staging\n";

    // Verify the staged manifest and entry file.
    $entryFile = $manifest["entry_file"] ?? "";

    if (
        !is_string($entryFile) ||
        !preg_match('/^[a-zA-Z0-9_.-]+$/', $entryFile) ||
        !is_file($stagingDir . "/" . $entryFile) ||
        !is_file($stagingDir . "/manifest.json")
    ) {
        throw new RuntimeException(
            "Staged package verification failed."
        );
    }

    echo "SUCCESS: Staged package verified\n";

    // Back up the entire previous application.
    if (is_dir($targetDir)) {
        if (!rename($targetDir, $backupPath)) {
            throw new RuntimeException(
                "Could not back up existing QA application."
            );
        }

        $backupCreated = true;

        echo "SUCCESS: Previous installation backed up\n";
        echo "Backup: " . basename($backupPath) . "\n";
    } else {
        echo "INFO: No previous installation to back up\n";
    }

    // Activate the staged application.
    if (
        $simulateFailure ||
        !rename($stagingDir, $targetDir)
    ) {
        throw new RuntimeException(
            "New application activation failed."
        );
    }

    $activated = true;
    $stagingDir = null;

    echo "SUCCESS: Complete application installed locally\n";
    echo "Version: " . $manifest["version"] . "\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";

    // Logging errors should not undo a successful installation.
    try {
        logDeployment(
            $manifest["deployment_id"],
            $packageName,
            $manifest["version"],
            "QA",
            "frontend-qa",
            "SUCCESS",
            "Application installed in local QA simulation"
        );

        echo "SUCCESS: Deployment logged\n";
    } catch (Throwable $logError) {
        echo "WARNING: Could not write success log: " .
             $logError->getMessage() . "\n";
    }

    echo "Deployment completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    // Restore the previous application if activation failed.
    if (
        $backupCreated &&
        !$activated &&
        $backupPath !== null &&
        is_dir($backupPath)
    ) {
        echo "Attempting automatic recovery...\n";

        if (
            $targetDir !== null &&
            !file_exists($targetDir) &&
            !is_link($targetDir) &&
            rename($backupPath, $targetDir)
        ) {
            echo "SUCCESS: Previous application restored\n";
        } else {
            echo "ERROR: Automatic recovery could not be completed.\n";
            echo "Backup preserved at: " . $backupPath . "\n";
        }
    }

    // Record the failure.
    try {
        logDeployment(
            $manifest["deployment_id"] ?? "unknown",
            $packageName ?: "unknown",
            $manifest["version"] ?? "unknown",
            "QA",
            "frontend-qa",
            "FAILED",
            $e->getMessage()
        );

        echo "Deployment failure recorded in log.\n";
    } catch (Throwable $logError) {
        echo "WARNING: Could not record deployment failure: " .
             $logError->getMessage() . "\n";
    }

    // Clean up staging from this deployment attempt only.
    if ($stagingDir !== null && is_dir($stagingDir)) {
        try {
            cleanupDeploymentStaging($stagingDir);
            echo "SUCCESS: Staging files cleaned up\n";
        } catch (Throwable $cleanupError) {
            echo "WARNING: Staging cleanup failed: " .
                 $cleanupError->getMessage() . "\n";
        }
    }

    exit(1);
}
