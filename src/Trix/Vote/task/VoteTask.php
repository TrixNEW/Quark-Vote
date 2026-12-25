<?php

declare(strict_types=1);

namespace Trix\Vote\task;

use Closure;
use CurlHandle;
use quark\scheduler\AsyncTask;
use Throwable;

final class VoteTask extends AsyncTask{
	private string $operation;
	private static ?CurlHandle $connection = null;
	public bool $cancelled = false;

	/** @param Closure(VoteResult): void $done */
	public function __construct(
		VoteOperation $operation,
		private string $path,
		private string $name,
		#[\SensitiveParameter] private string $key,
		private int $deadline,
		Closure $done
	){
		$this->operation = $operation->value;
		$this->storeLocal("done", $done);
	}

	public function onRun() : void{
		try{
			$result = match(VoteOperation::from($this->operation)){
				VoteOperation::CHECK => $this->claim(),
				VoteOperation::DEFER => rename($this->path . ".pending", $this->path . ".ready") ? VoteResult::SAVED : VoteResult::REVIEW,
				VoteOperation::COMPLETE => unlink($this->path . ".pending") ? VoteResult::SAVED : VoteResult::REVIEW
			};
		}catch(Throwable){
			$result = VoteResult::REVIEW;
		}
		$this->setResult($result->value);
	}

	public function onCompletion() : void{
		($this->fetchLocal("done"))(VoteResult::from($this->getResult()));
	}

	private function claim() : VoteResult{
		if($this->cancelled || hrtime(true) >= $this->deadline){
			return VoteResult::BUSY;
		}
		clearstatcache();
		$pending = $this->path . ".pending";
		$ready = $this->path . ".ready";
		if(file_exists($pending)){
			return VoteResult::REVIEW;
		}
		if(file_exists($ready)){
			return rename($ready, $pending) ? VoteResult::REWARD : VoteResult::REVIEW;
		}

		$query = http_build_query([
			"object" => "votes",
			"element" => "claim",
			"key" => $this->key,
			"username" => $this->name
		], "", "&", PHP_QUERY_RFC3986);
		$curl = self::$connection ?? curl_init();
		if($curl === false){
			return VoteResult::ERROR;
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
			return VoteResult::ERROR;
		}
		$endpoint = "https://minecraftpocket-servers.com/api/?";
		$status = self::request($curl, $endpoint . $query);
		if($this->cancelled){
			return VoteResult::BUSY;
		}
		if($status !== "1"){
			return match($status){
				"0" => VoteResult::NONE,
				"2" => VoteResult::CLAIMED,
				default => VoteResult::ERROR
			};
		}

		// Never replay a POST or a payout with an unknown outcome.
		$file = fopen($pending, "xb");
		if($file === false){
			return VoteResult::REVIEW;
		}
		try{
			if(fwrite($file, $this->name) !== strlen($this->name) || !fsync($file)){
				return VoteResult::REVIEW;
			}
		}finally{
			fclose($file);
		}
		if(!curl_setopt($curl, CURLOPT_POSTFIELDS, "")){
			return VoteResult::REVIEW;
		}
		$result = self::request($curl, $endpoint . "action=post&" . $query);
		if($result === "0"){
			return unlink($pending) ? VoteResult::ERROR : VoteResult::REVIEW;
		}
		return $result === "1" ? VoteResult::REWARD : VoteResult::REVIEW;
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
