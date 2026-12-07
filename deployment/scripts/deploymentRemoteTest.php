<?php

// Git Happens: Remote Deployment Test
// Preflight check only. Does not publish or consume messages.

$configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";

if (!is_file($configFile)) {
    exit("FAIL: RabbitMQ configuration file not found.\n");
}

$config = parse_ini_file($configFile, true);

if ($config === false || !isset($config["deploymentQA"])) {
    exit("FAIL: Invalid RabbitMQ configuration.\n");
}

$settings = $config["deploymentQA"];

echo "Git Happens Remote Deployment Test\n";
echo "Environment: QA\n";
echo "Virtual host: " . $settings["VHOST"] . "\n";
echo "Deployment queue: " . $settings["QUEUE"] . "\n";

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
    echo "PASS: Connected to RabbitMQ\n";

    $channel = new AMQPChannel($connection);

    foreach ([
        $settings["QUEUE"],
        "deploymentQADeadLetterQueue"
    ] as $queueName) {
        $queue = new AMQPQueue($channel);
        $queue->setName($queueName);
        $queue->setFlags(AMQP_PASSIVE);

        $ready = $queue->declareQueue();

        echo "$queueName: $ready ready message(s)\n";

        if ($ready !== 0) {
            throw new RuntimeException(
                "Queue is not empty. Test stopped to protect existing messages."
            );
        }
    }

    echo "PASS: Both queues are empty.\n";
    echo "Ready for automated deployment testing.\n";

    $connection->disconnect();

} catch (Throwable $e) {
    echo "FAIL: " . $e->getMessage() . "\n";
    exit(1);
}
