<?php

function createDeploymentMessage(
    int $deploymentId,
    string $bundleName,
    int $version,
    string $environment,
    string $archive
): array {

    return [
        "type" => "deploy",
        "deployment_id" => $deploymentId,
        "bundle_name" => $bundleName,
        "version" => $version,
        "environment" => $environment,
        "archive" => basename($archive),
        "requested_at" => gmdate("c")
    ];
}
