<?php

function logDeployment(
    string $deploymentId,
    string $bundleName,
    string $version,
    string $environment,
    string $targetServer,
    string $status,
    string $message
): void {

    $logDir = __DIR__ . "/../logs";
    $logFile = $logDir . "/deployment.log";

    if (!is_dir($logDir) && !mkdir($logDir, 0775, true)) {
        throw new RuntimeException("Could not create deployment log directory.");
    }

    $entry = [
        "timestamp" => date("c"),
        "deployment_id" => $deploymentId,
        "bundle_name" => $bundleName,
        "version" => $version,
        "environment" => $environment,
        "target_server" => $targetServer,
        "status" => $status,
        "message" => $message
    ];

    $written = file_put_contents(
        $logFile,
        json_encode($entry, JSON_THROW_ON_ERROR) . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );

    if ($written === false) {
        throw new RuntimeException("Could not write deployment log.");
    }
}
