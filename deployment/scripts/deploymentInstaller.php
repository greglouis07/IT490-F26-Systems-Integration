
<?php

// Git Happens Central Deployment Installer
// Usage: php deploymentInstaller.php <bundle.tar.gz> <DEV|QA|PRODUCTION>

$bundle = $argv[1] ?? "";
$environment = strtoupper($argv[2] ?? "");

// Deployment targets.
$targets = [
    "DEV" => [
        "frontend-web" => [
            "mark@100.65.191.29",
            "/home/mark/git/IT490-F26-Systems-Integration/frontend"
        ],
        "backend" => null,
        "dmz" => null
    ],

    "QA" => [
        "frontend-web" => [
            "mark@100.114.115.98",
            "/var/www/frontend-qa/current"
        ],
        "backend" => [
            "glb9@100.73.59.48",
            "/home/glb9/git/IT490-F26-Systems-Integration/backend"
        ],
        "dmz" => [
            "rahul@100.82.213.125",
            "/home/rahul/deployments/dmz-qa/current"
        ]
    ],

    "PRODUCTION" => [
        "frontend-web" => [
            "mark@100.64.142.122",
            "/var/www/frontend-prod/current"
        ],
        "backend" => [
            "glb9@100.81.127.19",
            "/home/glb9/git/IT490-F26-Systems-Integration/backend"
        ],
        "dmz" => [
            "rahul@100.104.248.107",
            "/home/rahul/deployments/dmz-prod/current"
        ]
    ]
];
// Run local commands.
function runCommand($command) {
    $output = [];
    $status = 0;

    exec($command . " 2>&1", $output, $status);

    if ($status !== 0) {
        throw new Exception(implode("\n", $output));
    }
}

// Run commands on the destination VM.
function runRemote($server, $command) {
    runCommand(
        "ssh -o BatchMode=yes " .
        escapeshellarg($server) . " " .
        escapeshellarg($command)
    );
}

try {
    // Validate bundle name and environment.
    if (!preg_match('/^(frontend-web|backend|dmz)-v([0-9]+)\.tar\.gz$/', $bundle, $matches)) {
        throw new Exception("Invalid bundle name.");
    }

    $bundleName = $matches[1];
    $version = (int) $matches[2];

    if ($version < 1 || !isset($targets[$environment])) {
        throw new Exception("Invalid version or environment.");
    }

    $target = $targets[$environment][$bundleName] ?? null;

    if (!$target) {
    throw new Exception("Deployment target not configured.");
    }

    [$server, $destination] = $target;

    $sources = [
        "frontend-web" => "frontend",
        "backend" => "backend",
       "dmz" => "dmz"
    ];

    $source = $sources[$bundleName];
    $archive = dirname(__DIR__) . "/bundles/" . $bundle;

    if (!is_file($archive)) {
        throw new Exception("Bundle archive not found.");
    }

    // Validate archive files.
    $files = [];
    $status = 0;

    exec("tar -tzf " . escapeshellarg($archive) . " 2>&1", $files, $status);

    if ($status !== 0 || !in_array("$source/manifest.json", $files, true)) {
        throw new Exception("Invalid bundle archive.");
    }

    // Reject files outside the expected component directory.
    foreach ($files as $file) {
        if (
            $file !== $source &&
            $file !== "$source/" &&
            !str_starts_with($file, "$source/")
        ) {
            throw new Exception("Unexpected archive path.");
        }

        if (str_contains($file, "../")) {
            throw new Exception("Unsafe archive path.");
        }
    }

    // Validate the deployment manifest.
    $manifestText = shell_exec(
        "tar -xOzf " . escapeshellarg($archive) .
        " " . escapeshellarg("$source/manifest.json") . " 2>/dev/null"
    );

    $manifest = json_decode($manifestText ?? "", true);

    $environmentLabels = [
        "DEV" => "DEV",
        "QA" => "QA",
        "PRODUCTION" => "PRODUCTION"
    ];

if (
    !is_array($manifest) ||
    ($manifest["bundle_name"] ?? "") !== $bundleName ||
    ($manifest["version"] ?? null) !== $version
) {
    throw new Exception("Bundle manifest does not match deployment request.");
}
    echo "SUCCESS: Bundle validated.\n";

    // Transfer bundle.
    runCommand(
        "scp -o BatchMode=yes " .
        escapeshellarg($archive) . " " .
        escapeshellarg("$server:/tmp/$bundle")
    );

    echo "SUCCESS: Bundle transferred.\n";

    // Resolve directories for the selected target.
    $parent = dirname($destination);
    $current = basename($destination);
    $backup = "$current.backup-" . date("Ymd-His");
    $staging = ".deployment-staging-$current";
    $record = "$parent/last-deployment-backup-$current.txt";
$previousRecord = "$record.previous";
    // Stage files without touching the running website.
    $setup = "set -e; " .
        "cd " . escapeshellarg($parent) . "; " .
        "mkdir -p " . escapeshellarg($staging) . "; " .
        "rm -rf " . escapeshellarg("$staging/$source") . "; " .
        "tar -xzf " . escapeshellarg("/tmp/$bundle") .
        " -C " . escapeshellarg($staging) . "; " .
        "test -f " . escapeshellarg("$staging/$source/manifest.json");

    runRemote($server, $setup);

    echo "SUCCESS: Bundle staged.\n";

    // Back up current files and activate the new bundle.

    // Back up the current deployment and activate the new one.
    $failedRecord = "$current.failed-record-" . date("Ymd-His");

    $activate = "set -e; " .
        "cd " . escapeshellarg($parent) . "; " .
        "test -d " . escapeshellarg($current) . "; " .
        "test ! -e " . escapeshellarg($backup) . "; " .
        "test ! -e " . escapeshellarg("$record.new") . "; " .
"test ! -e " . escapeshellarg($previousRecord) . "; " .
"if test -f " . escapeshellarg($record) . "; then " .
    "cp " . escapeshellarg($record) . " " .
        escapeshellarg($previousRecord) . "; " .
"fi; " .

       "test ! -e " . escapeshellarg($failedRecord) . "; " .
      "test -w " . escapeshellarg($parent) . "; " .
        "mv " . escapeshellarg($current) . " " . escapeshellarg($backup) . "; " .
     "if ! mv " . escapeshellarg("$staging/$source") . " ".
         escapeshellarg($current) . "; then " .
            "mv " . escapeshellarg($backup) . " " . escapeshellarg($current) . "; " .
            "exit 1; " .
        "fi; " .
        "if ! (printf '%s\n' " . escapeshellarg($backup) .
            " > " . escapeshellarg("$record.new") . " && " .
            "mv " . escapeshellarg("$record.new") . " " .
                escapeshellarg($record) . "); then " .
            "rm -f " . escapeshellarg("$record.new") . "; " .
            "mv " . escapeshellarg($current) . " " .
                escapeshellarg($failedRecord) . "; " .
            "mv " . escapeshellarg($backup) . " " .
                escapeshellarg($current) . "; " .
            "exit 1; " .
        "fi";
    runRemote($server, $activate);
// Restart the backend consumer and recover if restart fails.
if ($bundleName === "backend") {
    try {
        runRemote(
            $server,
            "sudo -n systemctl restart githappens-db.service && " .
            "systemctl is-active --quiet githappens-db.service"
        );

        echo "SUCCESS: Backend database consumer restarted.\n";
// Remove the temporary record after a successful restart.
runRemote(
    $server,
    "rm -f " . escapeshellarg($previousRecord)
);
    } catch (Throwable $restartError) {
        echo "ERROR: Backend restart failed. Attempting recovery.\n";

        $recover = "set -e; " .
            "cd " . escapeshellarg($parent) . "; " .
            "mv " . escapeshellarg($current) . " " .
                escapeshellarg($failedRecord) . "; " .
            "mv " . escapeshellarg($backup) . " " .
                escapeshellarg($current) . "; " .
"if test -f " . escapeshellarg($previousRecord) . "; then " .
    "mv " . escapeshellarg($previousRecord) . " " .
        escapeshellarg($record) . "; " .
"else " .
    "rm -f " . escapeshellarg($record) . "; " .
"fi";
        runRemote($server, $recover);

        runRemote(
            $server,
            "sudo -n systemctl restart githappens-db.service"
        );

        throw new Exception(
            "Backend deployment failed; previous version restored."
        );
    }
}
    echo "SUCCESS: Deployment completed.\n";
    echo "Component: $bundleName\n";
    echo "Environment: $environment\n";
    echo "Server: $server\n";
    echo "Backup: $backup\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
