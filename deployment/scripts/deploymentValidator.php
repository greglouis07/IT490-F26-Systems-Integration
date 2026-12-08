
<?php

// Git Happens Deployment Validator
// Environment: QA
// Validates frontend, backend, and DMZ packages.
// Does not install or transfer files.

echo "Git Happens Deployment Validator\n";
echo "Environment: QA\n";
echo "Mode: VALIDATION ONLY\n";

$baseDir = realpath(__DIR__ . "/..");
$packageName = $argv[1] ?? "";

// Approved QA deployment targets.
$allowedTargets = [
    "frontend-qa" => [
        "component" => "frontend",
        "required_files" => ["index.html"]
    ],
    "backend-qa" => [
        "component" => "backend",
        "required_files" => ["rabbitMQServer.php"]
    ],
    "dmz-qa" => [
        "component" => "dmz",
        "required_files" => []
    ]
];

try {

    // 1. Validate deployment directory.
    if ($baseDir === false) {
        throw new RuntimeException(
            "Deployment directory not found."
        );
    }

    // 2. Validate package name.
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

    // 3. Verify package directory.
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

    // 4. Verify manifest.
    if (!is_file($manifestFile) || is_link($manifestFile)) {
        throw new RuntimeException(
            "Deployment manifest missing or unsafe."
        );
    }

    $manifest = json_decode(
        file_get_contents($manifestFile),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($manifest) ||
        array_is_list($manifest)
    ) {
        throw new RuntimeException(
            "Invalid deployment manifest structure."
        );
    }

    echo "SUCCESS: Deployment manifest exists\n";

    // 5. Validate required manifest fields.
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

    // 6. Confirm bundle name matches directory.
    if ($manifest["bundle_name"] !== $packageName) {
        throw new RuntimeException(
            "Bundle name does not match package directory."
        );
    }

    // 7. Validate environment and target.
    $targetServer = $manifest["target_server"];

    if (
        $manifest["environment"] !== "QA" ||
        !isset($allowedTargets[$targetServer])
    ) {
        throw new RuntimeException(
            "Invalid deployment environment or target server."
        );
    }

    $targetSettings = $allowedTargets[$targetServer];
    $expectedComponent = $targetSettings["component"];

    // Existing frontend packages may omit component.
    // Backend and DMZ must explicitly declare it.
    $component = $manifest["component"] ?? null;

    if (
        $component === null &&
        $targetServer === "frontend-qa"
    ) {
        $component = "frontend";
    }

    if ($component !== $expectedComponent) {
        throw new RuntimeException(
            "Deployment component does not match target server."
        );
    }

    echo "SUCCESS: QA target and component verified\n";
    echo "Component: " . $component . "\n";
    echo "Target: " . $targetServer . "\n";

    // 8. Validate deployment ID and version.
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

    // 9. Validate package entry file.
    $entryFile = $manifest["entry_file"];

    if (
        !preg_match(
            '/^[a-zA-Z0-9_.-]+$/',
            $entryFile
        ) ||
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

    // 10. Check component-specific required files.
    foreach (
        $targetSettings["required_files"] as $requiredFile
    ) {
        $requiredPath =
            $packageDir . "/" . $requiredFile;

        if (
            !is_file($requiredPath) ||
            is_link($requiredPath) ||
            dirname(realpath($requiredPath) ?: "")
                !== $packageRealPath
        ) {
            throw new RuntimeException(
                "Missing or unsafe required file: " .
                $requiredFile
            );
        }
    }

    echo "SUCCESS: Component-specific files verified\n";

    // DMZ packages must contain an application entry file.
    // The exact DMZ filename is supplied in entry_file.
    // The manifest alone is not sufficient.
    if (
        $component === "dmz" &&
        $entryFile === "manifest.json"
    ) {
        throw new RuntimeException(
            "DMZ entry_file must identify an application file."
        );
    }

    // 11. Validate all package files and directories.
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

        // Allow only regular files and directories.
        if (!$item->isFile() && !$item->isDir()) {
            throw new RuntimeException(
                "Unsupported package item: " .
                $itemPath
            );
        }

        // Prevent escaping the package directory.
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

    if ($fileCount < 2) {
        throw new RuntimeException(
            "Package must contain a manifest and application files."
        );
    }

    echo "SUCCESS: All package files validated\n";
    echo "Files checked: " . $fileCount . "\n";
    echo "Subdirectories checked: " . $directoryCount . "\n";

    // 12. Print validation summary.
    echo "SUCCESS: Deployment package validation completed\n";
    echo "Package: " . $packageName . "\n";
    echo "Version: " . $manifest["version"] . "\n";
    echo "Component: " . $component . "\n";
    echo "Target: " . $targetServer . "\n";
    echo "No files installed.\n";

    exit(0);

} catch (Throwable $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
    echo "Deployment package validation failed.\n";
    echo "No files installed.\n";

    exit(1);
}
