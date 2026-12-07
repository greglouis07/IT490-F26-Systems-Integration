<?php
//glb9 watchlist link. browser > web server (POST) > backend (RabbitMQ)

ini_set("display_errors", "0");
ini_set("log_errors", "1");
ob_start();

header("Content-Type: application/json; charset=utf-8");


$sessionId = $_COOKIE["sessionId"] ?? "";
if ($sessionId === "") {
   http_response_code(401);
   echo json_encode(["success" => false, "message" => "Please log in."]);
   exit;
}

$input = json_decode(file_get_contents("php://input"), true) ?? [];
$action = $input["action"] ?? "";

//glb9 only the user-facing watchlist types, never send_email or the price job
if (!in_array($action, ["add_watch", "get_watchlist", "remove_watch"], true)) {
   http_response_code(400);
   echo json_encode(["success" => false, "message" => "Unsupported request."]);
   exit;
}

$root = dirname(__DIR__);
set_include_path(get_include_path() . PATH_SEPARATOR . $root . "/shared");
require_once("path.inc");
require_once("get_host_info.inc");
require_once("rabbitMQLib.inc");

// Send watchlist request through RabbitMQ
try {
    ini_set("amqp.read_timeout", "10");

    $client = new rabbitMQClient(
        $root . "/shared/githappensRabbitMQ.ini",
        "databaseServer"
    );

    $response = $client->send_request([
        "type"        => $action,
        "sessionId"   => $sessionId,
        "cardId"      => (int) ($input["cardId"] ?? 0),
        "targetPrice" => $input["targetPrice"] ?? 0
    ]);

    if (!is_array($response) || !isset($response["success"])) {
        throw new Exception("Invalid watchlist response.");
    }

    ob_clean();
    echo json_encode($response, JSON_THROW_ON_ERROR);

} catch (Throwable $error) {
    error_log("Watchlist RabbitMQ error: " . $error->getMessage());

    http_response_code(503);
    ob_clean();

    echo json_encode([
        "success" => false,
        "code" => 9,
        "message" => "Watchlist service is temporarily unavailable. Please try again."
    ]);
}

exit;
