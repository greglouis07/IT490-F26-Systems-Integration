
<?php
//rahuliy7 shared decentralized logging file.
//sends log to RabbitMQ or saves locally if unreachable.

set_include_path(get_include_path() . PATH_SEPARATOR . __DIR__ . '/../shared');

require_once('path.inc');
require_once('get_host_info.inc');
require_once('rabbitMQLib.inc');

//log file on this machine, folder must exist and be writable.
define("LOG_FILE", '/var/log/githappens/app.log');


//writes one log line to LOG_FILE, and returns contract array.
//called by log lsitener when a log arrives from RabbitMQ and by sendLog below when RabbitMQ cannot be reached.
function executeLog($time, $level, $msg, $pid)
{
   $allowed = array("CRITICAL", "WARNING", "ERROR", "DEBUG", "INFO");

    //if level isnt on list then stop.
    if (!in_array($level, $allowed, true))
    {
        return array(
            "success" => false,
            "message" => "Incorrect Level",
            "code" => 2
        );
    }

    
    //take out line breaks so messages cant fake extra long lines
    $msg = str_replace(array("\r", "\n"), ' ', $msg);


    //one entry per line including time level process id and message.
    $line =  "[" . $time . "] [" . $level . "] [pid:" .$pid . "] " .$msg . PHP_EOL;

    if (file_put_contents(LOG_FILE, $line, FILE_APPEND) === false)
     {
	return array("success" => false, "message" => "Could not write log", "code" => 9);
     }
	  return array(
		"success" => true,
		"message" => "Logged",
		"code" => 0
      );
}
//send log function to forward logs to broker.
//if forwarding to broker fials send to THIS machines local log so it is not lost.

function sendLog($level, $msg)
{
	$request = array(
		"type" => "log", //gives receipient what kind of message.
		"time" => date('c'), //timestamp of log event.
		"level" => $level, //level of log ex. CRITICAL, WARNING etc.
		"msg" => gethostname() . ": " . $msg, //prefix hostname so central logn displays which node it came from.
		"pid" => getmypid() //process id helps trace process that threw log.
   );

	try
	{

		//Client created from logger.ini 
		$client = new rabbitMQClient(__DIR__ . "/logger.ini", "logger");

		$client -> publish($request);   
	}
	catch(Throwable $e)
	{
		//Broker unreachable, fail gracefully and save the log.
		// Write locally, tagged so we can 
	
		executeLog($request["time"], $request["level"],
			"[broker unreachable] " . $request["msg"], $request["pid"]);
	}
}	
