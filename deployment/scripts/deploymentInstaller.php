<?php

require_once __DIR__ . "/deploymentLogger.php";
echo "Git Happens Deployment Installer\n";
echo "Environment: QA\n";
echo "Mode: LOCAL TEST ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$packageName = "qa-test-v1";

$packageDir = $baseDir . "/packages/" . $packageName;
$manifestFile = $packageDir . "/manifest.json";
$targetDir = $baseDir . "/local-test/frontend-qa";
$stagingDir = $baseDir . "/staging/frontend-qa";
$backupDir = $baseDir . "/backups";

function copyDirectory($source, $destination) {
    if (!is_dir($source) || is_link($source)) {
        throw new Exception("Invalid source directory.");
    }

    if (!is_dir($destination) && !mkdir($destination, 0775, true)) {
        throw new Exception("Cannot create directory: " . $destination);
    }

    $items = new FilesystemIterator($source);

    foreach ($items as $item) {
        $sourcePath = $item->getPathname();
        $destinationPath = $destination . "/" . $item->getFilename();

        if ($item->isLink()) {
            throw new Exception("Symbolic links are not allowed.");
        }

        if ($item->isDir()) {
            copyDirectory($sourcePath, $destinationPath);
        } elseif ($item->isFile()) {
            if (!copy($sourcePath, $destinationPath)) {
                throw new Exception("Failed to copy: " . $item->getFilename());
            }
        } else {
            throw new Exception("Unsupported package item.");
        }
    }
}

try {
    // Validate package and manifest.
    if (!is_dir($packageDir) || !is_file($manifestFile)) {
        throw new Exception("Package or manifest missing.");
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

    // Prepare directories.
    foreach ([$stagingDir, $backupDir, dirname($targetDir)] as $dir) {
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            throw new Exception("Cannot create deployment directory.");
        }
    }

    // Staging must be empty before copying new files.
    if (count(scandir($stagingDir)) > 2) {
        throw new Exception("Staging directory is not empty.");
    }

    copyDirectory($packageDir, $stagingDir);

    echo "SUCCESS: Package copied to staging\n";

    // Back up the complete existing application.
    if (is_dir($targetDir)) {
        $backupPath = $backupDir . "/frontend-qa-" .
            date("Ymd-His") . "-" . bin2hex(random_bytes(4));

        if (!rename($targetDir, $backupPath)) {
            throw new Exception("Could not back up previous installation.");
        }

        echo "SUCCESS: Previous application backed up\n";
    }

// Activate the staged application.
$simulateFailure = false; // LOCAL TEST ONLY

if ($simulateFailure || !rename($stagingDir, $targetDir)) {
    echo "ERROR: New application activation failed.\n";

    // Restore the previous installation if a backup exists.
    if (isset($backupPath) && is_dir($backupPath)) {

        echo "Attempting automatic recovery...\n";

        if (!rename($backupPath, $targetDir)) {
            throw new Exception(
                "Automatic recovery failed. Previous application is preserved at: " .
                $backupPath
            );
        }

        echo "SUCCESS: Previous application restored automatically.\n";
    }

    throw new Exception(
        "Deployment failed. New application was not installed."
    );
}
    echo "SUCCESS: Complete application installed locally\n";
    echo "Version: " . $manifest["version"] . "\n";
    echo "Target: frontend-qa (LOCAL SIMULATION)\n";
    echo "Deployment completed.\n";

logDeployment(
    $manifest["deployment_id"],
    $manifest["bundle_name"],
    $manifest["version"],
    $manifest["environment"],
    $manifest["target_server"],
    "SUCCESS",
    "Application installed successfully in local QA simulation"
);



} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

// Record the failed deployment.
try {
    logDeployment(
        $manifest["deployment_id"] ?? "unknown",
        $manifest["bundle_name"] ?? $packageName,
        $manifest["version"] ?? "unknown",
        $manifest["environment"] ?? "QA",
        $manifest["target_server"] ?? "frontend-qa",
        "FAILED",
        $e->getMessage()
    );

    echo "Deployment failure recorded in log.\n";

} catch (Throwable $logError) {
    echo "WARNING: Could not record deployment failure: " .
        $logError->getMessage() . "\n";
}


    // Clean up leftover staging files after a failed deployment.
    if (
        isset($stagingDir, $baseDir) &&
        $stagingDir === $baseDir . "/staging/frontend-qa" &&
        is_dir($stagingDir) &&
        !is_link($stagingDir)
    ) {
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $stagingDir,
                    FilesystemIterator::SKIP_DOTS
                ),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($iterator as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    if (!rmdir($item->getPathname())) {
                        throw new Exception("Could not remove staging directory.");
                    }
                } else {
                    if (!unlink($item->getPathname())) {
                        throw new Exception("Could not remove staging file.");
                    }
                }
            }

            echo "SUCCESS: Staging files cleaned up\n";

        } catch (Throwable $cleanupError) {
            echo "WARNING: Staging cleanup failed: "
                . $cleanupError->getMessage() . "\n";
        }
    }

    exit(1);
}
