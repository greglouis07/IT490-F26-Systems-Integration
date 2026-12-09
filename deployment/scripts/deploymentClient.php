<?php

require_once __DIR__ . "/deploymentPublisher.php";
require_once __DIR__ . "/dbConnection.php";
require_once __DIR__ . "/createDeploymentMessage.php";
try {
    if ($argc !== 4) {
        throw new Exception(
            "Usage: php deploymentClient.php <bundle_name> <version> <QA|PRODUCTION>"
        );
    }

    $bundleName = $argv[1];
    $version = filter_var($argv[2], FILTER_VALIDATE_INT);
    $environment = strtoupper($argv[3]);

    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $bundleName)) {
        throw new Exception("Invalid bundle name.");
    }

    if ($version === false || $version < 1) {
        throw new Exception("Invalid bundle version.");
    }

    if (!in_array($environment, ["QA", "PRODUCTION"], true)) {
        throw new Exception("Environment must be QA or PRODUCTION.");
    }

    $db = connectDeploymentDB();

    $query = "SELECT bundle_id, bundle_name, version_number,
                     file_path, status
              FROM bundles
              WHERE bundle_name = :bundle_name
              AND version_number = :version_number";

    $stmt = $db->prepare($query);

    $stmt->execute([
        ":bundle_name" => $bundleName,
        ":version_number" => $version
    ]);

    $bundle = $stmt->fetch();

    if (!$bundle) {
        throw new Exception("Bundle not found in database.");
    }

    if ($environment === "PRODUCTION" && $bundle["status"] !== "PASSED") {
        throw new Exception(
            "Production deployment blocked. Bundle must have PASSED status."
        );
    }

    if (!is_file($bundle["file_path"])) {
        throw new Exception("Bundle archive does not exist.");
    }
// Record the validated deployment request in MySQL.
$historyQuery = "INSERT INTO deployment_history
                 (bundle_id, environment, deployment_status)
                 VALUES (:bundle_id, :environment, 'PENDING')";

$historyStmt = $db->prepare($historyQuery);

$historyStmt->execute([
    ":bundle_id" => $bundle["bundle_id"],
    ":environment" => $environment
]);

$deploymentId = $db->lastInsertId();
// Prepare the deployment message for RabbitMQ.
$message = createDeploymentMessage(
    (int) $deploymentId,
    $bundle["bundle_name"],
    (int) $bundle["version_number"],
    $environment,
    $bundle["file_path"]
);

echo "Deployment Message:" . PHP_EOL;
echo json_encode(
    $message,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
) . PHP_EOL;

echo "Deployment Request ID: " . $deploymentId . PHP_EOL;
    echo "Deployment validation successful!" . PHP_EOL;
    echo "Bundle: " . $bundle["bundle_name"] . PHP_EOL;
    echo "Version: " . $bundle["version_number"] . PHP_EOL;
    echo "Environment: " . $environment . PHP_EOL;
    echo "Bundle Status: " . $bundle["status"] . PHP_EOL;
    echo "Archive: " . $bundle["file_path"] . PHP_EOL;

    echo PHP_EOL;
echo "Ready for deployment request." . PHP_EOL;

// Publish the deployment request.
$published = publishDeploymentMessage($message);

if (!$published) {
    throw new Exception("Failed to publish deployment request.");
}

echo "SUCCESS: Deployment request published to RabbitMQ.\n";
} catch (Exception $e) {
    echo "Deployment validation failed: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
