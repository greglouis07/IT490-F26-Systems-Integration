
<?php

// Git Happens Remote Deployment Installer
// Supports approved QA deployment targets only.

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Remote Deployment Installer\n";
echo "Environment: QA\n";

$baseDir = realpath(__DIR__ . "/..");
$configFile = $baseDir
    ? $baseDir . "/config/deploymentTargets.ini"
    : null;

// Master safety switch.
$transferEnabled = true;

// Command-line arguments:
// php deploymentRemoteInstaller.php packageName QA
// php deploymentRemoteInstaller.php packageName BACKEND_QA
// php deploymentRemoteInstaller.php packageName DMZ_QA

$packageName = $argv[1] ?? "";
$targetSection = $argv[2] ?? "QA";

$manifest = [];
$remoteStaging = null;
$sshTarget = null;

$sshOptions =
    "-o BatchMode=yes " .
    "-o StrictHostKeyChecking=yes " .
    "-o ConnectTimeout=5";

// Explicitly approved QA targets.
$allowedSections = [
    "QA" => [
        "server" => "frontend-qa",
        "component" => "frontend",
        "host" => "100.114.115.98",
        "user" => "mark",
        "path" => "/var/www/frontend-qa/current"
    ],

    "BACKEND_QA" => [
        "server" => "backend-qa",
        "component" => "backend",
        "host" => "100.110.127.37",
        "user" => "aleen",
        "path" => "/home/aleen/deployments/backend-qa/current"
    ],

"DMZ_QA" => [
    "server" => "dmz-qa",
    "component" => "dmz",
    "host" => "100.82.213.125",
    "user" => "rahul",
    "path" => "/home/rahul/deployments/dmz-qa/current"
]
];

// Execute a shell command and capture its result.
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

// Execute a command over SSH.
function runRemoteSSH($sshTarget, $sshOptions, $script)
{
    return runDeploymentCommand(
        "ssh " . $sshOptions . " " .
        escapeshellarg($sshTarget) . " " .
        escapeshellarg($script)
    );
}

try {

    // --------------------------------------------------
    // 1. Validate selected deployment target
    // --------------------------------------------------

    if (!isset($allowedSections[$targetSection])) {
        throw new RuntimeException(
            "Unsupported deployment target."
        );
    }

    $expectedTarget = $allowedSections[$targetSection];

    echo "Selected target: " .
        $expectedTarget["server"] . "\n";

    echo "Component: " .
        $expectedTarget["component"] . "\n";

    // --------------------------------------------------
    // 2. Load deployment configuration
    // --------------------------------------------------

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

    if (
        $config === false ||
        !isset($config[$targetSection])
    ) {
        throw new RuntimeException(
            "Invalid deployment target configuration."
        );
    }

    $settings = $config[$targetSection];

    // Confirm that the configuration describes
    // the expected environment and server.
    if (
        ($settings["ENVIRONMENT"] ?? "") !== "QA" ||
        ($settings["TARGET_SERVER"] ?? "") !==
            $expectedTarget["server"] ||
        ($settings["COMPONENT"] ??
            $expectedTarget["component"]) !==
            $expectedTarget["component"]
    ) {
        throw new RuntimeException(
            "Deployment target configuration mismatch."
        );
    }

    $deploymentMode =
        $settings["DEPLOYMENT_MODE"] ?? "disabled";

    // Reject disabled targets before any transfer.
    if (
        $deploymentMode !== "remote" ||
        !$transferEnabled
    ) {
        throw new RuntimeException(
            "Remote deployment is disabled. No files transferred."
        );
    }

    echo "Deployment mode: REMOTE\n";

    // --------------------------------------------------
    // 3. Validate deployment package
    // --------------------------------------------------

    if (
        !preg_match(
            '/^[a-zA-Z0-9_-]+$/',
            $packageName
        )
    ) {
        throw new RuntimeException(
            "Invalid deployment package name."
        );
    }

    $packageDir =
        $baseDir . "/packages/" . $packageName;

    $manifestFile =
        $packageDir . "/manifest.json";

    if (
        !is_dir($packageDir) ||
        !is_file($manifestFile)
    ) {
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

    if (
        !is_array($manifest) ||
        array_is_list($manifest)
    ) {
        throw new RuntimeException(
            "Invalid deployment manifest."
        );
    }

    // Match the package to the selected QA server.
    if (
        ($manifest["environment"] ?? "") !== "QA" ||
        ($manifest["target_server"] ?? "") !==
            $expectedTarget["server"] ||
        ($manifest["bundle_name"] ?? "") !== $packageName
    ) {
        throw new RuntimeException(
            "Package does not match selected deployment target."
        );
    }

    // Keep compatibility with existing frontend
    // packages that don't contain a component field.
    // Require the field for all other components.
    $manifestComponent =
        $manifest["component"] ?? null;

    if (
        $manifestComponent === null &&
        $targetSection === "QA"
    ) {
        $manifestComponent = "frontend";
    }

    if (
        $manifestComponent !==
        $expectedTarget["component"]
    ) {
        throw new RuntimeException(
            "Deployment component mismatch."
        );
    }

    echo "SUCCESS: Manifest target verified\n";

    // --------------------------------------------------
    // 4. Run complete package validator
    // --------------------------------------------------

    $validator =
        __DIR__ . "/deploymentValidator.php";

    if (!is_file($validator)) {
        throw new RuntimeException(
            "Deployment validator not found."
        );
    }

    $validationCommand =
        escapeshellarg(PHP_BINARY) . " " .
        escapeshellarg($validator) . " " .
        escapeshellarg($packageName);

    $validationResult =
        runDeploymentCommand($validationCommand);

    echo $validationResult["output"] . "\n";

    if ($validationResult["exitCode"] !== 0) {
        throw new RuntimeException(
            "Deployment package validation failed."
        );
    }

    echo "SUCCESS: Deployment package validated\n";

    // --------------------------------------------------
    // 5. Load and verify remote destination
    // --------------------------------------------------

    $remoteHost = $settings["REMOTE_HOST"] ?? "";
    $remoteUser = $settings["REMOTE_USER"] ?? "";
    $remotePath = rtrim(
        $settings["REMOTE_PATH"] ?? "",
        "/"
    );

    // Require the exact approved host, user and path.
    if (
        $remoteHost !== $expectedTarget["host"] ||
        $remoteUser !== $expectedTarget["user"] ||
        $remotePath !== $expectedTarget["path"]
    ) {
        throw new RuntimeException(
            "Remote destination does not match approved QA configuration."
        );
    }

    $sshTarget =
        $remoteUser . "@" . $remoteHost;

    echo "SUCCESS: Remote configuration verified\n";
    echo "Remote server: " . $remoteHost . "\n";
    echo "Remote destination: " . $remotePath . "\n";

    // --------------------------------------------------
    // 6. Prepare staging and backup directories
    // --------------------------------------------------

    $uniqueId = bin2hex(random_bytes(8));

    $remoteStaging =
        $remotePath . ".staging-" . $uniqueId;

    $remoteBackup =
        $remotePath . ".backup-" .
        date("Ymd-His") . "-" . $uniqueId;

    $parentDir = dirname($remotePath);

    // Make sure the parent exists, is writable,
    // and the destination isn't a symbolic link.
    $preflightScript =
        "set -eu\n" .
        "test -d " .
            escapeshellarg($parentDir) . "\n" .
        "test -w " .
            escapeshellarg($parentDir) . "\n" .
        "test ! -L " .
            escapeshellarg($remotePath) . "\n" .
        "test ! -e " .
            escapeshellarg($remoteStaging) . "\n" .
        "test ! -e " .
            escapeshellarg($remoteBackup) . "\n";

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

    echo "SUCCESS: Remote preflight passed\n";

    // --------------------------------------------------
    // 7. Create remote staging directory
    // --------------------------------------------------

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

    echo "SUCCESS: Remote staging created\n";

    // --------------------------------------------------
    // 8. Transfer deployment package over SCP
    // --------------------------------------------------

    $transferCommand =
        "scp " . $sshOptions . " -r " .
        escapeshellarg($packageDir . "/.") . " " .
        escapeshellarg(
            $sshTarget . ":" . $remoteStaging . "/"
        );

    $transferResult =
        runDeploymentCommand($transferCommand);

    if ($transferResult["exitCode"] !== 0) {
        throw new RuntimeException(
            "Remote package transfer failed: " .
            $transferResult["output"]
        );
    }

    echo "SUCCESS: Package transferred to QA staging\n";

    // --------------------------------------------------
    // 9. Verify staged files by component
    // --------------------------------------------------

    $requiredFiles = [
        "QA" => [
            "manifest.json",
            "index.html"
        ],

        "BACKEND_QA" => [
            "manifest.json",
            "rabbitMQServer.php"
        ],

        "DMZ_QA" => [
            "manifest.json"
        ]
    ];

    if (!isset($requiredFiles[$targetSection])) {
        throw new RuntimeException(
            "Missing target validation rules."
        );
    }

    $remoteValidationScript = "set -eu\n";

    foreach (
        $requiredFiles[$targetSection] as $file
    ) {
        $remoteValidationScript .=
            "test -f " .
            escapeshellarg(
                $remoteStaging . "/" . $file
            ) . "\n";
    }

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

    // --------------------------------------------------
    // 10. Back up existing deployment and activate
    // --------------------------------------------------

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

    // The staging directory has become the live target.
    $remoteStaging = null;

    echo "SUCCESS: QA component activated on " .
        $expectedTarget["server"] . "\n";

    echo "Version: " .
        ($manifest["version"] ?? "unknown") . "\n";

    echo "Remote target: " . $remotePath . "\n";

    // --------------------------------------------------
    // 11. Log successful deployment
    // --------------------------------------------------

    logDeployment(
        $manifest["deployment_id"] ?? "unknown",
        $packageName,
        $manifest["version"] ?? "unknown",
        "QA",
        $expectedTarget["server"],
        "SUCCESS",
        "Remote QA deployment activated on " .
            $remoteHost
    );

    echo "SUCCESS: Deployment logged\n";
    echo "Remote deployment completed.\n";

} catch (Throwable $e) {

    echo "ERROR: " . $e->getMessage() . "\n";

    // --------------------------------------------------
    // 12. Log failed deployment
    // --------------------------------------------------

    try {
        logDeployment(
            $manifest["deployment_id"] ?? "unknown",
            $packageName ?: "unknown",
            $manifest["version"] ?? "unknown",
            "QA",
            $allowedSections[$targetSection]["server"]
                ?? "unknown",
            "FAILED",
            $e->getMessage()
        );

        echo "Deployment failure recorded in log.\n";

    } catch (Throwable $logError) {

        echo "WARNING: Deployment logging failed: " .
            $logError->getMessage() . "\n";
    }

    // --------------------------------------------------
    // 13. Clean up temporary staging directory
    // --------------------------------------------------

    if (
        $remoteStaging !== null &&
        $sshTarget !== null
    ) {

        $cleanupScript =
            "if [ -d " .
            escapeshellarg($remoteStaging) .
            " ] && [ ! -L " .
            escapeshellarg($remoteStaging) .
            " ]; then rm -rf -- " .
            escapeshellarg($remoteStaging) .
            "; fi";

        $cleanupResult = runRemoteSSH(
            $sshTarget,
            $sshOptions,
            $cleanupScript
        );

        if ($cleanupResult["exitCode"] === 0) {
            echo "Staging cleanup attempted.\n";
        } else {
            echo "WARNING: Staging cleanup could not be confirmed.\n";
        }
    }

    exit(1);
}
