
<?php

// Git Happens Central Rollback
// Usage: php deploymentRollback.php <component> <environment>

$component = $argv[1] ?? "";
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
// Execute a command on the target VM.
function runRemote($server, $command) {
    $output = [];
    $status = 0;

    exec(
        "ssh -o BatchMode=yes " .
        escapeshellarg($server) . " " .
        escapeshellarg($command) . " 2>&1",
        $output,
        $status
    );

    if ($status !== 0) {
        throw new Exception(implode("\n", $output));
    }

    return trim(implode("\n", $output));
}

try {
    // Select the component and environment.
    $target = $targets[$environment][$component] ?? null;

    if (!$target) {
        throw new Exception("Invalid or unconfigured deployment target.");
    }

    [$server, $destination] = $target;

    $parent = dirname($destination);
    $current = basename($destination);
    $record = "last-deployment-backup-$current.txt";

    // Read the backup recorded by the installer.
    $backup = runRemote(
        $server,
        "cat " . escapeshellarg("$parent/$record")
    );

    // Validate the backup name.
    if (!preg_match(
        '/^' . preg_quote($current, '/') . '\.backup-[0-9]{8}-[0-9]{6}$/',
        $backup
    )) {
        throw new Exception("Invalid backup record.");
    }

    // Check that both directories exist.
    runRemote(
        $server,
        "test -d " . escapeshellarg($destination) .
        " && test -d " . escapeshellarg("$parent/$backup")
    );

    echo "Component: $component\n";
    echo "Environment: $environment\n";
    echo "Server: $server\n";
    echo "Backup selected: $backup\n\n";

    // Ask before restoring.
    echo "Restore this backup? (yes/no): ";
    $confirm = trim(fgets(STDIN));

    if ($confirm !== "yes") {
        exit("Rollback cancelled.\n");
    }

    // Preserve the current version and restore the backup.
    $command = "set -e; " .
        "cd " . escapeshellarg($parent) . "; " .
        "test -d " . escapeshellarg($backup) . "; " .
        "test -d " . escapeshellarg($current) . "; " .
        'failed="' . $current . '.failed-$(date +%Y%m%d-%H%M%S)"; ' .
        'test ! -e "$failed"; ' .
        "mv " . escapeshellarg($current) . ' "$failed"; ' .
        "if ! mv " . escapeshellarg($backup) . " " .
            escapeshellarg($current) . "; then " .
            'mv "$failed" ' . escapeshellarg($current) . "; " .
            "exit 1; " .
        "fi; " .
        "rm " . escapeshellarg($record) . ";";

    runRemote($server, $command);
// Restart the database consumer after a backend rollback.
if ($component === "backend") {
    runRemote(
        $server,
        "sudo -n systemctl restart githappens-db.service && " .
"systemctl is-active --quiet githappens-db.service"
    );

    echo "SUCCESS: Backend database consumer restarted.\n";
}
    echo "SUCCESS: Rollback completed.\n";
    echo "Component: $component\n";
    echo "Environment: $environment\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
