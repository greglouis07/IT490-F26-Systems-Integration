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

echo "Git Happens Deployment Publisher\n";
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

    // Verify that the QA deployment queue exists.
    $queue = new AMQPQueue($channel);
    $queue->setName($settings["QUEUE"]);
    $queue->setFlags(AMQP_PASSIVE);
    $queue->declareQueue();

    // Create a test deployment message.
    $message = [
        "deployment_id" => "QA-TEST-001",
        "bundle_name" => "test-deployment",
        "version" => "1.0.0",
        "environment" => "QA",
        "target_server" => "frontend-qa"
    ];

    $exchange = new AMQPExchange($channel);
    $exchange->setName("");

    // Send directly to the existing QA queue.
    $exchange->publish(
        json_encode($message, JSON_THROW_ON_ERROR),
        $settings["QUEUE"],
        AMQP_NOPARAM,
        ["delivery_mode" => 2, "content_type" => "application/json"]
    );

    echo "SUCCESS: Test deployment message published\n";
    echo "Deployment ID: QA-TEST-001\n";
    echo "No files installed.\n";

    $connection->disconnect();

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}

