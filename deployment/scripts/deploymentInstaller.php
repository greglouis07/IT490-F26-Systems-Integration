
<?php

// Git Happens Frontend QA Installer

$bundle = $argv[1] ?? "";
$environment = strtoupper($argv[2] ?? "QA");

$targets = [
    "frontend-web" => [
        "QA" => [
            "server" => "mark@100.114.115.98",
            "deployDir" => "/var/www/frontend-qa"
        ],
        "PRODUCTION" => [
            "server" => "mark@100.64.142.122",
            "deployDir" => "/var/www/frontend-prod"
        ]
    ]
];

// Identify the component from the bundle filename.
if (!preg_match('/^(frontend-web|backend|dmz)-v[0-9]+\.tar\.gz$/', $bundle, $matches)) {
    exit("ERROR: Invalid deployment bundle.\n");
}

$component = $matches[1];

// Select the destination server.
if (!isset($targets[$component][$environment])) {
    exit("ERROR: Deployment target not configured for $component in $environment.\n");
}

$server = $targets[$component][$environment]["server"];
$deployDir = $targets[$component][$environment]["deployDir"];


$timestamp = date("Ymd-His");
$archive = dirname(__DIR__) . "/bundles/" . $bundle;

// Validate bundle name.
if (!preg_match('/^frontend-web-v[0-9]+\.tar\.gz$/', $bundle)) {
    echo "ERROR: Invalid frontend bundle name.\n";
    exit(1);
}

// Check that the archive exists.
if (!is_file($archive)) {
    echo "ERROR: Bundle archive not found.\n";
    exit(1);
}

// Run a command and stop if it fails.
function runCommand($command) {
    $output = [];
    $status = 0;

    exec($command . " 2>&1", $output, $status);

    if ($status !== 0) {
        throw new Exception(implode("\n", $output));
    }
}

try {
    // Verify that the archive contains valid frontend files.
    $files = [];
    $status = 0;

    exec(
        "tar -tzf " . escapeshellarg($archive) . " 2>&1",
        $files,
        $status
    );

    if ($status !== 0 || !in_array("frontend/index.html", $files, true)) {
        throw new Exception("Invalid frontend archive.");
    }

    // Read and validate the deployment manifest.
    $manifestText = shell_exec(
        "tar -xOzf " . escapeshellarg($archive) .
        " frontend/manifest.json 2>/dev/null"
    );

    $manifest = json_decode($manifestText ?? "", true);

if (
    !is_array($manifest) ||
    ($manifest["bundle_name"] ?? "") !== "frontend-web" ||
    !is_int($manifest["version"] ?? null) ||
    $bundle !== "frontend-web-v" . $manifest["version"] . ".tar.gz"
) {
    throw new Exception("Invalid frontend deployment manifest.");
}
    echo "SUCCESS: Bundle validated.\n";

    // Transfer the archive to Frontend QA.
    runCommand(
        "scp -o BatchMode=yes " .
        escapeshellarg($archive) . " " .
        escapeshellarg($server . ":/tmp/" . $bundle)
    );

    echo "SUCCESS: Bundle transferred.\n";

    // Extract the archive into staging.
    $setup = "set -e; " .
        "mkdir -p $deployDir/staging; " .
        "rm -rf $deployDir/staging/frontend; " .
        "tar -xzf /tmp/$bundle -C $deployDir/staging; " .
        "test -f $deployDir/staging/frontend/index.html; " .
        "test -f $deployDir/staging/frontend/manifest.json";

    runCommand(
        "ssh -o BatchMode=yes " .
        escapeshellarg($server) . " " .
        escapeshellarg($setup)
    );

    echo "SUCCESS: Bundle staged.\n";

    // Back up the current version and activate the new version.
    $backup = "$deployDir/current.backup-$timestamp";

    $activate = "set -e; " .
        "test -d $deployDir/current; " .
        "test ! -e $backup; " .
        "mv $deployDir/current $backup; " .
        "if ! mv $deployDir/staging/frontend $deployDir/current; then " .
            "mv $backup $deployDir/current; " .
            "exit 1; " .
        "fi";

    runCommand(
        "ssh -o BatchMode=yes " .
        escapeshellarg($server) . " " .
        escapeshellarg($activate)
    );

    echo "SUCCESS: Frontend QA deployment completed.\n";
    echo "Bundle: $bundle\n";
    echo "Backup: " . basename($backup) . "\n";

// Record the backup for the next rollback.
$recordBackup = "printf '%s\n' " .
    escapeshellarg(basename($backup)) .
    " > " . escapeshellarg("$deployDir/last-deployment-backup.txt");

runCommand(
    "ssh -o BatchMode=yes " .
    escapeshellarg($server) . " " .
    escapeshellarg($recordBackup)
);

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
