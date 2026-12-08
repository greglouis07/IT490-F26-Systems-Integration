
<?php

// Git Happens Deployment Validator
// Environment: QA
// Validates deployment packages without installing files.

echo "Git Happens Deployment Validator\n";
echo "Environment: QA\n";
echo "Mode: VALIDATION ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$packageName = $argv[1] ?? "";

try {
    // Validate the deployment directory.
    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // Validate the requested package name.
    if (
        !is_string($packageName) ||
        !preg_match('/^[a-zA-Z0-9_-]+$/', $packageName)
    ) {
        throw new RuntimeException(
            "Invalid or missing deployment package name."
        );
    }

    $packagesRoot = $baseDir . "/packages";
    $packageDir = $packagesRoot . "/" . $packageName;
    $manifestFile = $packageDir . "/manifest.json";

    // Verify the package directory.
    if (
        !is_dir($packagesRoot) ||
        is_link($packagesRoot) ||
        !is_dir($packageDir) ||
        is_link($packageDir)
    ) {
        throw new RuntimeException(
            "Deployment package directory not found or unsafe."
        );
    }

    $packagesRealPath = realpath($packagesRoot);
    $packageRealPath = realpath($packageDir);

    if (
        $packagesRealPath === false ||
        $packageRealPath === false ||
        dirname($packageRealPath) !== $packagesRealPath
    ) {
        throw new RuntimeException(
            "Package is outside the allowed deployment directory."
        );
    }

    echo "SUCCESS: Deployment package directory exists\n";

    // Verify the manifest.
    if (!is_file($manifestFile) || is_link($manifestFile)) {
        throw new RuntimeException(
            "Deployment manifest missing or unsafe."
        );
    }

    echo "SUCCESS: Deployment manifest exists\n";

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($manifest)) {
        throw new RuntimeException(
            "Invalid deployment manifest structure."
        );
    }

    // Verify required manifest fields.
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
            throw new RuntimeException(
                "Missing or invalid manifest field: " . $field
            );
        }
    }

    echo "SUCCESS: Required manifest fields verified\n";

    // Confirm the manifest belongs to this package.
    if ($manifest["bundle_name"] !== $packageName) {
        throw new RuntimeException(
            "Bundle name does not match package directory."
        );
    }

    // Restrict deployments to the QA frontend.
    if (
        $manifest["environment"] !== "QA" ||
        $manifest["target_server"] !== "frontend-qa"
    ) {
        throw new RuntimeException(
            "Invalid deployment environment or target server."
        );
    }

    echo "SUCCESS: QA environment and target verified\n";

    // Validate deployment identifiers and version.
    if (
        !preg_match(
            '/^[a-zA-Z0-9_.-]+$/',
            $manifest["deployment_id"]
        ) ||
        !preg_match(
            '/^[a-zA-Z0-9_.-]+$/',
            $manifest["version"]
        )
    ) {
        throw new RuntimeException(
            "Invalid deployment ID or version."
        );
    }

    // Check the main frontend entry file.
    $entryFile = $manifest["entry_file"];

    if (
        !preg_match('/^[a-zA-Z0-9_.-]+$/', $entryFile) ||
        $entryFile === "." ||
        $entryFile === ".."
    ) {
        throw new RuntimeException(
            "Invalid deployment entry file name."
        );
    }

    $entryPath = $packageDir . "/" . $entryFile;
    $entryRealPath = realpath($entryPath);

    if (
        $entryRealPath === false ||
        dirname($entryRealPath) !== $packageRealPath ||
        !is_file($entryPath) ||
        is_link($entryPath)
    ) {
        throw new RuntimeException(
            "Deployment entry file missing or unsafe."
        );
    }

    echo "SUCCESS: Deployment entry file exists\n";

    // Validate every file and directory in the package.
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(
            $packageRealPath,
            FilesystemIterator::SKIP_DOTS
        ),
        RecursiveIteratorIterator::SELF_FIRST
    );

    $fileCount = 0;
    $directoryCount = 0;

    foreach ($iterator as $item) {
        $itemPath = $item->getPathname();

        // Reject symbolic links.
        if ($item->isLink()) {
            throw new RuntimeException(
                "Symbolic links are not allowed: " .
                $itemPath
            );
        }

        // Confirm each item is a regular file or directory.
        if (!$item->isFile() && !$item->isDir()) {
            throw new RuntimeException(
                "Unsupported deployment package item: " .
                $itemPath
            );
        }

        // Prevent paths from escaping the package.
        $itemRealPath = realpath($itemPath);

        if (
            $itemRealPath === false ||
            !str_starts_with(
                $itemRealPath,
                $packageRealPath . "/"
            )
        ) {
            throw new RuntimeException(
                "Unsafe deployment package path: " .
                $itemPath
            );
        }

        if ($item->isDir()) {
            $directoryCount++;
        } else {
            if (!is_readable($itemPath)) {
                throw new RuntimeException(
                    "Unreadable deployment file: " .
                    $itemPath
                );
            }

            $fileCount++;
        }
    }

    echo "SUCCESS: All package files validated\n";
    echo "Files checked: " . $fileCount . "\n";
    echo "Subdirectories checked: " . $directoryCount . "\n";

    echo "SUCCESS: Deployment package validation completed\n";
    echo "Package: " . $packageName . "\n";
    echo "Version: " . $manifest["version"] . "\n";
    echo "Target: frontend-qa\n";
    echo "No files installed.\n";

    exit(0);

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "Deployment package validation failed.\n";
    echo "No files installed.\n";

    exit(1);
}
