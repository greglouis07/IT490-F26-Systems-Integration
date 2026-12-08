
<?php

// Git Happens Deployment Listener
// Environment: QA
// Supports frontend, backend, and DMZ QA deployment requests.

class RetryableDeploymentException extends RuntimeException
{
}

$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";
$targetConfigFile = __DIR__ . "/../config/deploymentTargets.ini";

// Master installation switch.
$installEnabled = true;

// Approved QA targets.
// Production is intentionally excluded.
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

echo "Git Happens Deployment Listener\n";
echo "Environment: QA\n";
echo "Mode: " . (
    $installEnabled
        ? "INSTALLATION ENABLED"
        : "VALIDATION ONLY"
) . "\n";

// Run a deployment PHP script and capture its output.
function runDeploymentScript(
    $script,
    $packageName,
    $targetSection = null
) {
    if (!is_file($script)) {
        throw new RuntimeException(
            "Required deployment script not found."
        );
    }

    $command =
        escapeshellarg(PHP_BINARY) . " " .
        escapeshellarg($script) . " " .
        escapeshellarg($packageName);

    if ($targetSection !== null) {
        $command .= " " . escapeshellarg($targetSection);
    }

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

    // --------------------------------------------------
    // 1. Load RabbitMQ configuration
    // --------------------------------------------------

    if (!is_file($configFile)) {
        throw new RuntimeException(
            "Deployment RabbitMQ configuration not found."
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

    // Only consume the approved QA deployment queue.
    if (
        ($settings["VHOST"] ?? "") !== "githappensHost" ||
        ($settings["QUEUE"] ?? "") !== "deploymentQAQueue"
    ) {
        throw new RuntimeException(
            "Unexpected RabbitMQ deployment destination."
        );
    }

    // --------------------------------------------------
    // 2. Connect to RabbitMQ
    // --------------------------------------------------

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

    // Process one message per execution.
    $message = $queue->get(AMQP_NOPARAM);

    if ($message === false || $message === null) {
        echo "No pending QA deployment requests.\n";
    } else {

        $deliveryTag = $message->getDeliveryTag();

        try {

            // ------------------------------------------
            // 3. Decode deployment request
            // ------------------------------------------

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

            // ------------------------------------------
            // 4. Validate required request fields
            // ------------------------------------------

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

            echo "Deployment ID: " .
                $data["deployment_id"] . "\n";

            echo "Bundle: " .
                $data["bundle_name"] . "\n";

            echo "Version: " .
                $data["version"] . "\n";

            // ------------------------------------------
            // 5. Validate QA target
            // ------------------------------------------

            $targetServer = $data["target_server"];

            if (
                $data["environment"] !== "QA" ||
                !isset($allowedTargets[$targetServer])
            ) {
                throw new InvalidArgumentException(
                    "Invalid QA deployment environment or target."
                );
            }

            $targetSettings = $allowedTargets[$targetServer];
            $targetSection = $targetSettings["section"];
            $expectedComponent = $targetSettings["component"];

            // Older frontend messages may omit component.
            $messageComponent = $data["component"] ?? null;

            if (
                $messageComponent === null &&
                $targetServer === "frontend-qa"
            ) {
                $messageComponent = "frontend";
            }

            if ($messageComponent !== $expectedComponent) {
                throw new InvalidArgumentException(
                    "Deployment message component mismatch."
                );
            }

            echo "Component: " . $expectedComponent . "\n";
            echo "Target: " . $targetServer . "\n";

            // ------------------------------------------
            // 6. Validate deployment package name
            // ------------------------------------------

            $packageName = $data["bundle_name"];

            if (
                !preg_match(
                    '/^[a-zA-Z0-9_-]+$/',
                    $packageName
                )
            ) {
                throw new InvalidArgumentException(
                    "Invalid deployment package name."
                );
            }

            $packageDir =
                __DIR__ . "/../packages/" . $packageName;

            $manifestFile =
                $packageDir . "/manifest.json";

            if (
                !is_file($manifestFile) ||
                is_link($manifestFile)
            ) {
                throw new InvalidArgumentException(
                    "Deployment package manifest not found or unsafe."
                );
            }

            // ------------------------------------------
            // 7. Compare message with manifest
            // ------------------------------------------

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
                throw new InvalidArgumentException(
                    "Invalid deployment manifest."
                );
            }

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

            // Existing frontend manifests may omit component.
            $manifestComponent = $manifest["component"] ?? null;

            if (
                $manifestComponent === null &&
                $targetServer === "frontend-qa"
            ) {
                $manifestComponent = "frontend";
            }

            if (
                $manifestComponent !== $expectedComponent ||
                $messageComponent !== $manifestComponent
            ) {
                throw new InvalidArgumentException(
                    "Manifest component mismatch."
                );
            }

            echo "SUCCESS: Request matches package manifest\n";

            // ------------------------------------------
            // 8. Run complete package validation
            // ------------------------------------------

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

            // ------------------------------------------
            // 9. Load destination configuration
            // ------------------------------------------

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
                !isset($targetConfig[$targetSection])
            ) {
                throw new InvalidArgumentException(
                    "Invalid deployment target configuration."
                );
            }

            $destination = $targetConfig[$targetSection];

            // Confirm destination matches the request.
            if (
                ($destination["ENVIRONMENT"] ?? "") !== "QA" ||
                ($destination["TARGET_SERVER"] ?? "") !== $targetServer ||
                ($destination["COMPONENT"] ?? $expectedComponent)
                    !== $expectedComponent
            ) {
                throw new InvalidArgumentException(
                    "Deployment destination configuration mismatch."
                );
            }

            $deploymentMode =
                $destination["DEPLOYMENT_MODE"] ?? "disabled";

            // Disabled targets must not be installed.
            if ($deploymentMode === "disabled") {
                throw new InvalidArgumentException(
                    "Deployment target is disabled."
                );
            }

            if (
                !in_array(
                    $deploymentMode,
                    ["local", "remote"],
                    true
                )
            ) {
                throw new InvalidArgumentException(
                    "Unsupported deployment mode."
                );
            }

            // Only the original frontend supports local mode.
            if (
                $deploymentMode === "local" &&
                $targetServer !== "frontend-qa"
            ) {
                throw new InvalidArgumentException(
                    "Local installation is frontend-only."
                );
            }

            echo "SUCCESS: Deployment target verified\n";
            echo "Selected mode: " . $deploymentMode . "\n";

            // ------------------------------------------
            // 10. Respect master installation switch
            // ------------------------------------------

            if (!$installEnabled) {

                echo "VALIDATION ONLY: No files installed.\n";

                $queue->nack(
                    $deliveryTag,
                    AMQP_REQUEUE
                );

                echo "Valid message returned to queue.\n";

            } else {

                // --------------------------------------
                // 11. Select correct installer
                // --------------------------------------

                if ($deploymentMode === "local") {
                    $installer =
                        __DIR__ . "/deploymentInstaller.php";
                } else {
                    $installer =
                        __DIR__ . "/deploymentRemoteInstaller.php";
                }

                // --------------------------------------
                // 12. Execute deployment
                // --------------------------------------

                $installation = runDeploymentScript(
                    $installer,
                    $packageName,
                    $targetSection
                );

                echo $installation["output"] . "\n";

if ($installation["exitCode"] !== 0) {
    throw new RuntimeException(
        "Deployment installation failed. " .
        "Check installer output before retrying."
    );
}
                // --------------------------------------
                // 13. Acknowledge successful deployment
                // --------------------------------------

                $queue->ack($deliveryTag);

                echo "SUCCESS: Deployment completed\n";
                echo "SUCCESS: Message acknowledged\n";
            }

        } catch (Throwable $e) {

            echo "ERROR: Deployment processing failed\n";
            echo "Reason: " . $e->getMessage() . "\n";

            if ($e instanceof RetryableDeploymentException) {

                // Transient failure: return to queue.
                $queue->nack(
                    $deliveryTag,
                    AMQP_REQUEUE
                );

                echo "Temporary failure.\n";
                echo "Message returned to queue for retry.\n";

            } else {

                // Invalid or disabled deployment:
                // reject without immediate requeue.
                // Queue dead-letter behavior depends
                // on the RabbitMQ queue configuration.
                $queue->nack(
                    $deliveryTag,
                    AMQP_NOPARAM
                );

                echo "Permanent validation failure.\n";
                echo "Message rejected without requeue.\n";
            }
        }
    }

} catch (Throwable $e) {

    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);

} finally {

    if (
        $connection !== null &&
        $connection->isConnected()
    ) {
        $connection->disconnect();
    }
}
