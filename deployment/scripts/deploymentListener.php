
<?php

// Git Happens QA Deployment Listener

// Git Happens Central Deployment Listener
// Usage: php deploymentListener.php DEV|QA|PRODUCTION

require_once __DIR__ . "/dbConnection.php";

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

$settings = $config[$sections[$environment]];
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
    echo "Connected to RabbitMQ\n";

    // Read one message without removing it from the queue.
    $message = $queue->get(AMQP_NOPARAM);

    if (!$message) {
        echo "No deployment messages waiting.\n";
        exit(0);
    }

    $request = json_decode($message->getBody(), true);

    if (!is_array($request)) {
        echo "Invalid deployment message.\n";
} elseif (($request["environment"] ?? "") !== $environment) {
    echo "Deployment environment does not match.\n";
} elseif (
    ($request["bundle_name"] ?? "") !== "frontend-web" ||
    !is_int($request["version"] ?? null) ||
    $request["version"] < 1
) {
    echo "Unsupported deployment request.\n";
} else {
    $bundle = "frontend-web-v" . $request["version"] . ".tar.gz";

    echo "Deploying: $bundle\n";

    $installer = __DIR__ . "/deploymentInstaller.php";

$command = escapeshellarg(PHP_BINARY) . " " .
           escapeshellarg($installer) . " " .
           escapeshellarg($bundle) . " " .
           escapeshellarg($environment);
    exec($command . " 2>&1", $output, $status);

    echo implode("\n", $output) . "\n";

    if ($status === 0) {
        $queue->ack($message->getDeliveryTag());
        echo "SUCCESS: Deployment completed and message acknowledged.\n";
        exit(0);
    }

    echo "ERROR: Deployment failed.\n";
}

// Return failed or unsupported requests to the queue.
$queue->nack($message->getDeliveryTag(), AMQP_REQUEUE);
} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);

} finally {
    if ($connection->isConnected()) {
        $connection->disconnect();
    }
}
