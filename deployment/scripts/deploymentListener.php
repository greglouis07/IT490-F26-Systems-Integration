
<?php

// Git Happens Central Deployment Listener
require_once __DIR__ . "/dbConnection.php";

// Usage: php deploymentListener.php DEV|QA|PRODUCTION

$environment = strtoupper($argv[1] ?? "QA");

$sections = [
    "DEV" => "deploymentDev",
    "QA" => "deploymentQA",
    "PRODUCTION" => "deploymentProd"
];

if (!isset($sections[$environment])) {
    exit("Usage: php deploymentListener.php DEV|QA|PRODUCTION\n");
}

$config = parse_ini_file(
    __DIR__ . "/../config/deploymentRabbitMQ.ini",
    true
);

$settings = $config[$sections[$environment]] ?? null;

if (!$settings) {
    exit("ERROR: RabbitMQ configuration not found.\n");
}

$connection = new AMQPConnection([
    "host" => $settings["BROKER_HOST"],
    "port" => (int) $settings["BROKER_PORT"],
    "login" => $settings["USER"],
    "password" => $settings["PASSWORD"],
    "vhost" => $settings["VHOST"]
]);

try {
    $connection->connect();

    $channel = new AMQPChannel($connection);

    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);

    echo "Connected to RabbitMQ ($environment)\n";

    // Read one deployment request.
    $message = $queue->get(AMQP_NOPARAM);

    if (!$message) {
        echo "No deployment messages waiting.\n";
        exit(0);
    }

    $request = json_decode($message->getBody(), true);

$bundleName = $request["bundle_name"] ?? "";
$version = $request["version"] ?? null;
$deploymentId = $request["deployment_id"] ?? null;


    if (
        ($request["type"] ?? "") !== "deploy" ||
        ($request["environment"] ?? "") !== $environment ||
        !in_array($bundleName, ["frontend-web", "backend", "dmz"], true) ||
!is_int($version) ||
$version < 1 ||
!is_int($deploymentId) ||
$deploymentId < 1
    ) {
        echo "ERROR: Invalid deployment request.\n";
        $queue->nack($message->getDeliveryTag());
        exit(1);
    }

    $bundle = "$bundleName-v$version.tar.gz";

    echo "Deploying: $bundle to $environment\n";

    $installer = __DIR__ . "/deploymentInstaller.php";

    $command = escapeshellarg(PHP_BINARY) . " " .
               escapeshellarg($installer) . " " .
               escapeshellarg($bundle) . " " .
               escapeshellarg($environment);

    $output = [];
    $status = 0;

    exec($command . " 2>&1", $output, $status);

    echo implode("\n", $output) . "\n";

if ($status === 0) {
    $db = connectDeploymentDB();

    $stmt = $db->prepare("
        UPDATE deployment_history
        SET deployment_status = 'SUCCESS',
            completed_at = NOW()
        WHERE deployment_id = :deployment_id
    ");

    $stmt->execute([
        ":deployment_id" => $request["deployment_id"]
    ]);

    $queue->ack($message->getDeliveryTag());
    echo "SUCCESS: Deployment completed and acknowledged.\n";
} else {
    $db = connectDeploymentDB();

    $stmt = $db->prepare("
        UPDATE deployment_history
        SET deployment_status = 'FAILED',
            completed_at = NOW()
        WHERE deployment_id = :deployment_id
    ");

    $stmt->execute([
        ":deployment_id" => $request["deployment_id"]
    ]);

    // Reject the failed request without requeueing.
    $queue->nack($message->getDeliveryTag());

    echo "ERROR: Deployment failed and recorded in MySQL.\n";
    exit(1);
}
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
} finally {
    if ($connection->isConnected()) {
        $connection->disconnect();
    }
}
