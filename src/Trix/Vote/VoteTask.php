<?php

declare(strict_types=1);

namespace Trix\Vote;

use Closure;
use CurlHandle;
use quark\scheduler\AsyncTask;
use Throwable;

final class VoteTask extends AsyncTask{
	public const string CHECK = "check";
	public const string DEFER = "defer";
	public const string COMPLETE = "complete";

	private static ?CurlHandle $connection = null;
	public bool $cancelled = false;

	/** @param Closure(string): void $done */
	public function __construct(
		private string $operation,
		private string $path,
		private string $name,
		#[\SensitiveParameter] private string $key,
		private int $deadline,
		Closure $done
	){
		$this->storeLocal("done", $done);
	}

	public function onRun() : void{
		try{
			$result = match($this->operation){
				self::CHECK => $this->claim(),
				self::DEFER => rename($this->path . ".pending", $this->path . ".ready") ? "saved" : "review",
				self::COMPLETE => unlink($this->path . ".pending") ? "saved" : "review"
			};
		}catch(Throwable){
			$result = "review";
		}
		$this->setResult($result);
	}

	public function onCompletion() : void{
		($this->fetchLocal("done"))($this->getResult());
	}

	private function claim() : string{
		if($this->cancelled || hrtime(true) >= $this->deadline){
			return "busy";
		}
		clearstatcache();
		$pending = $this->path . ".pending";
		$ready = $this->path . ".ready";
		if(file_exists($pending)){
			return "review";
		}
		if(file_exists($ready)){
			return rename($ready, $pending) ? "reward" : "review";
		}

		$query = http_build_query([
			"object" => "votes",
			"element" => "claim",
			"key" => $this->key,
			"username" => $this->name
		], "", "&", PHP_QUERY_RFC3986);
		$curl = self::$connection ?? curl_init();
		if($curl === false){
			return "error";
		}
		self::$connection = $curl;
		curl_reset($curl);
		if(!curl_setopt_array($curl, [
			CURLOPT_CONNECTTIMEOUT_MS => 1500,
			CURLOPT_TIMEOUT_MS => 3000,
			CURLOPT_MAXFILESIZE => 32,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2
		])){
			return "error";
		}
		$endpoint = "https://minecraftpocket-servers.com/api/?";
		$status = self::request($curl, $endpoint . $query);
		if($this->cancelled){
			return "busy";
		}
		if($status !== "1"){
			return match($status){
				"0" => "none",
				"2" => "claimed",
				default => "error"
			};
		}

		// Never replay a POST or a payout with an unknown outcome.
		$file = fopen($pending, "xb");
		if($file === false){
			return "review";
		}
		try{
			if(fwrite($file, $this->name) !== strlen($this->name) || !fsync($file)){
				return "review";
			}
		}finally{
			fclose($file);
		}
		if(!curl_setopt($curl, CURLOPT_POSTFIELDS, "")){
			return "review";
		}
		$result = self::request($curl, $endpoint . "action=post&" . $query);
		if($result === "0"){
			return unlink($pending) ? "error" : "review";
		}
		return $result === "1" ? "reward" : "review";
	}

	private static function request(CurlHandle $curl, #[\SensitiveParameter] string $url) : ?string{
		if(!curl_setopt($curl, CURLOPT_URL, $url)){
			return null;
		}
		$body = curl_exec($curl);
		return is_string($body) && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200
			? trim($body, " \r\n\t") : null;
	}
}
