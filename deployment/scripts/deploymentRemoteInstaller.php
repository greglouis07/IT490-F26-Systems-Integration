
<?php

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Remote Deployment Installer\n";
echo "Environment: QA\n";

$baseDir = realpath(__DIR__ . "/..");
$configFile = $baseDir . "/config/deploymentTargets.ini";

// Keep remote transfers disabled until QA is ready.
$transferEnabled = false;

$packageName = $argv[1] ?? "";
$manifest = [];
$remoteStaging = null;
$sshTarget = null;
$sshOptions = "-o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=5";

function runDeploymentCommand($command)
{
    $output = [];
    $exitCode = 0;

    exec($command . " 2>&1", $output, $exitCode);

    return [
        "exitCode" => $exitCode,
        "output" => implode("\n", $output)
    ];
}

function runRemoteSSH($sshTarget, $sshOptions, $script)
{
    return runDeploymentCommand(
        "ssh " . $sshOptions . " " .
        escapeshellarg($sshTarget) . " " .
        escapeshellarg($script)
    );
}

try {
    // Load deployment configuration.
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
    $mode = $settings["DEPLOYMENT_MODE"] ?? "disabled";

    // Never report a disabled deployment as successful.
    if ($mode !== "remote" || !$transferEnabled) {
        throw new RuntimeException(
            "Remote deployment is disabled. No files transferred."
        );
    }

    echo "Deployment mode: REMOTE\n";

    // Validate the requested package name.
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)) {
        throw new RuntimeException(
            "Invalid deployment package name."
        );
    }

    $packageDir = $baseDir . "/packages/" . $packageName;
    $manifestFile = $packageDir . "/manifest.json";

    if (!is_dir($packageDir) || !is_file($manifestFile)) {
        throw new RuntimeException(
            "Deployment package or manifest missing."
        );
    }

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($manifest)) {
        throw new RuntimeException(
            "Invalid deployment manifest."
        );
    }

    // Run full package validation.
    $validator = __DIR__ . "/deploymentValidator.php";

    if (!is_file($validator)) {
        throw new RuntimeException(
            "Deployment validator not found."
        );
    }

    $validationCommand =
        escapeshellarg(PHP_BINARY) . " " .
        escapeshellarg($validator) . " " .
        escapeshellarg($packageName);

    $validationResult = runDeploymentCommand(
        $validationCommand
    );

    echo $validationResult["output"] . "\n";

    if ($validationResult["exitCode"] !== 0) {
        throw new RuntimeException(
            "Deployment package validation failed."
        );
    }

    echo "SUCCESS: Deployment package validated\n";

    // Read QA server information.
    $remoteHost = $settings["REMOTE_HOST"] ?? "";
    $remoteUser = $settings["REMOTE_USER"] ?? "";
    $remotePath = rtrim(
        $settings["REMOTE_PATH"] ?? "",
        "/"
    );

    // Validate server and path settings.
    if (
        !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_.-]*$/', $remoteHost) ||
        !preg_match('/^[a-z_][a-zA-Z0-9_-]*$/', $remoteUser) ||
        !preg_match('#^/var/www/[a-zA-Z0-9_./-]+$#', $remotePath) ||
        in_array("..", explode("/", $remotePath), true)
    ) {
        throw new RuntimeException(
            "Invalid remote server configuration."
        );
    }

    $sshTarget = $remoteUser . "@" . $remoteHost;

    echo "SUCCESS: Remote QA configuration verified\n";
    echo "Remote server: " . $remoteHost . "\n";
    echo "Remote destination: " . $remotePath . "\n";

    // Use unique staging and backup directories.
    $uniqueId = bin2hex(random_bytes(8));

    $remoteStaging =
        $remotePath . ".staging-" . $uniqueId;

    $remoteBackup =
        $remotePath . ".backup-" .
        date("Ymd-His") . "-" . $uniqueId;

    // Verify the destination parent directory exists.
    $parentDir = dirname($remotePath);

    $preflightScript =
        "set -eu\n" .
        "test -d " . escapeshellarg($parentDir) . "\n" .
        "test ! -L " . escapeshellarg($remotePath) . "\n" .
        "test ! -e " . escapeshellarg($remoteStaging) . "\n" .
        "test ! -e " . escapeshellarg($remoteBackup) . "\n";

    $preflight = runRemoteSSH(
        $sshTarget,
        $sshOptions,
        $preflightScript
    );

    if ($preflight["exitCode"] !== 0) {
        throw new RuntimeException(
            "Remote destination preflight failed: " .
            $preflight["output"]
        );
    }

    echo "SUCCESS: Remote destination preflight passed\n";

    // Create the staging directory.
    $createResult = runRemoteSSH(
        $sshTarget,
        $sshOptions,
        "mkdir -- " . escapeshellarg($remoteStaging)
    );

    if ($createResult["exitCode"] !== 0) {
        throw new RuntimeException(
            "Could not create remote staging directory: " .
            $createResult["output"]
        );
    }

    echo "SUCCESS: Remote staging directory created\n";

    // Transfer the complete deployment package.
    $transferCommand =
        "scp " . $sshOptions . " -r " .
        escapeshellarg($packageDir . "/.") . " " .
        escapeshellarg(
            $sshTarget . ":" . $remoteStaging . "/"
        );

    $transferResult = runDeploymentCommand(
        $transferCommand
    );

    if ($transferResult["exitCode"] !== 0) {
        throw new RuntimeException(
            "Remote package transfer failed: " .
            $transferResult["output"]
        );
    }

    echo "SUCCESS: Package transferred to QA staging\n";

    // Verify required files on the destination.
    $remoteValidationScript =
        "set -eu\n" .
        "test -f " .
        escapeshellarg($remoteStaging . "/manifest.json") .
        "\n" .
        "test -f " .
        escapeshellarg($remoteStaging . "/index.html") .
        "\n";

    $remoteValidation = runRemoteSSH(
        $sshTarget,
        $sshOptions,
        $remoteValidationScript
    );

    if ($remoteValidation["exitCode"] !== 0) {
        throw new RuntimeException(
            "Remote staged package verification failed."
        );
    }

    echo "SUCCESS: Staged package verified\n";

    // Perform backup and activation in one SSH operation.
    // If activation fails, restore the previous website.
    $activationScript =
        "set -eu\n" .
        "TARGET=" . escapeshellarg($remotePath) . "\n" .
        "STAGING=" . escapeshellarg($remoteStaging) . "\n" .
        "BACKUP=" . escapeshellarg($remoteBackup) . "\n" .
        "HAD_BACKUP=0\n" .
        "if [ -L \"\$TARGET\" ]; then\n" .
        "    echo 'ERROR: Target is a symbolic link'\n" .
        "    exit 1\n" .
        "fi\n" .
        "if [ -e \"\$TARGET\" ]; then\n" .
        "    if [ ! -d \"\$TARGET\" ]; then\n" .
        "        echo 'ERROR: Target is not a directory'\n" .
        "        exit 1\n" .
        "    fi\n" .
        "    mv -- \"\$TARGET\" \"\$BACKUP\"\n" .
        "    HAD_BACKUP=1\n" .
        "    echo 'BACKUP_CREATED'\n" .
        "fi\n" .
        "if mv -- \"\$STAGING\" \"\$TARGET\"; then\n" .
        "    echo 'ACTIVATION_SUCCESS'\n" .
        "else\n" .
        "    echo 'ACTIVATION_FAILED'\n" .
        "    if [ \"\$HAD_BACKUP\" -eq 1 ]; then\n" .
        "        if mv -- \"\$BACKUP\" \"\$TARGET\"; then\n" .
        "            echo 'RECOVERY_SUCCESS'\n" .
        "        else\n" .
        "            echo 'RECOVERY_FAILED'\n" .
        "        fi\n" .
        "    fi\n" .
        "    exit 1\n" .
        "fi\n";

    echo "Starting remote backup and activation...\n";

    $activationResult = runRemoteSSH(
        $sshTarget,
        $sshOptions,
        $activationScript
    );

    echo $activationResult["output"] . "\n";

    if (
        $activationResult["exitCode"] !== 0 ||
        !str_contains(
            $activationResult["output"],
            "ACTIVATION_SUCCESS"
        )
    ) {
        throw new RuntimeException(
            "Remote activation failed. Inspect recovery output."
        );
    }

    // Staging was renamed into the live target on success.
    $remoteStaging = null;

    echo "SUCCESS: QA website activated\n";
    echo "Version: " . ($manifest["version"] ?? "unknown") . "\n";
    echo "Remote target: " . $remotePath . "\n";

    // Log successful deployment.
    logDeployment(
        $manifest["deployment_id"] ?? "unknown",
        $packageName,
        $manifest["version"] ?? "unknown",
        "QA",
        "frontend-qa",
        "SUCCESS",
        "Remote QA deployment activated on " . $remoteHost
    );

    echo "SUCCESS: Deployment logged\n";
    echo "Remote deployment completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    // Log failed deployment.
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
        echo "WARNING: Deployment logging failed: " .
             $logError->getMessage() . "\n";
    }

    // Best-effort staging cleanup.
    // Only remove the unique staging path generated by this run.
    if ($remoteStaging !== null && $sshTarget !== null) {
        $cleanupResult = runRemoteSSH(
            $sshTarget,
            $sshOptions,
            "if [ -d " . escapeshellarg($remoteStaging) .
            " ] && [ ! -L " . escapeshellarg($remoteStaging) .
            " ]; then rm -rf -- " .
            escapeshellarg($remoteStaging) . "; fi"
        );

        if ($cleanupResult["exitCode"] === 0) {
            echo "Staging cleanup attempted.\n";
        } else {
            echo "WARNING: Staging cleanup could not be confirmed.\n";
        }
    }

    exit(1);
}
