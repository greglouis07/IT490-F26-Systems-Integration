<?php
/*
Git Happens - Frontend Authentication API

Receives login and registration requests from JavaScript
and forwards them to the RabbitMQ authentication backend.
*/

header("Content-Type: application/json");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    header("Allow: POST");

    echo json_encode([
        "success" => false,
        "message" => "Only POST requests are allowed."
    ]);
    exit;
}

// Read the JSON sent by JavaScript.
$input = json_decode(file_get_contents("php://input"), true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Invalid JSON request."
    ]);
    exit;
}

$type = $input["type"] ?? "";
$username = trim($input["username"] ?? "");
$password = $input["password"] ?? "";
$email = trim($input["email"] ?? "");
$twoFactorCode = trim((string) ($input["twoFactorCode"] ?? ""));

//if (!in_array($type, ["login", "register", "validate_session", "logout"], true)) {
if (!in_array($type, ["login", "register", "validate_session", "logout", "verify_2fa"], true)) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Unsupported authentication request."
    ]);
    exit;
}

//no user pass for session validation or logout
//if ($type !== "validate_session" && $type !== "logout" &&
if ($type !== "validate_session" && $type !== "logout" && $type !== "verify_2fa" &&
    (!is_string($username) || !is_string($password) || $username === "" || $password === "")) 
{
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Username and password are required."
    ]);
    exit;
}

// greg registration is handled by doRegister in the backend 
if  ($type ==="register" && $email === ""){
	http_response_code(400);
	echo json_encode([
		"success" => false,
		"message" => "Email is required to register."
	]);
	exit;
}
//verify needs username code no password
if ($type === "verify_2fa" && ($username === "" || $twoFactorCode === ""))
{
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Username and code are required."
    ]);
    exit;
}

//glb9 validate_session uses sessionId cookie instead of user and pass
$sessionId = $_COOKIE["sessionId"] ?? "";

if ($type === "validate_session" && $sessionId === "")
{
    http_response_code(401);
    echo json_encode([
        "success" => false,
        "message" => "Not logged in"
    ]);
    exit;
}
//glb9 logout clears cookie and deletes backend session
if ($type === "logout")
{
    setcookie("sessionId", "",
    [
        "expires" => time() - 3600,
        "path" => "/",
        "httponly" => true,
        "samesite" => "Strict"
    ]);

    if ($sessionId === "")
    {
        echo json_encode([
            "success" => true,
            "message" => "Logged out"
        ]);
        exit;
    }
}

// glb9 load rabbitMQ client libraries through ini's in shared
$projectRoot = dirname(__DIR__);
set_include_path(get_include_path() . PATH_SEPARATOR . $projectRoot . '/shared');

require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');

// This configuration will be created separately.
// It must point to Greg's broker (greg490) over Tailscale.
$configFile = $projectRoot . "/shared/githappensRabbitMQ.ini";

if (!is_file($configFile)) {
    http_response_code(503);
    echo json_encode([
        "success" => false,
        "message" => "RabbitMQ client configuration is missing."
    ]);
    exit;
}

if ($type === "validate_session" || $type === "logout")
{
    $request = [
        "type" => "$type", 
        "sessionId" => $sessionId
    ];
}
elseif ($type === "verify_2fa")
{
    $request = [
        "type" => $type,
        "username" => $username,
        "twoFactorCode" => $twoFactorCode
    ];
}
else
{
    $request = [
        "type" => $type,
        "username" => $username,
        "password" => $password
    ];
}

if ($type === "register"){
	$request["email"] = $email;
}

//glb9 drop connection after 10 seconds of waiting
ini_set("amqp.read_timeout", "15");

try {
    $client = new rabbitMQClient($configFile, "databaseServer");
    $response = $client->send_request($request);

    if (!is_array($response) || !isset($response["success"])) {
        throw new Exception("Invalid authentication response.");
    }

    //glb9 validate session check to redirect to login
    if ($type === "validate_session")
    {
        if (!$response["success"])
        {
            http_response_code(401);
        }
        echo json_encode([
            "success" => (bool) $response["success"],
            "message" => $response["message"] ?? "Session checked",
            "username" => $response["username"] ?? null 
            
        ]);
        exit;
            
    }
    if ($type === "logout")
    {
        echo json_encode([
            "success" => true,
            "message" => "Logged out"
        ]);
        exit;
    }

    //glb9 keep the backend sessionId in http only with cookies
    //if ($type === "login" && $response["success"] && !empty($response["sessionId"]))
    if (($type === "login" || $type === "verify_2fa") && $response["success"] && !empty($response["sessionId"]))
        setcookie("sessionId", $response["sessionId"],
        [
            "expires" => time() + 3600,
            "path" => "/",
            "httponly" => true,
            "samesite" => "Strict"
        ] 
    );

    // Do not return sensitive fields to the browser.
    echo json_encode([
        "success" => (bool) $response["success"],
        "message" => $response["message"] ?? "Authentication completed.",
        "twoFactorRequired" => $response["twoFactorRequired"] ?? false,
        "user" => $response["success"]
            ? [
                "id" => $response["user"]["id"] ?? null,
                "username" => $response["user"]["username"] ?? null,
                "email" => $response["user"]["email"] ?? null
            ]
            : null
    ]);

} catch (Throwable $error) {
    error_log("Authentication API error: " . $error->getMessage());

    http_response_code(503);

    echo json_encode([
        "success" => false,
        "message" => "Authentication service is currently unavailable."
    ]);
}
?>
