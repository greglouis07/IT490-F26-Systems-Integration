#!/usr/bin/php
<?php

//Listener file for decentralized logging on every machine.
//Every log sent by any machine arrives here.

require_once(__DIR__ . '/logger.php');   //requires logger.php, brings in RabbitMQ library , executeLog functions and LOG_FILE.

function processLogRequest($request)
// called once for every message that comes through, takes in $request which is the array that the sendLog function built.
{

	echo "received request" . PHP_EOL;

	//stop if array doesnt contain request and or type

	if(!is_array($request) || !isset($request['type']))
	{
		return array("success" => false, "message" => "bad request", "code" => 2);
	}
	switch($request['type'])
	{
		case "log":
		//all fields are required
		if(!isset($request['time'], $request['level'], $request['msg'], $request['pid']))
		{
			return array("success"=> false, "message" => "Missing field", "code" =>2);
		}


		return executeLog($request['time'], $request['level'], $request['msg'], $request['pid']);

		default :
			return array("success" => false, "message"=> "Unknown request type", "code" => 2);
	}
}


//Connecting using the logger.ini file, this machines own log queue.

$server = new rabbitMQServer(__DIR__ . "/logger.ini", "logger");

echo "logListener START" . PHP_EOL;
$server->process_requests('processLogRequest'); 

//continous loop calls processRequest for each message.

echo "logListener END" .  PHP_EOL	;
exit();
?>
