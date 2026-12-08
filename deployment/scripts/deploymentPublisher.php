
<?php

// Git Happens Deployment Publisher
// Environment: QA
// Supports frontend, backend, and DMZ QA packages.

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Deployment Publisher\n";
echo "Environment: QA\n";

$baseDir = realpath(__DIR__ . "/..");
$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";
$targetConfigFile = __DIR__ . "/../config/deploymentTargets.ini";

$packageName = $argv[1] ?? "";
$manifest = [];
$connection = null;

// Master publishing switch.
$publishingEnabled = true;

// Approved deployment targets.
$allowedTargets = [
    "frontend-qa" => [
        "section" => "QA",
        "component" => "frontend"
    ],
    "backend-qa" => [
        "section" => "BACKEND_QA",
        "component" => "backend"
    ],
    "dmz-qa" => [
        "section" => "DMZ_QA",
        "component" => "dmz"
    ]
];

echo "Mode: " . (
    $publishingEnabled
        ? "PUBLISHING ENABLED"
        : "VALIDATION ONLY"
) . "\n";

try {

    // ---------------------------------------------
    // 1. Validate deployment directory
    // ---------------------------------------------

    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // Validate package name.
    if (
        !is_string($packageName) ||
        !preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)
    ) {
        throw new RuntimeException(
            "Invalid or missing deployment package name."
        );
    }

    // ---------------------------------------------
    // 2. Locate deployment package
    // ---------------------------------------------

    $packageDir =
        $baseDir . "/packages/" . $packageName;

    $manifestFile =
        $packageDir . "/manifest.json";

    if (
        !is_dir($packageDir) ||
        is_link($packageDir) ||
        !is_file($manifestFile) ||
        is_link($manifestFile)
    ) {
        throw new RuntimeException(
            "Deployment package or manifest not found."
        );
    }

    // ---------------------------------------------
    // 3. Read deployment manifest
    // ---------------------------------------------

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

    $targetServer = $manifest["target_server"] ?? "";

    if (
        !is_string($targetServer) ||
        !isset($allowedTargets[$targetServer])
    ) {
        throw new RuntimeException(
            "Unsupported deployment target."
        );
    }

    if (($manifest["environment"] ?? "") !== "QA") {
        throw new RuntimeException(
            "Only QA deployments are supported."
        );
    }

    $targetSettings = $allowedTargets[$targetServer];
    $targetSection = $targetSettings["section"];
    $expectedComponent = $targetSettings["component"];

    // Existing frontend manifests may omit component.
    $component = $manifest["component"] ?? null;

    if (
        $component === null &&
        $targetServer === "frontend-qa"
    ) {
        $component = "frontend";
    }

    if ($component !== $expectedComponent) {
        throw new RuntimeException(
            "Deployment component does not match target."
        );
    }

    echo "Component: " . $component . "\n";
    echo "Target: " . $targetServer . "\n";

    // ---------------------------------------------
    // 4. Run complete package validation
    // ---------------------------------------------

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

    $validationOutput = [];
    $validationExitCode = 0;

    exec(
        $validationCommand . " 2>&1",
        $validationOutput,
        $validationExitCode
    );

    echo implode("\n", $validationOutput) . "\n";

    if ($validationExitCode !== 0) {
        throw new RuntimeException(
            "Deployment package validation failed."
        );
    }

    echo "SUCCESS: Deployment package validated\n";

    // ---------------------------------------------
    // 5. Build deployment request
    // ---------------------------------------------

    $deploymentMessage = [
        "deployment_id" => $manifest["deployment_id"],
        "bundle_name" => $manifest["bundle_name"],
        "version" => $manifest["version"],
        "environment" => $manifest["environment"],
        "target_server" => $targetServer
    ];

    // Include component explicitly.
    $deploymentMessage["component"] = $component;

    echo "Deployment ID: " .
        $deploymentMessage["deployment_id"] . "\n";

    echo "Bundle: " .
        $deploymentMessage["bundle_name"] . "\n";

    echo "Version: " .
        $deploymentMessage["version"] . "\n";

    echo "Environment: " .
        $deploymentMessage["environment"] . "\n";

    echo "Target: " .
        $deploymentMessage["target_server"] . "\n";

    // ---------------------------------------------
    // 6. Check deployment target configuration
    // ---------------------------------------------

    if (!is_file($targetConfigFile)) {
        throw new RuntimeException(
            "Deployment target configuration not found."
        );
    }

    $targetConfig = parse_ini_file(
        $targetConfigFile,
        true,
        INI_SCANNER_RAW
    );

    if (
        $targetConfig === false ||
        !isset($targetConfig[$targetSection])
    ) {
        throw new RuntimeException(
            "Invalid deployment target configuration."
        );
    }

    $destination = $targetConfig[$targetSection];

    if (
        ($destination["ENVIRONMENT"] ?? "") !== "QA" ||
        ($destination["TARGET_SERVER"] ?? "") !== $targetServer ||
        ($destination["COMPONENT"] ?? $expectedComponent)
            !== $expectedComponent
    ) {
        throw new RuntimeException(
            "Target configuration does not match package."
        );
    }

    $deploymentMode =
        $destination["DEPLOYMENT_MODE"] ?? "disabled";

    // Do not send requests to disabled targets.
    if (
        !in_array(
            $deploymentMode,
            ["local", "remote"],
            true
        )
    ) {
        throw new RuntimeException(
            "Deployment target is disabled."
        );
    }

    // Non-frontend components require remote deployment.
    if (
        $targetServer !== "frontend-qa" &&
        $deploymentMode !== "remote"
    ) {
        throw new RuntimeException(
            "This component requires remote deployment."
        );
    }


    echo "SUCCESS: Deployment target configuration verified\n";
    echo "Deployment mode: " . $deploymentMode . "\n";

    // ---------------------------------------------
    // 7. Encode JSON deployment request
    // ---------------------------------------------

    $messageBody = json_encode(
        $deploymentMessage,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
    );

    echo "SUCCESS: Deployment message prepared\n";

    // ---------------------------------------------
    // 8. Respect publishing safety switch
    // ---------------------------------------------

    if (!$publishingEnabled) {
        echo "Publishing is disabled.\n";
        echo "No RabbitMQ message sent.\n";
        exit(0);
    }

    // ---------------------------------------------
    // 9. Load RabbitMQ configuration
    // ---------------------------------------------

    if (!is_file($configFile)) {
        throw new RuntimeException(
            "RabbitMQ deployment configuration not found."
        );
    }

    $config = parse_ini_file($configFile, true);

    if (
        $config === false ||
        !isset($config["deploymentQA"])
    ) {
        throw new RuntimeException(
            "Invalid RabbitMQ deployment configuration."
        );
    }

    $settings = $config["deploymentQA"];

    // Restrict publishing to the existing QA queue.
    if (
        ($settings["VHOST"] ?? "") !== "githappensHost" ||
        ($settings["QUEUE"] ?? "") !== "deploymentQAQueue"
    ) {
        throw new RuntimeException(
            "Unexpected RabbitMQ deployment destination."
        );
    }

    echo "Connecting to RabbitMQ...\n";

    // ---------------------------------------------
    // 10. Connect to RabbitMQ
    // ---------------------------------------------

    $connection = new AMQPConnection([
        "host" => $settings["BROKER_HOST"],
        "port" => (int) $settings["BROKER_PORT"],
        "login" => $settings["USER"],
        "password" => $settings["PASSWORD"],
        "vhost" => $settings["VHOST"],
        "connect_timeout" => 5
    ]);

    $connection->connect();

    echo "SUCCESS: Connected to RabbitMQ\n";

    $channel = new AMQPChannel($connection);

    // Confirm QA deployment queue exists.
    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);
    $queue->setFlags(AMQP_PASSIVE);
    $queue->declareQueue();

    echo "SUCCESS: QA deployment queue exists\n";

    // ---------------------------------------------
    // 11. Publish persistent deployment request
    // ---------------------------------------------

    $exchange = new AMQPExchange($channel);
    $exchange->setName("");

    $exchange->publish(
        $messageBody,
        $settings["QUEUE"],
        AMQP_MANDATORY,
        [
            "delivery_mode" => 2,
            "content_type" => "application/json",
            "message_id" =>
                $deploymentMessage["deployment_id"],
            "timestamp" => time()
        ]
    );

    echo "SUCCESS: Deployment publish call completed\n";
    echo "SUCCESS: Deployment request published\n";

    // ---------------------------------------------
    // 12. Log successful publication
    // ---------------------------------------------

    try {
        logDeployment(
            $deploymentMessage["deployment_id"],
            $packageName,
            $deploymentMessage["version"],
            "QA",
            $targetServer,
            "PUBLISHED",
            "Deployment request sent to " .
                $settings["QUEUE"]
        );

        echo "SUCCESS: Publication logged\n";

    } catch (Throwable $logError) {
        echo "WARNING: Publication logging failed: " .
            $logError->getMessage() . "\n";
    }

    echo "Deployment publisher completed.\n";

} catch (Throwable $e) {

    echo "ERROR: " . $e->getMessage() . "\n";

    // ---------------------------------------------
    // 13. Log failed publishing attempt
    // ---------------------------------------------

    try {
        logDeployment(
            $manifest["deployment_id"] ?? "unknown",
            $packageName ?: "unknown",
            $manifest["version"] ?? "unknown",
            "QA",
            (
                isset($targetServer) &&
                is_string($targetServer) &&
                isset($allowedTargets[$targetServer])
            ) ? $targetServer : "unknown",
            "PUBLISH_FAILED",
            $e->getMessage()
        );

        echo "Publisher failure recorded in log.\n";

    } catch (Throwable $logError) {
        echo "WARNING: Could not log publisher failure: " .
            $logError->getMessage() . "\n";
    }

    exit(1);

} finally {

    if (
        $connection !== null &&
        $connection->isConnected()
    ) {
        $connection->disconnect();
    }
}
