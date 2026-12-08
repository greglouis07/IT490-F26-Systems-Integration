
<?php

// Git Happens Deployment Listener
// Environment: QA

class RetryableDeploymentException extends RuntimeException
{
}

$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";
$targetConfigFile = __DIR__ . "/../config/deploymentTargets.ini";

// Safety switch. Keep disabled until deployment testing.
$installEnabled = false;

echo "Git Happens Deployment Listener\n";
echo "Environment: QA\n";
echo "Mode: " . (
    $installEnabled ? "INSTALLATION ENABLED" : "VALIDATION ONLY"
) . "\n";

// Execute a PHP script and capture its output.
function runDeploymentScript($script, $packageName)
{
    if (!is_file($script)) {
        throw new RuntimeException(
            "Required deployment script not found."
        );
    }

    $command =
        escapeshellarg(PHP_BINARY) . " " .
        escapeshellarg($script) . " " .
        escapeshellarg($packageName);

    $output = [];
    $exitCode = 0;

    exec($command . " 2>&1", $output, $exitCode);

    return [
        "exitCode" => $exitCode,
        "output" => implode("\n", $output)
    ];
}

$connection = null;

try {
    // Load RabbitMQ settings.
    if (!is_file($configFile)) {
        throw new RuntimeException(
            "Deployment RabbitMQ configuration not found."
        );
    }

    $config = parse_ini_file($configFile, true);

    if ($config === false || !isset($config["deploymentQA"])) {
        throw new RuntimeException(
            "Invalid RabbitMQ deployment configuration."
        );
    }

    $settings = $config["deploymentQA"];

    // Connect to RabbitMQ.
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

    // Use the existing QA deployment queue.
    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);
    $queue->setFlags(AMQP_PASSIVE);
    $queue->declareQueue();

    echo "SUCCESS: QA deployment queue exists\n";
    echo "Queue: " . $settings["QUEUE"] . "\n";
    echo "Checking for deployment messages...\n";

    // Process one deployment message per execution.
    $message = $queue->get(AMQP_NOPARAM);

    if ($message === false || $message === null) {
        echo "No pending QA deployment requests.\n";
    } else {
        $deliveryTag = $message->getDeliveryTag();

        try {
            // Decode the deployment message.
            $data = json_decode(
                $message->getBody(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (
                !is_array($data) ||
                array_is_list($data)
            ) {
                throw new InvalidArgumentException(
                    "Deployment message must be a JSON object."
                );
            }

            // Validate required fields.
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
                    throw new InvalidArgumentException(
                        "Missing or invalid field: " . $field
                    );
                }
            }

            echo "Deployment ID: " . $data["deployment_id"] . "\n";
            echo "Bundle: " . $data["bundle_name"] . "\n";
            echo "Version: " . $data["version"] . "\n";

            // Confirm the correct deployment environment.
            if (
                $data["environment"] !== "QA" ||
                $data["target_server"] !== "frontend-qa"
            ) {
                throw new InvalidArgumentException(
                    "Invalid QA deployment environment or target."
                );
            }

            // Validate the package name.
            $packageName = $data["bundle_name"];

            if (!preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)) {
                throw new InvalidArgumentException(
                    "Invalid deployment package name."
                );
            }

            // Locate the package manifest.
            $packageDir =
                __DIR__ . "/../packages/" . $packageName;

            $manifestFile = $packageDir . "/manifest.json";

            if (!is_file($manifestFile)) {
                throw new InvalidArgumentException(
                    "Deployment package manifest not found."
                );
            }

            $manifest = json_decode(
                file_get_contents($manifestFile),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($manifest)) {
                throw new InvalidArgumentException(
                    "Invalid deployment manifest."
                );
            }

            // Match the message against the manifest.
            foreach ($requiredFields as $field) {
                if (
                    !isset($manifest[$field]) ||
                    $manifest[$field] !== $data[$field]
                ) {
                    throw new InvalidArgumentException(
                        "Manifest mismatch: " . $field
                    );
                }
            }

            echo "SUCCESS: Request matches package manifest\n";

            // Run complete package validation.
            $validator =
                __DIR__ . "/deploymentValidator.php";

            $validation = runDeploymentScript(
                $validator,
                $packageName
            );

            echo $validation["output"] . "\n";

            if ($validation["exitCode"] !== 0) {
                throw new InvalidArgumentException(
                    "Full package validation failed."
                );
            }

            echo "SUCCESS: Package validation passed\n";

            // Validation-only mode never installs files.
            if (!$installEnabled) {
                echo "VALIDATION ONLY: No files installed.\n";

                $queue->nack(
                    $deliveryTag,
                    AMQP_REQUEUE
                );

                echo "Valid message returned to queue.\n";
            } else {

                // Load deployment destination configuration.
                if (!is_file($targetConfigFile)) {
                    throw new RetryableDeploymentException(
                        "Deployment target configuration missing."
                    );
                }

                $targetConfig = parse_ini_file(
                    $targetConfigFile,
                    true,
                    INI_SCANNER_RAW
                );

                if (
                    $targetConfig === false ||
                    !isset($targetConfig["QA"])
                ) {
                    throw new RetryableDeploymentException(
                        "Invalid QA deployment target configuration."
                    );
                }

                $deploymentMode =
                    $targetConfig["QA"]["DEPLOYMENT_MODE"]
                    ?? "disabled";

                // Select the correct installer.
                if ($deploymentMode === "local") {
                    $installer =
                        __DIR__ . "/deploymentInstaller.php";
                } elseif ($deploymentMode === "remote") {
                    $installer =
                        __DIR__ . "/deploymentRemoteInstaller.php";
                } else {
                    throw new RetryableDeploymentException(
                        "Deployment mode is disabled or unsupported."
                    );
                }

                echo "Selected mode: " . $deploymentMode . "\n";

                // Execute the selected installer.
                $installation = runDeploymentScript(
                    $installer,
                    $packageName
                );

                echo $installation["output"] . "\n";

                if ($installation["exitCode"] !== 0) {
                    throw new RetryableDeploymentException(
                        "Deployment installation failed."
                    );
                }

                // Only acknowledge successful installation.
                $queue->ack($deliveryTag);

                echo "SUCCESS: Deployment completed\n";
                echo "SUCCESS: Message acknowledged\n";
            }

        } catch (Throwable $e) {
            echo "ERROR: Deployment processing failed\n";
            echo "Reason: " . $e->getMessage() . "\n";

            if ($e instanceof RetryableDeploymentException) {

                // Temporary installation failure.
                $queue->nack(
                    $deliveryTag,
                    AMQP_REQUEUE
                );

                echo "Temporary failure.\n";
                echo "Message returned to queue for retry.\n";

            } else {

                // Invalid deployment request.
                $queue->nack(
                    $deliveryTag,
                    AMQP_NOPARAM
                );

                echo "Permanent validation failure.\n";
                echo "Message rejected for dead-letter routing.\n";
            }
        }
    }

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);

} finally {
    if ($connection !== null && $connection->isConnected()) {
        $connection->disconnect();
    }
}
