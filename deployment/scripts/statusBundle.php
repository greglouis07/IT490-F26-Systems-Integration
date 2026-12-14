<?php

require_once __DIR__ . "/dbConnection.php";

try {
    if ($argc !== 4) {
        throw new Exception(
"Usage: php markBundle.php <bundle_name> <version> <PASSED|FAILED>"
        );
    }

    $bundleName = $argv[1];
    $version = filter_var($argv[2], FILTER_VALIDATE_INT);
    $status = strtoupper($argv[3]);

    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $bundleName)) {
        throw new Exception("Invalid bundle name.");
    }

    if ($version === false || $version < 1) {
        throw new Exception("Invalid bundle version.");
    }

    if (!in_array($status, ["PASSED", "FAILED"], true)) {
        throw new Exception("Status must be PASSED or FAILED.");
    }

    $db = connectDeploymentDB();

    // Find the bundle.
    $query = "SELECT bundle_id, bundle_name, version_number, status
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

    // Update the bundle status.
    $updateQuery = "UPDATE bundles
                    SET status = :status
                    WHERE bundle_id = :bundle_id";

    $updateStmt = $db->prepare($updateQuery);

    $updateStmt->execute([
        ":status" => $status,
        ":bundle_id" => $bundle["bundle_id"]
    ]);
echo "Bundle status updated!" . PHP_EOL;
    echo "Bundle: " . $bundle["bundle_name"] . PHP_EOL;
    echo "Version: " . $bundle["version_number"] . PHP_EOL;
    echo "Old Status: " . $bundle["status"] . PHP_EOL;
    echo "New Status: " . $status . PHP_EOL;

} catch (Exception $e) {
    echo "Bundle status update failed: " . $e->getMessage() . PHP_EOL;
    exit(1);
}
