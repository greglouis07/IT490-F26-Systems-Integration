
<?php

// Git Happens QA Deployment Readiness Test
// Read-only RabbitMQ checks. No deployments performed.

echo "Git Happens Remote Deployment Test\n";
echo "Environment: QA\n";

$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";
$targetConfigFile = __DIR__ . "/../config/deploymentTargets.ini";

$testMode = in_array("--test", $argv, true);

$expectedVhost = "githappensHost";
$expectedQueue = "deploymentQAQueue";
$deadLetterQueue = "deploymentQADeadLetterQueue";

$connection = null;
$checksPassed = 0;
$warnings = [];
$failures = [];

function reportCheck($message)
{
    global $checksPassed;

    $checksPassed++;
    echo "PASS: " . $message . "\n";
}

function reportWarning($message)
{
    global $warnings;

    $warnings[] = $message;
    echo "WARNING: " . $message . "\n";
}

function reportFailure($message)
{
    global $failures;

    $failures[] = $message;
    echo "FAIL: " . $message . "\n";
}

// Check an existing queue without changing its messages.
function checkDeploymentQueue($channel, $queueName)
{
    $queue = new AMQPQueue($channel);
    $queue->setName($queueName);
    $queue->setFlags(AMQP_PASSIVE);

    // Passive declaration reads the existing queue status.
    $readyCount = $queue->declareQueue();

    return $readyCount;
}

try {
    echo "Mode: " . (
        $testMode ? "EXTENDED READINESS TEST" : "READINESS CHECK"
    ) . "\n";

    echo "Virtual host: " . $expectedVhost . "\n";
    echo "Deployment queue: " . $expectedQueue . "\n";
    echo "Dead-letter queue: " . $deadLetterQueue . "\n\n";

    // Verify required configuration files.
    if (!is_file($configFile)) {
        throw new RuntimeException(
            "RabbitMQ deployment configuration not found."
        );
    }

    reportCheck("RabbitMQ configuration file exists");

    if (!is_file($targetConfigFile)) {
        throw new RuntimeException(
            "Deployment target configuration not found."
        );
    }

    reportCheck("Deployment target configuration exists");

    // Load RabbitMQ connection settings.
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

    // Confirm expected RabbitMQ destination.
    if (
        ($settings["VHOST"] ?? "") !== $expectedVhost ||
        ($settings["QUEUE"] ?? "") !== $expectedQueue
    ) {
        throw new RuntimeException(
            "Unexpected RabbitMQ virtual host or QA queue."
        );
    }

    reportCheck("QA RabbitMQ destination verified");

    // Verify deployment target configuration.
    $targetConfig = parse_ini_file(
        $targetConfigFile,
        true,
        INI_SCANNER_RAW
    );

    if (
        $targetConfig === false ||
        !isset($targetConfig["QA"])
    ) {
        throw new RuntimeException(
            "Invalid QA deployment target configuration."
        );
    }

    $targetSettings = $targetConfig["QA"];

    if (
        ($targetSettings["ENVIRONMENT"] ?? "") !== "QA" ||
        ($targetSettings["TARGET_SERVER"] ?? "") !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Unexpected QA deployment target."
        );
    }

    reportCheck("QA deployment target verified");

    $deploymentMode =
        $targetSettings["DEPLOYMENT_MODE"] ?? "disabled";

    echo "Configured deployment mode: " .
         $deploymentMode . "\n";

    if ($deploymentMode === "local") {
        reportCheck("Local QA simulation mode selected");
    } elseif ($deploymentMode === "remote") {
        reportWarning(
            "Remote mode selected. Confirm safety switches before deployment."
        );
    } else {
        reportWarning("Deployment mode is disabled");
    }

    // Connect to the existing RabbitMQ server.
    echo "\nChecking RabbitMQ connection...\n";

    $connection = new AMQPConnection([
        "host" => $settings["BROKER_HOST"],
        "port" => (int) $settings["BROKER_PORT"],
        "login" => $settings["USER"],
        "password" => $settings["PASSWORD"],
        "vhost" => $settings["VHOST"],
        "connect_timeout" => 5
    ]);

    $connection->connect();

    reportCheck("Connected to RabbitMQ");

    $channel = new AMQPChannel($connection);

    // Inspect the QA deployment queue.
    $qaReadyCount = checkDeploymentQueue(
        $channel,
        $expectedQueue
    );

    reportCheck("QA deployment queue exists");

    echo "QA messages ready: " . $qaReadyCount . "\n";

    if ($qaReadyCount > 0) {
        reportWarning(
            "QA deployment queue contains pending messages."
        );
    }

    // Inspect the QA dead-letter queue.
    // Use a separate channel in case passive declaration fails.
    echo "\nChecking dead-letter queue...\n";

    try {
        $dlqChannel = new AMQPChannel($connection);

        $deadLetterReadyCount = checkDeploymentQueue(
            $dlqChannel,
            $deadLetterQueue
        );

        reportCheck("QA dead-letter queue exists");

        echo "Dead-letter messages ready: " .
             $deadLetterReadyCount . "\n";

        if ($deadLetterReadyCount > 0) {
            reportWarning(
                "Dead-letter queue contains messages requiring review."
            );
        }

    } catch (Throwable $dlqError) {
        reportFailure(
            "Dead-letter queue check failed: " .
            $dlqError->getMessage()
        );
    }

    // Extended mode also validates the local test package.
    if ($testMode) {
        echo "\nRunning extended package validation...\n";

        $packageName = "qa-test-v1";
        $validator = __DIR__ . "/deploymentValidator.php";

        if (!is_file($validator)) {
            reportFailure(
                "Deployment validator script not found."
            );
        } else {
            $command =
                escapeshellarg(PHP_BINARY) . " " .
                escapeshellarg($validator) . " " .
                escapeshellarg($packageName);

            $output = [];
            $exitCode = 0;

            exec(
                $command . " 2>&1",
                $output,
                $exitCode
            );

            echo implode("\n", $output) . "\n";

            if ($exitCode === 0) {
                reportCheck(
                    "Local QA test deployment package validated"
                );
            } else {
                reportFailure(
                    "Local QA test package validation failed."
                );
            }
        }
    }

} catch (Throwable $e) {
    reportFailure($e->getMessage());

} finally {
    if (
        $connection !== null &&
        $connection->isConnected()
    ) {
        $connection->disconnect();
        echo "\nRabbitMQ connection closed.\n";
    }
}

// Display final readiness results.
echo "\n====================================\n";
echo "Git Happens QA Readiness Summary\n";
echo "====================================\n";

echo "Checks passed: " . $checksPassed . "\n";
echo "Warnings: " . count($warnings) . "\n";
echo "Failures: " . count($failures) . "\n";

if (count($failures) > 0) {
    echo "RESULT: NOT READY\n";
    echo "Review the failed checks above.\n";
    exit(1);
}

if (count($warnings) > 0) {
    echo "RESULT: CHECKS PASSED WITH WARNINGS\n";
    echo "Review warnings before deployment.\n";
    exit(0);
}

echo "RESULT: READINESS CHECKS PASSED\n";
echo "No deployment performed.\n";

exit(0);
