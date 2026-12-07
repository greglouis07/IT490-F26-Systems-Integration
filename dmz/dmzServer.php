#!/usr/bin/php
<?php
//glb9 dmz listener answers requests by [dmzServer]

set_include_path(get_include_path() . PATH_SEPARATOR . __DIR__ . '/../shared');

require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');
require_once(__DIR__ . '/pokemonData.php');
require_once(__DIR__ . '/mailService.php'); //sendEmail() for send_email
require_once(__DIR__ . '/../shared/logger.php'); //sendLog() for decentralized logging

function requestProcessor($request)
{
    echo "received request" . PHP_EOL;

    if (!is_array($request) || !isset($request['type']))
    {    
       	  sendLog("WARNING", "dmz: bad request, missing type");
	  return array(
            "success" => false,
            "message" => "Missing message type",
            "code" => 1
        );
    }

    echo "processing type: " . $request['type'] . PHP_EOL;
    sendLog("INFO", "dmz received " . $request['type']); //every request is noted in app.log
    //Confirm dmz route works
    switch ($request['type'])
    {
        case "ping":
            return array(
                "success" => true,
                "message" => "dmz listener is up"
            );

        case "get_card_prices":
            if (!isset($request['cardId']))
            {
		sendLog("WARNING", "get_card_prices is missing card Id"); //log if missing card id when calling get_card_prices
                return array(
                    "success" => false,
                    "message" => "Missing cardId",
                    "code" => 2
                );
            }
	$result = getCardPrices($request['cardId']);
	if (empty($result['success']))
	{
		sendLog("ERROR", "get_card_prices failed: ". ($result['message'] ?? "no message"));
	}
	return $result;
	
        case "card_search":
            if (!isset($request['cardName']) || trim($request['cardName']) === "")
            {
                return array(
                    "success" => false,
                    "message" => "Missing cardName",
                    "code" => 2
                );
            }
	    $result = cardSearch($request['cardName']);
	    if (empty($result['success'])) //log if api call failed
	    {
		sendLog("ERROR", "card_search failed ". ($result['message'] ?? "no message"));
	    }
	    return $result;
        case "get_set_cards":
	    if (!isset($request['setId'], $request['page']))
	    {
		return array(
		   "success" => false,
		   "message" => "Missing setId",
		   "code" => 2
		);
	    }
	    return browseCards($request['setId'], $request['page']);

        //send_email sends an email via mailService.php **DMZ ONLY NEVER FROM FRONTEND**
        //fields required: toEmail, subject, body. Code 2: bad field, Code 9: send failure
        case "send_email":
            if (!isset($request['toEmail'], $request['subject'], $request['body'])
            || !is_string($request['toEmail'])
            || !is_string($request['subject'])
            || !is_string($request['body'])
            || !filter_var($request['toEmail'], FILTER_VALIDATE_EMAIL)
            || trim($request['subject']) === ""
            || trim($request['body']) === "")


            {
                return array(
                    "success" => false,
                    "message" => "Missing or invalid toEmail, subject and or body",
                    "code" => 2
                );
            }

            //sendEmail() returns contract array (success or code 9)
            $result = sendEmail($request['toEmail'], $request['subject'], $request['body']);
	    if (empty($result['succes']))
	    {
		sendLog("ERROR", "send_email failed " . ($result['message'] ?? "no message")); //log if failed email send
	    }
	    return $result;
        default:
            return array(
                "success" => false,
                "message" => "Unknown request type",
                "code" => 1
            );
    }
}

$server = new rabbitMQServer(
    "githappensRabbitMQ.ini",
    "dmzServer"
);

echo "dmzServer BEGIN" . PHP_EOL;

$server->process_requests('requestProcessor');

echo "dmzServer END" . PHP_EOL;

exit();
?>
