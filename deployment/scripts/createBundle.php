<?php

require_once __DIR__ . "/dbConnection.php";

try {
    $db = connectDeploymentDB();

    $bundleName = $argv[1] ?? "frontend-web";
// Application directories for each bundle.
$sourceDirectories = [
    "frontend-web" => "frontend",
    "backend" => "backend",
    "dmz" => "dmz"
];

if (!isset($sourceDirectories[$bundleName])) {
    throw new Exception("Unsupported bundle name.");
}

$projectRoot = dirname(__DIR__, 2);
$sourceDirectory = $sourceDirectories[$bundleName];
$bundleDirectory = $projectRoot . "/deployment/bundles";

if (!is_dir($projectRoot . "/" . $sourceDirectory)) {
    throw new Exception("Application directory not found.");
}

if (!is_dir($bundleDirectory)) {
    mkdir($bundleDirectory, 0755, true);
}


    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $bundleName)) {
        throw new Exception("Invalid bundle name.");
    }

    $db->beginTransaction();

    $lockName = "bundle_version_" . $bundleName;

    $lockStmt = $db->prepare("SELECT GET_LOCK(:lock_name, 10)");
    $lockStmt->execute([":lock_name" => $lockName]);

    if ((int) $lockStmt->fetchColumn() !== 1) {
        throw new Exception("Could not acquire bundle version lock.");
    }

    $versionQuery = "SELECT COALESCE(MAX(version_number), 0) + 1
                     FROM bundles
                     WHERE bundle_name = :bundle_name";

    $stmt = $db->prepare($versionQuery);
    $stmt->execute([":bundle_name" => $bundleName]);
$nextVersion = (int) $stmt->fetchColumn();
// Update the manifest before packaging the bundle.
$manifest = [
    "bundle_name" => $bundleName,
    "version" => $nextVersion
];

$manifestPath = $projectRoot . "/" . $sourceDirectory . "/manifest.json";

if (file_put_contents(
    $manifestPath,
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
) === false) {
    throw new Exception("Failed to update deployment manifest.");
}

// Create the deployment archive.
$filePath = "deployment/bundles/"
          . $bundleName . "-v" . $nextVersion . ".tar.gz";
$archivePath = $projectRoot . "/" . $filePath;
// Create a manifest for the package.
$manifest = [
    "bundle_name" => $bundleName,
    "version" => $nextVersion
];

$manifestPath = $projectRoot . "/" . $sourceDirectory . "/manifest.json";

if (file_put_contents(
    $manifestPath,
    json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)
) === false) {
    throw new Exception("Failed to create bundle manifest.");
}

$command = "tar -czf "
    . escapeshellarg($archivePath)
    . " -C " . escapeshellarg($projectRoot)
    . " " . escapeshellarg($sourceDirectory);

exec($command, $output, $result);

if ($result !== 0) {
    throw new Exception("Failed to create deployment archive.");
}
    $insertQuery = "INSERT INTO bundles
                    (bundle_name, version_number, file_path, status)
                    VALUES (:bundle_name, :version_number, :file_path, 'NEW')";

    $insertStmt = $db->prepare($insertQuery);

    $insertStmt->execute([
        ":bundle_name" => $bundleName,
        ":version_number" => $nextVersion,
        ":file_path" => $filePath
    ]);

    $db->commit();

    echo "Bundle registered successfully!" . PHP_EOL;
    echo "Bundle Name: " . $bundleName . PHP_EOL;
    echo "Version: " . $nextVersion . PHP_EOL;
    echo "Status: NEW" . PHP_EOL;
    echo "File Path: " . $filePath . PHP_EOL;

} catch (Exception $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }

    echo "Bundle registration failed: " . $e->getMessage() . PHP_EOL;
    exit(1);

} finally {
    if (isset($db, $lockName)) {
        $releaseStmt = $db->prepare("SELECT RELEASE_LOCK(:lock_name)");
        $releaseStmt->execute([":lock_name" => $lockName]);
    }
}
