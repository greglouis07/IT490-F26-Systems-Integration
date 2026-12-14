<?php

function publishDeploymentMessage(array $message): bool
{
    $configFile = __DIR__ . "/../config/deploymentRabbitMQ.ini";

    $config = parse_ini_file($configFile, true);

    if ($config === false) {
        throw new Exception("Unable to read deployment RabbitMQ configuration.");
    }

    $environment = strtoupper($message["environment"] ?? "");

$sections = [
    "DEV" => "deploymentDev",
    "QA" => "deploymentQA",
    "PRODUCTION" => "deploymentProd"
];

$section = $sections[$environment] ?? null;

if ($section === null) {
    throw new Exception("Invalid deployment environment.");
}

    $settings = $config[$section] ?? null;

    if (!$settings) {
        throw new Exception("RabbitMQ configuration section not found.");
    }

    $connection = new AMQPConnection([
        "host" => $settings["BROKER_HOST"],
        "port" => (int) $settings["BROKER_PORT"],
        "login" => $settings["USER"],
        "password" => $settings["PASSWORD"],
        "vhost" => $settings["VHOST"],
        "connect_timeout" => 5
    ]);

    try {
        $connection->connect();

        $channel = new AMQPChannel($connection);

        $exchange = new AMQPExchange($channel);
        $exchange->setName($settings["EXCHANGE"]);

$routingKeys = [
    "DEV" => "deployment.dev",
    "QA" => "deployment.qa",
    "PRODUCTION" => "deployment.production"
];

$routingKey = $routingKeys[$environment];

$exchange->publish(
            json_encode($message, JSON_THROW_ON_ERROR),
            $routingKey,
            AMQP_NOPARAM,
            [
                "delivery_mode" => 2,
                "content_type" => "application/json"
            ]
        );

        return true;

    } finally {
        if ($connection->isConnected()) {
            $connection->disconnect();
        }
    }
}
