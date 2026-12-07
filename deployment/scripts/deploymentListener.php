<?php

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
echo "Mode: TEST ONLY\n";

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

    } catch (Throwable $e) {
        echo "Invalid deployment message: " . $e->getMessage() . "\n";
    } finally {
        // Return the message to RabbitMQ. Do not deploy or remove it.
        $queue->nack($deliveryTag, AMQP_REQUEUE);
        echo "Message returned to queue. No files installed.\n";
    }
}

    $connection->disconnect();

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
