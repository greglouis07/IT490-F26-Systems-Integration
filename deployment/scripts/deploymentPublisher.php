
<?php

// Git Happens Deployment Publisher
// Environment: QA

require_once __DIR__ . "/deploymentLogger.php";

echo "Git Happens Deployment Publisher\n";
echo "Environment: QA\n";

$baseDir = realpath(__DIR__ . "/..");
$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";

$packageName = $argv[1] ?? "";
$manifest = [];
$connection = null;

// Safety switch. Publishing remains disabled until ready.
$publishingEnabled = false;

echo "Mode: " . (
    $publishingEnabled ? "PUBLISHING ENABLED" : "VALIDATION ONLY"
) . "\n";

try {
    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // Validate the package name.
    if (
        !is_string($packageName) ||
        !preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)
    ) {
        throw new RuntimeException(
            "Invalid or missing deployment package name."
        );
    }

    // Locate the deployment package.
    $packageDir = $baseDir . "/packages/" . $packageName;
    $manifestFile = $packageDir . "/manifest.json";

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

    // Read the deployment manifest.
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

    // Validate package using the existing validator.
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

    // Build the deployment request from manifest data.
    $deploymentMessage = [
        "deployment_id" => $manifest["deployment_id"],
        "bundle_name" => $manifest["bundle_name"],
        "version" => $manifest["version"],
        "environment" => $manifest["environment"],
        "target_server" => $manifest["target_server"]
    ];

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

    // Encode the request as JSON.
    $messageBody = json_encode(
        $deploymentMessage,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
    );

    echo "SUCCESS: Deployment message prepared\n";

    // Stop before publishing while safety switch is disabled.
    if (!$publishingEnabled) {
        echo "Publishing is disabled.\n";
        echo "No RabbitMQ message sent.\n";
        exit(0);
    }

    // Load RabbitMQ configuration.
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

    // Restrict publishing to the expected QA destination.
    if (
        ($settings["VHOST"] ?? "") !== "githappensHost" ||
        ($settings["QUEUE"] ?? "") !== "deploymentQAQueue"
    ) {
        throw new RuntimeException(
            "Unexpected RabbitMQ deployment destination."
        );
    }

    echo "Connecting to RabbitMQ...\n";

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

    // Confirm that the deployment queue already exists.
    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);
    $queue->setFlags(AMQP_PASSIVE);
    $queue->declareQueue();

    echo "SUCCESS: QA deployment queue exists\n";

    // Publish to the existing queue using the default exchange.
    $exchange = new AMQPExchange($channel);
    $exchange->setName("");

// Publish the persistent deployment request.
// The AMQP extension throws an exception if publishing fails.
$exchange->publish(
    $messageBody,
    $settings["QUEUE"],
    AMQP_MANDATORY,
    [
        "delivery_mode" => 2,
        "content_type" => "application/json",
        "message_id" => $deploymentMessage["deployment_id"],
        "timestamp" => time()
    ]
);

echo "SUCCESS: Deployment publish call completed\n";

    echo "SUCCESS: Deployment request published\n";

    // Record successful publishing.
    try {
        logDeployment(
            $deploymentMessage["deployment_id"],
            $packageName,
            $deploymentMessage["version"],
            "QA",
            "frontend-qa",
            "PUBLISHED",
            "Deployment request sent to deploymentQAQueue"
        );

        echo "SUCCESS: Publication logged\n";
    } catch (Throwable $logError) {
        echo "WARNING: Publication logging failed: " .
             $logError->getMessage() . "\n";
    }

    echo "Deployment publisher completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";

    // Record a failed publishing attempt.
    try {
        logDeployment(
            $manifest["deployment_id"] ?? "unknown",
            $packageName ?: "unknown",
            $manifest["version"] ?? "unknown",
            "QA",
            "frontend-qa",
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
