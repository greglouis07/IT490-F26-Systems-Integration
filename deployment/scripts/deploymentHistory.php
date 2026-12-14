<?php

require_once __DIR__ . "/dbConnection.php";

try {
    $db = connectDeploymentDB();

    $query = "SELECT
                dh.deployment_id,
                b.bundle_name,
                b.version_number,
                dh.environment,
                dh.deployment_status,
                dh.deployed_at,
                dh.completed_at
              FROM deployment_history dh
              JOIN bundles b ON dh.bundle_id = b.bundle_id
              ORDER BY dh.deployment_id DESC
		LIMIT 5";
    $stmt = $db->query($query);
    $deployments = $stmt->fetchAll();

    echo "Git Happens Deployment History\n";
    echo "------------------------------\n";

    if (empty($deployments)) {
        echo "No deployment requests found.\n";
        exit;
    }

    foreach ($deployments as $deployment) {
        echo "Deployment ID: " . $deployment["deployment_id"] . "\n";
        echo "Bundle: " . $deployment["bundle_name"] . "\n";
        echo "Version: " . $deployment["version_number"] . "\n";
        echo "Environment: " . $deployment["environment"] . "\n";
        echo "Status: " . $deployment["deployment_status"] . "\n";
        echo "Requested At: " . $deployment["deployed_at"] . "\n";
        echo "Completed At: " . ($deployment["completed_at"] ?? "Not completed") . "\n";
        echo "------------------------------\n";
    }

} catch (Exception $e) {
    echo "Failed to retrieve deployment history.\n";
    exit(1);
}
