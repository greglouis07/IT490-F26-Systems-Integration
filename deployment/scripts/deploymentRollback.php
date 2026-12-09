
<?php

// Git Happens Frontend QA Rollback

$server = "mark@100.114.115.98";
$deployDir = "/var/www/frontend-qa";

// Run a command on Frontend QA.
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
// Read the backup saved by the latest deployment.
$backup = runRemote(
    $server,
    "cat $deployDir/last-deployment-backup.txt"
);

if (!preg_match('/^current\.backup-[0-9]{8}-[0-9]{6}(-[a-f0-9]+)?$/', $backup)) {
    throw new Exception("No valid backup found.");
}

    // Display the current and backup versions.
    $current = runRemote(
        $server,
        "cat $deployDir/current/manifest.json"
    );

    $previous = runRemote(
        $server,
        "cat " . escapeshellarg("$deployDir/$backup/manifest.json")
    );

    echo "Current deployment:\n$current\n\n";
    echo "Backup selected: $backup\n";
    echo "Version to restore:\n$previous\n\n";

    // Confirm before changing the website.
    echo "Restore this backup? (yes/no): ";
    $confirm = trim(fgets(STDIN));

    if ($confirm !== "yes") {
        exit("Rollback cancelled.\n");
    }

    // Restore the backup and preserve the current version.
    $command = "set -e; " .
        "cd $deployDir; " .
        "test -d " . escapeshellarg($backup) . "; " .
        "test -f " . escapeshellarg("$backup/manifest.json") . "; " .
        "test -d current; " .
        "failed=current.failed-$(date +%Y%m%d-%H%M%S); " .
        "test ! -e \"\$failed\"; " .
        "mv current \"\$failed\"; " .
        "if ! mv " . escapeshellarg($backup) . " current; then " .
            "mv \"\$failed\" current; " .
            "exit 1; " .
        "fi; " .
        "cat current/manifest.json";

echo runRemote($server, $command) . "\n";

// Clear the rollback record after a successful restore.
runRemote(
    $server,
    "rm -f $deployDir/last-deployment-backup.txt"
);

echo "SUCCESS: Frontend QA rollback completed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
