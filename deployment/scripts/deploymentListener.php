
<?php

// Temporary deployment failures may be retried.
class RetryableDeploymentException extends RuntimeException
{
}

$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";

if (!is_file($configFile)) {
    exit("ERROR: Deployment RabbitMQ configuration not found.\n");
}

$config = parse_ini_file($configFile, true);

if ($config === false || !isset($config["deploymentQA"])) {
    exit("ERROR: Invalid deployment RabbitMQ configuration.\n");
}

$settings = $config["deploymentQA"];

echo "Git Happens Deployment Listener\n";
echo "Environment: QA\n";
echo "Queue: " . $settings["QUEUE"] . "\n";
$localInstallEnabled = false;

echo "Mode: " . (
    $localInstallEnabled
        ? "LOCAL INSTALL TEST"
        : "VALIDATION ONLY"
) . "\n";


try {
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

    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);
    $queue->setFlags(AMQP_PASSIVE);
    $queue->declareQueue();

    echo "SUCCESS: QA deployment queue exists\n";
echo "Checking for a QA deployment message...\n";

$message = $queue->get(AMQP_NOPARAM);

if ($message === false || $message === null) {
    echo "No pending QA deployment requests.\n";
} else {
    $deliveryTag = $message->getDeliveryTag();

    try {
        $data = json_decode(
            $message->getBody(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($data)) {
            throw new Exception("Deployment message must be a JSON object.");
        }

        echo "Deployment message received (TEST MODE):\n";
        echo "Deployment ID: " . ($data["deployment_id"] ?? "missing") . "\n";
        echo "Bundle: " . ($data["bundle_name"] ?? "missing") . "\n";
        echo "Version: " . ($data["version"] ?? "missing") . "\n";
        echo "Environment: " . ($data["environment"] ?? "missing") . "\n";
        echo "Target server: " . ($data["target_server"] ?? "missing") . "\n";

// Validate the deployment request
$requiredFields = [
    "deployment_id",
    "bundle_name",
    "version",
    "environment",
    "target_server"
];

foreach ($requiredFields as $field) {
    if (
        !isset($data[$field]) ||
        !is_string($data[$field]) ||
        trim($data[$field]) === ""
    ) {
        throw new Exception("Missing or invalid field: " . $field);
    }
}

if (
    $data["environment"] !== "QA" ||
    $data["target_server"] !== "frontend-qa"
) {
    throw new Exception("Invalid deployment environment or target.");
}

// Locate the local deployment package
$packageName = $data["bundle_name"];

if (!preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)) {
    throw new Exception("Invalid package name.");
}

$packageDir = __DIR__ . "/../packages/" . $packageName;
$manifestFile = $packageDir . "/manifest.json";

if (!is_file($manifestFile)) {
    throw new Exception("Deployment package manifest not found.");
}

$manifest = json_decode(
    file_get_contents($manifestFile),
    true,
    512,
    JSON_THROW_ON_ERROR
);

// Ensure the RabbitMQ request matches the package manifest
foreach ($requiredFields as $field) {
    if (
        !isset($manifest[$field]) ||
        $manifest[$field] !== $data[$field]
    ) {
        throw new Exception("Manifest mismatch: " . $field);
    }
}

echo "SUCCESS: Deployment request matches package manifest\n";
if ($localInstallEnabled) {
    // This installer is restricted to the local test directory.
    $installer = __DIR__ . "/deploymentInstaller.php";

    if (!is_file($installer)) {
        throw new Exception("Deployment installer not found.");
    }

    // Run installer and capture its result.
    $command = escapeshellarg(PHP_BINARY) . " " .
               escapeshellarg($installer);

    $output = [];
    $exitCode = 0;

    exec($command . " 2>&1", $output, $exitCode);

    echo implode("\n", $output) . "\n";

if ($exitCode !== 0) {
    throw new RetryableDeploymentException(
        "Local deployment installation failed."
    );
}
        echo "SUCCESS: Local deployment completed\n";
    } else {
        echo "Mode: VALIDATION ONLY. No files installed.\n";
    }

    // Handle successful deployment processing
    if ($localInstallEnabled) {
        $queue->ack($deliveryTag);
        echo "SUCCESS: Deployment message acknowledged.\n";
    } else {
        $queue->nack($deliveryTag, AMQP_REQUEUE);
        echo "Message returned to queue. No files installed.\n";
    }

} catch (Throwable $e) {
    echo "ERROR: Deployment processing failed\n";
    echo "Reason: " . $e->getMessage() . "\n";

    if ($localInstallEnabled) {
        echo "WARNING: Local installation did not complete successfully.\n";
    } else {
        echo "WARNING: Deployment request validation failed.\n";
    }

if ($e instanceof RetryableDeploymentException) {

    // Return temporary failures to the original queue.
    $queue->nack($deliveryTag, AMQP_REQUEUE);

    echo "Temporary installation failure.\n";
    echo "Message returned to queue for retry.\n";

} else {

    // Send invalid deployment requests to the dead-letter queue.
    $queue->nack($deliveryTag, AMQP_NOPARAM);

    echo "Permanent deployment failure.\n";
    echo "Message rejected and sent to the dead-letter queue.\n";
	}
}

} // End of message check

$connection->disconnect();

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
