<?php

function connectDeploymentDB() {
    $host = "localhost";
    $database = "deployment_db";
    $username = "deploy_user";

    $password = getenv("DEPLOY_DB_PASSWORD");

    if (!$password) {
        throw new RuntimeException("Database password is not configured.");
    }

    $dsn = "mysql:host=$host;dbname=$database;charset=utf8mb4";

    return new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
}
