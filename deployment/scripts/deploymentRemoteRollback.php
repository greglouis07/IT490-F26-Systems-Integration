<?php

// Git Happens Remote Deployment Rollback
// Environment: QA
// Remote rollback is disabled until validated.

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Remote Deployment Rollback\n";
echo "Environment: QA\n";

$baseDir = realpath(__DIR__ . "/..");
$configFile = $baseDir . "/config/deploymentTargets.ini";

$rollbackEnabled = false;
$discoveryTestOnly = true;

try {
    if ($baseDir === false || !is_file($configFile)) {
        throw new RuntimeException(
            "Deployment configuration not found."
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

if (
    ($settings["DEPLOYMENT_MODE"] ?? "") !== "remote" ||
    (!$rollbackEnabled && !$discoveryTestOnly)
    ) {
        throw new RuntimeException(
            "Remote rollback is disabled. No files modified."
        );
    }

    echo "Remote rollback configuration verified.\n";

// Verify the intended remote QA server.
$remoteHost = $settings["REMOTE_HOST"] ?? "";
$remoteUser = $settings["REMOTE_USER"] ?? "";
$remotePath = rtrim($settings["REMOTE_PATH"] ?? "", "/");

if (
    $remoteHost !== "100.114.115.98" ||
    $remoteUser !== "mark" ||
    $remotePath !== "/var/www/frontend-qa/current"
) {
    throw new RuntimeException("Unexpected remote QA destination.");
}

$sshTarget = $remoteUser . "@" . $remoteHost;

// Locate backup manifests without changing remote files.
$remoteCommand =
    'for f in /var/www/frontend-qa/current.backup-*/manifest.json; do ' .
    'if [ -f "$f" ]; then echo "$f"; fi; ' .
    'done';

$command =
    "ssh -o BatchMode=yes -o StrictHostKeyChecking=yes " .
    escapeshellarg($sshTarget) . " " .
    escapeshellarg($remoteCommand);

$output = [];
$exitCode = 0;

exec($command . " 2>&1", $output, $exitCode);

if ($exitCode !== 0 || empty($output)) {
    throw new RuntimeException("Could not locate remote QA backups.");
}

echo "SUCCESS: Remote QA backup manifests found\n";

foreach ($output as $backupManifest) {
    echo $backupManifest . "\n";
}

// Validate the newest available backup.
rsort($output, SORT_STRING);

$backupManifest = $output[0];
$backupDir = dirname($backupManifest);

// Verify the backup directory is within the expected QA location.
if (
    !preg_match(
        '#^/var/www/frontend-qa/current\.backup-\d{8}-\d{6}-[a-f0-9]{16}$#',
        $backupDir
    )
) {
    throw new RuntimeException(
        "Unexpected remote QA backup directory."
    );
}

$validationScript =
    "set -eu\n" .
    "BACKUP=" . escapeshellarg($backupDir) . "\n" .
    "test -d \"\$BACKUP\"\n" .
    "test ! -L \"\$BACKUP\"\n" .
    "test -f \"\$BACKUP/manifest.json\"\n" .
    "test ! -L \"\$BACKUP/manifest.json\"\n" .
    "test -f \"\$BACKUP/index.html\"\n" .
    "test ! -L \"\$BACKUP/index.html\"\n" .
    "cat \"\$BACKUP/manifest.json\"\n";

$validationCommand =
    "ssh -o BatchMode=yes -o StrictHostKeyChecking=yes " .
    escapeshellarg($sshTarget) . " " .
    escapeshellarg($validationScript);

$validationOutput = [];
$validationExitCode = 0;

exec(
    $validationCommand . " 2>&1",
    $validationOutput,
    $validationExitCode
);

if ($validationExitCode !== 0) {
    throw new RuntimeException(
        "Remote backup validation failed."
    );
}

$manifest = json_decode(
    implode("\n", $validationOutput),
    true,
    512,
    JSON_THROW_ON_ERROR
);

if (
    !is_array($manifest) ||
    ($manifest["environment"] ?? "") !== "QA" ||
    ($manifest["target_server"] ?? "") !== "frontend-qa" ||
    empty($manifest["deployment_id"]) ||
    empty($manifest["bundle_name"]) ||
    empty($manifest["version"]) ||
    ($manifest["entry_file"] ?? "") !== "index.html"
) {
    throw new RuntimeException(
        "Remote backup manifest is invalid."
    );
}

echo "SUCCESS: Remote backup validated\n";

// Check every backup file and directory for unsafe file types.
$safetyScript =
    "set -eu\n" .
    "BACKUP=" . escapeshellarg($backupDir) . "\n" .
    "test -d \"\$BACKUP\"\n" .
    "test ! -L \"\$BACKUP\"\n" .
    "if find \"\$BACKUP\" \\( -type l -o \\( ! -type f -a ! -type d \\) \\) " .
    "-print -quit | grep -q .; then\n" .
    "    echo 'ERROR: Unsafe file found in backup'\n" .
    "    exit 1\n" .
    "fi\n" .
    "echo 'BACKUP_FILES_SAFE'\n";

$safetyCommand =
    "ssh -o BatchMode=yes -o StrictHostKeyChecking=yes " .
    escapeshellarg($sshTarget) . " " .
    escapeshellarg($safetyScript);

$safetyOutput = [];
$safetyExitCode = 0;

exec(
    $safetyCommand . " 2>&1",
    $safetyOutput,
    $safetyExitCode
);

if (
    $safetyExitCode !== 0 ||
    !in_array("BACKUP_FILES_SAFE", $safetyOutput, true)
) {
    throw new RuntimeException(
        "Remote backup contains unsafe files or could not be verified."
    );
}

echo "SUCCESS: All remote backup files verified safe\n";

echo "Backup version: " . $manifest["version"] . "\n";
echo "Backup directory: " . $backupDir . "\n";

if ($discoveryTestOnly) {
    echo "Validation test complete. No files modified.\n";
    exit(0);
}

// Never modify remote files unless rollback is explicitly enabled.
if (!$rollbackEnabled) {
    throw new RuntimeException(
        "Remote rollback is disabled. No files modified."
    );
}

// Preserve the current version in a unique recovery directory.
$recoveryDir = $remotePath . ".recovery-" . bin2hex(random_bytes(8));

// Execute rollback and recovery in one SSH operation.
$rollbackScript =
    "set -eu\n" .
    "TARGET=" . escapeshellarg($remotePath) . "\n" .
    "BACKUP=" . escapeshellarg($backupDir) . "\n" .
    "RECOVERY=" . escapeshellarg($recoveryDir) . "\n" .
    "test -d \"\$TARGET\"\n" .
    "test ! -L \"\$TARGET\"\n" .
    "test -d \"\$BACKUP\"\n" .
    "test ! -L \"\$BACKUP\"\n" .
    "test ! -e \"\$RECOVERY\"\n" .
    "test ! -L \"\$RECOVERY\"\n" .
    "mv -- \"\$TARGET\" \"\$RECOVERY\"\n" .
    "echo 'CURRENT_VERSION_PRESERVED'\n" .
    "if mv -- \"\$BACKUP\" \"\$TARGET\"; then\n" .
    "    echo 'ROLLBACK_SUCCESS'\n" .
    "else\n" .
    "    echo 'ROLLBACK_FAILED'\n" .
    "    if mv -- \"\$RECOVERY\" \"\$TARGET\"; then\n" .
    "        echo 'RECOVERY_SUCCESS'\n" .
    "    else\n" .
    "        echo 'RECOVERY_FAILED'\n" .
    "    fi\n" .
    "    exit 1\n" .
    "fi\n";

$rollbackCommand =
    "ssh -o BatchMode=yes -o StrictHostKeyChecking=yes " .
    escapeshellarg($sshTarget) . " " .
    escapeshellarg($rollbackScript);

$rollbackOutput = [];
$rollbackExitCode = 0;

exec(
    $rollbackCommand . " 2>&1",
    $rollbackOutput,
    $rollbackExitCode
);

echo implode("\n", $rollbackOutput) . "\n";

if (
    $rollbackExitCode !== 0 ||
    !in_array("ROLLBACK_SUCCESS", $rollbackOutput, true)
) {
    throw new RuntimeException(
        "Remote rollback failed. Check recovery output."
    );
}

echo "SUCCESS: Previous QA version restored\n";
echo "Restored version: " . $manifest["version"] . "\n";
echo "Current version preserved at: " . $recoveryDir . "\n";

logDeployment(
    $manifest["deployment_id"],
    $manifest["bundle_name"],
    $manifest["version"],
    "QA",
    "frontend-qa",
    "ROLLBACK_SUCCESS",
    "Remote QA rollback restored backup on " . $remoteHost
);

echo "SUCCESS: Remote rollback logged\n";
echo "Remote rollback completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    // Record failed rollback attempts.
    try {
        if ($rollbackEnabled && !$discoveryTestOnly) {
            logDeployment(
                $manifest["deployment_id"] ?? "unknown",
                $manifest["bundle_name"] ?? "unknown",
                $manifest["version"] ?? "unknown",
                "QA",
                "frontend-qa",
                "ROLLBACK_FAILED",
                $e->getMessage()
            );

            echo "Rollback failure recorded in log.\n";
        }
    } catch (Throwable $logError) {
        echo "WARNING: Rollback logging failed: " .
             $logError->getMessage() . "\n";
    }

    exit(1);
}
