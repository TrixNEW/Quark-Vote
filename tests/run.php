<?php

declare(strict_types=1);

namespace Trix\Vote\task;

use quark\plugin\PluginDescription;
use quark\utils\Config;
use Trix\Vote\Main;

require ($argv[1] ?? dirname(__DIR__, 2) . "/Quark") . "/vendor/autoload.php";
require __DIR__ . "/../src/Trix/Vote/task/VoteOperation.php";
require __DIR__ . "/../src/Trix/Vote/task/VoteResult.php";
require __DIR__ . "/../src/Trix/Vote/task/VoteTask.php";

function check(bool $ok, string $message) : void{
	if(!$ok){
		throw new \RuntimeException($message);
	}
}

// Replace only the HTTP exchange. Use Quark's actual task, config and manifest classes.
function curl_exec(\CurlHandle $curl) : string|false{
	global $requests, $responses;
	$requests[] = \curl_getinfo($curl, CURLINFO_EFFECTIVE_URL);
	return array_shift($responses) ?? false;
}

function curl_getinfo(\CurlHandle $curl, int $option) : int{
	global $status;
	return $status;
}

function run(VoteOperation $operation = VoteOperation::CHECK, int $timeout = 5, bool $cancelled = false) : string{
	global $path;
	$result = null;
	$task = new VoteTask($operation, $path, "Player One", "a&b", hrtime(true) + $timeout * 1_000_000_000,
		static function(VoteResult $value) use (&$result) : void{
			$result = $value->value;
		}
	);
	$task->cancelled = $cancelled;
	$task->onRun();
	$task->onCompletion();
	return $result;
}

$manifest = new PluginDescription(file_get_contents(__DIR__ . "/../plugin.toml"));
check($manifest->getMain() === Main::class && isset($manifest->getCommands()["vote"]), "Missing main or vote command");
$config = new Config(__DIR__ . "/../resources/config.toml");
check($config->get("commands") === ['give "{username}" diamond 1'], "Invalid default command");

$path = sys_get_temp_dir() . "/vote-" . bin2hex(random_bytes(12));
$requests = [];
$status = 200;
try{
	check(run(timeout: -1) === "busy" && $requests === [], "Expired task sent a request");
	check(run(cancelled: true) === "busy" && $requests === [], "Cancelled task sent a request");
	$responses = ["0", "2", "1x", false];
	foreach(["none", "claimed", "error", "error"] as $expected){
		check(run() === $expected, "Unexpected status for $expected");
	}
	check(count($requests) === 4 && str_contains($requests[0], "key=a%26b&username=Player%20One"), "Bad query");
	$status = 503;
	$responses = ["1"];
	check(run() === "error", "Accepted HTTP error");
	$status = 200;
	$responses = ["1", "0", "1", "1\n"];
	check(run() === "error" && !file_exists("$path.pending"), "Rejected claim locked the account");
	check(run() === "reward" && str_contains(end($requests), "action=post"), "Claim failed");
	$count = count($requests);
	check(run() === "review", "Concurrent payout");
	check(run(VoteOperation::DEFER) === "saved" && run() === "reward", "Failed to resume deferred payout");
	check(count($requests) === $count, "Deferred payout contacted provider again");
	check(run(VoteOperation::COMPLETE) === "saved" && !file_exists("$path.pending"), "Failed to finalize payout");
	$responses = ["1", false];
	check(run() === "review" && is_file("$path.pending"), "Ambiguous claim was lost");
	check(run() === "review" && count($requests) === $count + 2, "Ambiguous claim retried");
	echo "Vote checks passed\n";
}finally{
	foreach(["$path.pending", "$path.ready"] as $file){
		if(is_file($file)){
			unlink($file);
		}
	}
}
