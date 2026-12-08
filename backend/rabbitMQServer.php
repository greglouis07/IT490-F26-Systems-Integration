#!/usr/bin/php
<?php
set_include_path(get_include_path() . PATH_SEPARATOR . __DIR__ . '/../shared');
require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');
require_once(__DIR__ . '/../shared/logger.php'); //sendLog() requirement for decentralized logging
//glb9 moved database login to shared/githappensDatabase.ini
$db = parse_ini_file(__DIR__ . '/../shared/githappensDatabase.ini', true);
if ($db == false || !isset($db['database']))
   {
       die("Missing or invalid githappensDatabase.ini" . PHP_EOL);
   }
   $DB_HOST = $db['database']["DB_HOST"];
   $DB_USER = $db['database']['DB_USER'];
   $DB_PASSWORD = $db['database']['DB_PASSWORD'];
   $DB_NAME = $db['database']['DB_NAME'];
   $DB_PORT = (int) $db['database']['DB_PORT'];
function doLogin($username, $password)
{
   // lookup username in database
   // check password
   // return true;
   //return false if not valid
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   //aleens frontend commit 10/14
   if (!is_string($username) || !is_string($password) ||
       $username == "" || strlen($username) > 30 ||
       $password == "" || strlen($password) > 4096)
   {
       return array(
           "success" => false,
           "message" => "Invalid username or password",
           "code" => 3
       );
   }

//glb9 echo add ons
   echo "connecting to database at $DB_HOST..." . PHP_EOL;

   $mysqli = new mysqli(
       $DB_HOST,
       $DB_USER,
       $DB_PASSWORD,
       $DB_NAME,
       $DB_PORT
   );
   echo  "connected" . PHP_EOL;
   //glb9 removing this if statement because this error will catch further down its unneeded
   //if ($mysqli->connect_error)
   //{
   //    return array(
   //        "success" => false,
   //        "message" => "Database connection failed: " . $mysqli->connect_error
   //    );
   //}
   $stmt = $mysqli->prepare(
       "SELECT id, username, email, password
        FROM users
        WHERE username = ?"
   );
   if (!$stmt)
   {
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Database query failed",
           "code" => 9
       );
   }
   $stmt->bind_param("s", $username);
   $stmt->execute();
   echo "query complete" . PHP_EOL;
   $result = $stmt->get_result();
   if ($result->num_rows === 0)
   {
       $stmt->close();
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Invalid username or password",
           "code" => 3
       );
   }
   $user = $result->fetch_assoc();
   $stmt->close();
//glb9 hash checking
   if (!password_verify($password, $user['password']))
   {
       //glb9 avoid close after correct password
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Invalid username or password",
           "code" => 3
       );
   }

   //2FA 6 digit code
   $code = str_pad((string) random_int(0, 999999), 6, "0", STR_PAD_LEFT);
   $codeHash = password_hash($code, PASSWORD_DEFAULT);
   //one code per user, a new login overwrites the old code
   $stmt = $mysqli->prepare(
       "REPLACE INTO twoFactorCodes (user_id, code_hash, attempts, expires_at) VALUES (?, ?, 0, DATE_ADD(NOW(), INTERVAL 10 MINUTE))"
   );
   $stmt->bind_param("is", $user['id'], $codeHash);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();

   //send the code through the DMZ
   $dmzClient = new rabbitMQClient("githappensRabbitMQ.ini", "dmzServer");
   $email = $dmzClient->send_request(array(
       "type" => "send_email",
       "toEmail" => $user['email'],
       "subject" => "Git Happens login code",
       "body" => "Your Git Happens login code is " . $code . ". It expires in 10 minutes."
   ));
   unset($dmzClient);

   if (!is_array($email) || empty($email['success']))
   {
       return array(
           "success" => false,
           "message" => "Could not send login code",
           "code" => 9
       );
   }
   return array(
       "success" => true,
       "message" => "Login code sent to your email",
       "twoFactorRequired" => true,
       "username" => $user['username']
   );

   /*
   //glb9 create backend session 1 hour expiration
   $sessionId = bin2hex(random_bytes(32));
   $stmt = $mysqli->prepare(
       "INSERT INTO sessions (sessionId, user_id, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
   );
   $stmt->bind_param("si", $sessionId, $user['id']);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();
   return array(
       "success" => true,
       "message" => "Login successful",
       "sessionId" => $sessionId,
       "user" => array(
           "id" => $user['id'],
           "username" => $user['username'],
           "email" => $user['email']
       )
   );
   */
}

//2FA check the code, create the session if it matches
function doVerifyTwoFactor($username, $code)
{
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   if (!is_string($username) || !is_string($code) ||
       $username == "" || strlen($username) > 30 ||
       !preg_match('/^[0-9]{6}$/', $code))
   {
       return array(
           "success" => false,
           "message" => "Invalid username or code",
           "code" => 3
       );
   }

   $mysqli = new mysqli(
       $DB_HOST,
       $DB_USER,
       $DB_PASSWORD,
       $DB_NAME,
       $DB_PORT
   );
   //expiry check
   $stmt = $mysqli->prepare(
       "SELECT u.id, u.username, u.email, t.code_hash, t.attempts, (t.expires_at > NOW()) AS notExpired
        FROM users u
        JOIN twoFactorCodes t ON t.user_id = u.id
        WHERE u.username = ?"
   );
   if (!$stmt)
   {
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Database query failed",
           "code" => 9
       );
   }
   $stmt->bind_param("s", $username);
   $stmt->execute();
   $result = $stmt->get_result();
   if ($result->num_rows === 0)
   {
       $stmt->close();
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Invalid username or code",
           "code" => 3
       );
   }
   $row = $result->fetch_assoc();
   $stmt->close();

   //expired or 5 wrong tries
   if (!$row['notExpired'] || $row['attempts'] >= 5)
   {
       $stmt = $mysqli->prepare("DELETE FROM twoFactorCodes WHERE user_id = ?");
       $stmt->bind_param("i", $row['id']);
       $stmt->execute();
       $stmt->close();
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Code expired, please log in again",
           "code" => 3
       );
   }

   //wrong code count
   if (!password_verify($code, $row['code_hash']))
   {
       $stmt = $mysqli->prepare("UPDATE twoFactorCodes SET attempts = attempts + 1 WHERE user_id = ?");
       $stmt->bind_param("i", $row['id']);
       $stmt->execute();
       $stmt->close();
       $mysqli->close();
       return array(
           "success" => false,
           "message" => "Invalid username or code",
           "code" => 3
       );
   }

   //good code check
   $stmt = $mysqli->prepare("DELETE FROM twoFactorCodes WHERE user_id = ?");
   $stmt->bind_param("i", $row['id']);
   $stmt->execute();
   $stmt->close();

   //create backend session 1 hour expiration
   $sessionId = bin2hex(random_bytes(32));
   $stmt = $mysqli->prepare(
       "INSERT INTO sessions (sessionId, user_id, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))"
   );
   $stmt->bind_param("si", $sessionId, $row['id']);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();
   return array(
       "success" => true,
       "message" => "Login successful",
       "sessionId" => $sessionId,
       "user" => array(
           "id" => $row['id'],
           "username" => $row['username'],
           "email" => $row['email']
       )
   );
}

//glb9 registration, validation
function doRegister($username, $email, $password)
{
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   if (!is_string($username) || !is_string($email) || !is_string($password))
   {
       return array(
           "success" => false,
           "message" => "Invalid registration information",
           "code" => 2
       );
   }

   $username = trim($username);
   $email = trim($email);
   if (!preg_match('/^[A-Za-z0-9_-]{3,30}$/', $username))
   {
       return array(
           "success" => false,
           "message" => "Username must be 3-30 letters, numbers, or _, -",
           "code" => 2
       );
   }
   if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) >255)
   {
       return array(
           "success" => false,
           "message" => "Invalid email address",
           "code" => 2
       );
   }
   if (strlen($password) < 8 || strlen($password) > 72)
   {
       return array(
           "success" => false,
           "message" => "Password must be atleast 8 characters",
           "code" => 2
       );
   }
   //glb9 never store the actual password ONLY the hash
   $passwordHash = password_hash($password, PASSWORD_DEFAULT);
   echo "connecting to database at $DB_HOST..." . PHP_EOL;
   $mysqli = new mysqli(
       $DB_HOST,
       $DB_USER,
       $DB_PASSWORD,
       $DB_NAME,
       $DB_PORT
   );
   try
   {
       $stmt = $mysqli->prepare(
           "INSERT INTO users (username, email, password) VALUES (?, ?, ?)"
       );
       $stmt->bind_param("sss", $username, $email, $passwordHash);
       $stmt->execute();
       $stmt->close();
   }
   catch (mysqli_sql_exception $e)
   {
       $mysqli->close();
       //glb9 1062 = duplicate username or email already taken
       if ($e->getCode() == 1062)
       {
           return array(
               "success" => false,
               "message" => "Username or email already exists",
               "code" => 4
           );
       }
       throw $e; // anything else falls into the requestProcessor catch
   }
   $mysqli->close();
   echo "Registered user: $username" . PHP_EOL;
   return array(
       "success" => true,
       "message" => "Registration successful"
   );
}
//glb9 check session expiration
function doValidate($sessionId)
{
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   $mysqli = new mysqli($DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT);
   $stmt = $mysqli->prepare(
       "SELECT users.username
       FROM sessions
       JOIN users ON users.id = sessions.user_id
       WHERE sessions.sessionId = ? AND sessions.expires_at > NOW()"
   );
   $stmt->bind_param("s", $sessionId);
   $stmt->execute();
   $result = $stmt->get_result();
   $row = $result->fetch_assoc();
   $stmt->close();
   $mysqli->close();
   if (!$row)
   {
       return array(
           "success" => false,
           "message" => "Invalid or expired session",
           "code" => 5
       );
   }

   return array(
       "success" => true,
       "message" => "Session is valid",
       "username" => $row['username']
   );
}
//glb9 logout
function doLogout($sessionId)
{
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   $mysqli = new mysqli($DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT);
   $stmt = $mysqli->prepare("DELETE FROM sessions WHERE sessionId = ?");
   $stmt->bind_param("s", $sessionId);
   $stmt->execute();
   $deleted = $stmt->affected_rows;
   $stmt->close();
   $mysqli->close();
   if ($deleted === 0)
   {
       return array(
           "success" => false,
           "message" => "Invalid or expired session",
           "code" => 5
       );
   }
   return array(
       "success" => true,
       "message" => "Logged out"
   );
}
function dbConnect()
{
   global $DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT;
   return new mysqli($DB_HOST, $DB_USER, $DB_PASSWORD, $DB_NAME, $DB_PORT);
}
function sessionUser($mysqli, $sessionId)
{
   if (!is_string($sessionId) || $sessionId === "") return null;
   $stmt = $mysqli->prepare(
       "SELECT users.id, users.username
        FROM sessions
        JOIN users ON users.id = sessions.user_id
        WHERE sessions.sessionId = ? AND sessions.expires_at > NOW()"
   );
   $stmt->bind_param("s", $sessionId);
   $stmt->execute();
   $row = $stmt->get_result()->fetch_assoc();
   $stmt->close();
   return $row ?: null;
}
function badSession()
{
   return array("success" => false, "message" => "Invalid or expired session", "code" => 5);
}
function doListPosts($sessionId)
{
   $mysqli = dbConnect();
   if (!sessionUser($mysqli, $sessionId)) { $mysqli->close(); return badSession(); }
   $result = $mysqli->query(
       "SELECT p.id, p.title, p.body, p.created_at, u.username,
               (SELECT COUNT(*) FROM replies r WHERE r.post_id = p.id) AS reply_count
        FROM posts p
        JOIN users u ON u.id = p.user_id
        ORDER BY p.created_at DESC
        LIMIT 100"
   );
   $posts = $result->fetch_all(MYSQLI_ASSOC);
   $mysqli->close();
   return array("success" => true, "posts" => $posts);
}
function doGetPost($sessionId, $postId)
{
   $mysqli = dbConnect();
   if (!sessionUser($mysqli, $sessionId)) { $mysqli->close(); return badSession(); }
   $postId = (int) $postId;
   $stmt = $mysqli->prepare(
       "SELECT p.id, p.title, p.body, p.created_at, u.username
        FROM posts p JOIN users u ON u.id = p.user_id
        WHERE p.id = ?"
   );
   $stmt->bind_param("i", $postId);
   $stmt->execute();
   $post = $stmt->get_result()->fetch_assoc();
   $stmt->close();
   if (!$post)
   {
       $mysqli->close();
       return array("success" => false, "message" => "Post not found", "code" => 6);
   }
   $stmt = $mysqli->prepare(
       "SELECT r.id, r.body, r.created_at, u.username
        FROM replies r JOIN users u ON u.id = r.user_id
        WHERE r.post_id = ?
        ORDER BY r.created_at ASC"
   );
   $stmt->bind_param("i", $postId);
   $stmt->execute();
   $replies = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
   $stmt->close();
   $mysqli->close();
   return array("success" => true, "post" => $post, "replies" => $replies);
}
function doCreatePost($sessionId, $title, $body)
{
   if (!is_string($title) || !is_string($body))
       return array("success" => false, "message" => "Invalid post", "code" => 2);
   $title = trim($title);
   $body  = trim($body);
   if ($title === "" || mb_strlen($title) > 150)
       return array("success" => false, "message" => "Title must be 1-150 characters", "code" => 2);
   if ($body === "" || mb_strlen($body) > 5000)
       return array("success" => false, "message" => "Description must be 1-5000 characters", "code" => 2);
   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }
   $stmt = $mysqli->prepare("INSERT INTO posts (user_id, title, body) VALUES (?, ?, ?)");
   $stmt->bind_param("iss", $user['id'], $title, $body);
   $stmt->execute();
   $newId = $mysqli->insert_id;
   $stmt->close();
   $mysqli->close();
   return array("success" => true, "message" => "Post created", "postId" => $newId);
}
function doCreateReply($sessionId, $postId, $body)
{
   if (!is_string($body))
       return array("success" => false, "message" => "Invalid reply", "code" => 2);
   $body = trim($body);
   if ($body === "" || mb_strlen($body) > 5000)
       return array("success" => false, "message" => "Reply must be 1-5000 characters", "code" => 2);
   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }
   $postId = (int) $postId;
   $stmt = $mysqli->prepare("SELECT id FROM posts WHERE id = ?");
   $stmt->bind_param("i", $postId);
   $stmt->execute();
   $exists = $stmt->get_result()->fetch_assoc();
   $stmt->close();
   if (!$exists)
   {
       $mysqli->close();
       return array("success" => false, "message" => "Post not found", "code" => 6);
   }
   $stmt = $mysqli->prepare("INSERT INTO replies (post_id, user_id, body) VALUES (?, ?, ?)");
   $stmt->bind_param("iis", $postId, $user['id'], $body);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();
   return array("success" => true, "message" => "Reply posted");
}

//glb9 watchlist handlers: add a card, change target price of card
function doAddWatch($sessionId, $cardId, $targetPrice)
{
   if (!is_numeric($cardId) || !is_numeric($targetPrice))
       return array("success" => false, "message" => "Invalid watchlist entry", "code" => 2);

   $cardId = (int) $cardId;
   $targetPrice = round((float) $targetPrice, 2);

   if ($cardId <= 0 || $targetPrice <= 0 || $targetPrice > 99999999.99)
       return array("success" => false, "message" => "Invalid card or target price", "code" => 2);

   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user)
   {
       $mysqli->close(); return badSession();
   }

   $stmt = $mysqli->prepare("SELECT id FROM cards WHERE id = ?");
   $stmt->bind_param("i", $cardId);
   $stmt->execute();
   $exists = $stmt->get_result()->fetch_assoc();
   $stmt->close();

   if(!$exists)
   {
       $mysqli->close();
       return array("success" => false, "message" => "Card not found", "code" => 7);
   }

   //glb9 update price if its being watched, reset alert
   $stmt = $mysqli->prepare(
       "INSERT INTO watchlist (user_id, card_id, target_price) VALUES (?, ?, ?)
       ON DUPLICATE KEY UPDATE target_price = VALUES(target_price), alerted_at = NULL"
   );
   $stmt->bind_param("iid", $user['id'], $cardId, $targetPrice);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();

   return array("success" => true, "message" => "Added to watchlist");
}

//glb9 every card and current price
function doGetWatchlist($sessionId)
{
   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }

   $stmt = $mysqli->prepare(
       "SELECT w.card_id, c.name, c.set_name, c.number, c.image_url,
               c.market_price, w.target_price, w.alerted_at, w.created_at
        FROM watchlist w
        JOIN cards c ON c.id = w.card_id
        WHERE w.user_id = ?
        ORDER BY w.created_at DESC"
   );
   $stmt->bind_param("i", $user['id']);
   $stmt->execute();
   $watchlist = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
   $stmt->close();
   $mysqli->close();

   return array("success" => true, "message" => "Watchlist loaded", "watchlist" => $watchlist);
}

//glb9 watchlist: stop watching a card
function doRemoveWatch($sessionId, $cardId)
{
   if (!is_numeric($cardId) || (int) $cardId <= 0)
       return array("success" => false, "message" => "Invalid card", "code" => 2);

   $cardId = (int) $cardId;

   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }

   $stmt = $mysqli->prepare("DELETE FROM watchlist WHERE user_id = ? AND card_id = ?");
   $stmt->bind_param("ii", $user['id'], $cardId);
   $stmt->execute();
   $removed = $stmt->affected_rows;
   $stmt->close();
   $mysqli->close();

   if ($removed === 0)
       return array("success" => false, "message" => "Card is not on your watchlist", "code" => 7);

   return array("success" => true, "message" => "Removed from watchlist");
}

function doAddToCollection($sessionId, $cardId)
{
   if (!is_numeric($cardId) || (int) $cardId <= 0)
       return array("success" => false, "message" => "Invalid card", "code" => 2);

   $cardId = (int) $cardId;

   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }

   $stmt = $mysqli->prepare("SELECT id FROM cards WHERE id = ?");
   $stmt->bind_param("i", $cardId);
   $stmt->execute();
   $exists = $stmt->get_result()->fetch_assoc();
   $stmt->close();

   if (!$exists)
   {
       $mysqli->close();
       return array("success" => false, "message" => "Card not found", "code" => 7);
   }

   $stmt = $mysqli->prepare(
       "INSERT INTO collection (user_id, card_id) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE quantity = quantity + 1"
   );
   $stmt->bind_param("ii", $user['id'], $cardId);
   $stmt->execute();
   $stmt->close();
   $mysqli->close();

   return array("success" => true, "message" => "Added to collection");
}

function doGetCollection($sessionId)
{
   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }

   $stmt = $mysqli->prepare(
       "SELECT c.id, c.name, c.set_name, c.number, c.rarity,
               c.printing AS printing_type, c.image_url AS image,
               c.market_price, col.quantity
        FROM collection col
        JOIN cards c ON c.id = col.card_id
        WHERE col.user_id = ?
        ORDER BY col.added_at DESC"
   );
   $stmt->bind_param("i", $user['id']);
   $stmt->execute();
   $collection = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
   $stmt->close();
   $mysqli->close();

   return array("success" => true, "message" => "Collection loaded", "collection" => $collection);
}

function doRemoveFromCollection($sessionId, $cardId)
{
   if (!is_numeric($cardId) || (int) $cardId <= 0)
       return array("success" => false, "message" => "Invalid card", "code" => 2);

   $cardId = (int) $cardId;

   $mysqli = dbConnect();
   $user = sessionUser($mysqli, $sessionId);
   if (!$user) { $mysqli->close(); return badSession(); }

   $stmt = $mysqli->prepare("DELETE FROM collection WHERE user_id = ? AND card_id = ?");
   $stmt->bind_param("ii", $user['id'], $cardId);
   $stmt->execute();
   $removed = $stmt->affected_rows;
   $stmt->close();
   $mysqli->close();

   if ($removed === 0)
       return array("success" => false, "message" => "Card is not in your collection", "code" => 7);

   return array("success" => true, "message" => "Removed from collection");
}

//BROWSE SAVED CARDS

// ---------------------------------------------
// BROWSE SAVED POKEMON CARDS
// ---------------------------------------------

function doBrowseCards($sort)
{
    // Only allow supported sorting options
    $allowedSorts = ["recent", "price_low", "price_high"];

    if (!is_string($sort) || !in_array($sort, $allowedSorts, true)) {
        return array(
            "success" => false,
            "message" => "Invalid browse sort option",
            "code" => 2
        );
    }

    // Match sorting options to safe SQL statements
    switch ($sort) {
        case "price_low":
            $orderBy = "market_price ASC, id ASC";
            break;

        case "price_high":
            $orderBy = "market_price DESC, id ASC";
            break;

        default:
            $orderBy = "updated_at DESC, id DESC";
            break;
    }

    $mysqli = dbConnect();

    $sql = "
        SELECT id, name, clean_name, set_name, number,
               rarity, printing, image_url, market_price,
               market_price_as_of, updated_at
        FROM cards
        WHERE image_url IS NOT NULL
          AND image_url != ''
    ";

    // Only include priced cards in price sorting
    if ($sort === "price_low" || $sort === "price_high") {
        $sql .= " AND market_price IS NOT NULL";
    }

    $sql .= " ORDER BY $orderBy LIMIT 20";

    $result = $mysqli->query($sql);
    $cards = $result->fetch_all(MYSQLI_ASSOC);

    $mysqli->close();

    return array(
        "success" => true,
        "message" => "Browse cards loaded",
        "cards" => $cards
    );
}

//glb9 card search: ask the DMZ, save the cards, send the same answer back
function doCardSearch($cardName)
{
   if (!is_string($cardName) || trim($cardName) === "")
       return array("success" => false, "message" => "Missing cardName", "code" => 2);

   //glb9 same timeout as cardSearch.php so a down DMZ can't freeze the consumer
   ini_set("amqp.read_timeout", "5");
   $client = new rabbitMQClient("githappensRabbitMQ.ini", "dmzServer");
   $response = $client->send_request(array("type" => "card_search", "cardName" => trim($cardName)));

   if (!is_array($response) || empty($response['success']) || !isset($response['data']) || !is_array($response['data']))
       return $response;

   //glb9 save every card so watch and collection can find
   try
   {
       $mysqli = dbConnect();
       $stmt = $mysqli->prepare(
           "INSERT INTO cards (id, name, clean_name, set_name, number, rarity, printing, image_url, market_price, market_price_as_of)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE market_price = VALUES(market_price), market_price_as_of = VALUES(market_price_as_of)"
       );

       foreach ($response['data'] as $card)
       {
           if (!isset($card['id'], $card['name'])) continue;

           $id = (int) $card['id'];
           $name = $card['name'];
           $cleanName = $card['clean_name'] ?? strtolower($name);
           $setName = $card['set_name'] ?? null;
           $number = $card['number'] ?? null;
           $rarity = $card['rarity'] ?? null;
           $printing = $card['printing'] ?? null;
           $imageUrl = $card['image_url'] ?? null;
           $marketPrice = $card['market_price'] ?? null;
           $priceDate = $card['market_price_as_of'] ?? null;

           $stmt->bind_param("isssssssds", $id, $name, $cleanName, $setName, $number,
               $rarity, $printing, $imageUrl, $marketPrice, $priceDate);
           $stmt->execute();
       }

       $stmt->close();
       $mysqli->close();
   }
   catch (Throwable $e)
   {
       echo "card save failed: " . $e->getMessage() . PHP_EOL;
   }

   return $response;
}

function requestProcessor($request)
{
   sendLog("INFO", "backend request receieved " . ($request['type'] ?? 'no type'));
   echo "received request" . PHP_EOL;
//glb9 removed password from view
//avoid errors from strings using array
   if (!is_array($request) || !isset($request['type']))
   {
       return array(
           "success" => false,
           "message" => "Missing message type",
           "code" => 1
       );
   }
//glb echo test for client response
   echo "processing type: " . $request['type'] . PHP_EOL;
   try

   {
   switch ($request['type'])
   {
       //glb9
       case "register":
           if (empty($request['username']) || empty($request['email']) || empty($request['password']))
           {
               return array(
                   "success" => false,
                   "message" => "Username, email and password are required",
                   "code" => 2
               );
           }
           $response = doRegister(
               $request['username'],
               $request['email'],
               $request['password']
           );
           echo "sending reply" . PHP_EOL;
           var_dump($response);
           return $response;
       case "login":
           //glb9
           if (empty($request['username']) || empty($request['password']))
               {
                   return array(
                      "success" => false,
                      "message" => "Username and password are required",
                      "code" => 2
                   );
               }
           $response = doLogin(
               $request['username'],
               $request['password']
           );
           echo "sending reply:" . PHP_EOL;
           var_dump($response);
           return $response;
        case "verify_2fa":
            //2FA frontend sends username
            if (empty($request['username']) || empty($request['twoFactorCode']))
           {
               return array(
                   "success" => false,
                   "message" => "Username and code are required",
                   "code" => 2
               );
           }
           $response = doVerifyTwoFactor(
               $request['username'],
               (string) $request['twoFactorCode']
           );
           echo "sending reply:" . PHP_EOL;
           var_dump($response);
           return $response;

       case "validate_session":
           //glb9
           if (empty($request['sessionId']))
           {
               return array(
                   "success" => false,
                   "message" => "sessionId is required",
                   "code" => 2
               );
           }
           return doValidate($request['sessionId']);
       //glb9
       case "logout":
           if (empty($request['sessionId']))
           {
               return array(
                   "success" => false,
                   "message" => "sessionId is required",
                   "code" => 2
               );
           }
           return doLogout($request['sessionId']);
       case "list_posts":
           return doListPosts($request['sessionId'] ?? "");
       case "get_post":
           return doGetPost($request['sessionId'] ?? "", $request['postId'] ?? 0);
       case "create_post":
           return doCreatePost(
               $request['sessionId'] ?? "",
               $request['title'] ?? "",
               $request['body'] ?? ""
           );

       case "create_reply":
           return doCreateReply(
               $request['sessionId'] ?? "",
               $request['postId'] ?? 0,
               $request['body'] ?? ""
           );

       //glb9 watchlist requests
       case "add_watch":
           return doAddWatch(
               $request['sessionId'] ?? "",
               $request['cardId'] ?? 0,
               $request['targetPrice'] ?? 0
           );

       case "get_watchlist":
           return doGetWatchlist($request['sessionId'] ?? "");

       case "remove_watch":
           return doRemoveWatch(
               $request['sessionId'] ?? "",
               $request['cardId'] ?? 0
           );

       case "add_to_collection":
           return doAddToCollection($request['sessionId'] ?? "", $request['cardId'] ?? 0);

       case "get_collection":
           return doGetCollection($request['sessionId'] ?? "");

       case "remove_from_collection":
           return doRemoveFromCollection($request['sessionId'] ?? "", $request['cardId'] ?? 0);
        case "browse_cards":
           return doBrowseCards($request['sort'] ?? "recent");
       case "card_search":
           return doCardSearch($request['cardName'] ?? "");

       //glb9
       default:
	sendLog("WARNING", "backend: uknown request type " . ($request['type'] ?? 'none')); //log bad request type
           return array(
               "success" =>false,
               "message" => "Unknown request type",
               "code" => 1
           );
   }
}
catch (Throwable $e)
{
   echo "ERROR: " . $e->getMessage() . PHP_EOL;
   return array(
       "success" => false,
       "message" => "Server error",
       "code" => 9
   );
}
//end edit
//glb9 this never gets called old logic
//    return array(
//        "returnCode" => '0',
//        "message" => "Server received request and processed"
//    );
}
$server = new rabbitMQServer(
   "githappensRabbitMQ.ini",
   "databaseServer"
);
echo "rabbitMQServer BEGIN" . PHP_EOL;
$server->process_requests('requestProcessor');
echo "rabbitMQServer END" . PHP_EOL;
exit();
?>
