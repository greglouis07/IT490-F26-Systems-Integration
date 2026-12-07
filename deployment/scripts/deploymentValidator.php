<?php

echo "Git Happens Deployment Validator\n";
echo "Environment: QA\n";
echo "Mode: VALIDATION ONLY\n";

$packageName = "qa-test-v1";
$packageDir = __DIR__ . "/../packages/" . $packageName;
$manifestFile = $packageDir . "/manifest.json";

try {
    if (!is_dir($packageDir)) {
        throw new Exception("Deployment package directory not found.");
    }

    echo "SUCCESS: Deployment package directory exists\n";

    if (!is_file($manifestFile)) {
        throw new Exception("Deployment manifest not found.");
    }

    echo "SUCCESS: Deployment manifest exists\n";

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($manifest)) {
        throw new Exception("Invalid manifest structure.");
    }

    $requiredFields = [
        "deployment_id",
        "bundle_name",
        "version",
        "environment",
        "target_server",
        "entry_file"
    ];

    foreach ($requiredFields as $field) {
        if (
            !isset($manifest[$field]) ||
            !is_string($manifest[$field]) ||
            trim($manifest[$field]) === ""
        ) {
            throw new Exception("Missing or invalid field: " . $field);
        }
    }

    echo "SUCCESS: Required manifest fields verified\n";

    if ($manifest["bundle_name"] !== $packageName) {
        throw new Exception("Bundle name does not match package directory.");
    }

    if (
        $manifest["environment"] !== "QA" ||
        $manifest["target_server"] !== "frontend-qa"
    ) {
        throw new Exception("Invalid QA deployment target.");
    }

    echo "SUCCESS: QA environment and target verified\n";

    $entryFile = $manifest["entry_file"];

    if (
        basename($entryFile) !== $entryFile ||
        $entryFile === "." ||
        $entryFile === ".."
    ) {
        throw new Exception("Invalid entry file path.");
    }

    $packageRealPath = realpath($packageDir);
    $entryRealPath = realpath($packageDir . "/" . $entryFile);

    if (
        $packageRealPath === false ||
        $entryRealPath === false ||
        dirname($entryRealPath) !== $packageRealPath ||
        !is_file($entryRealPath)
    ) {
        throw new Exception("Deployment entry file not found or unsafe.");
    }

    echo "SUCCESS: Deployment entry file exists\n";
// Validate every file and directory in the deployment package.
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(
        $packageDir,
        FilesystemIterator::SKIP_DOTS
    ),
    RecursiveIteratorIterator::SELF_FIRST
);

foreach ($files as $file) {
    $path = $file->getPathname();

    // Symbolic links are not allowed in deployment packages.
    if (is_link($path)) {
        throw new Exception("Symbolic links are not allowed: " . $path);
    }

    // Only regular files and directories are allowed.
    if (!$file->isFile() && !$file->isDir()) {
        throw new Exception("Unsupported package item: " . $path);
    }

    // Prevent paths from escaping the package directory.
    $realPath = realpath($path);

    if (
        $realPath === false ||
        !str_starts_with($realPath, $packageRealPath . DIRECTORY_SEPARATOR)
    ) {
        throw new Exception("Unsafe package path: " . $path);
    }
}

echo "SUCCESS: All package files validated\n";
    echo "SUCCESS: Package validation completed\n";
    echo "No files installed.\n";

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    exit(1);
}
