<?php

declare(strict_types=1);

namespace Trix\Vote;

use quark\command\Command;
use quark\command\CommandSender;
use quark\command\utils\CommandStringHelper;
use quark\event\Listener;
use quark\event\player\PlayerJoinEvent;
use quark\event\player\PlayerQuitEvent;
use quark\player\Player;
use quark\plugin\DisablePluginException;
use quark\plugin\PluginBase;
use quark\scheduler\AsyncPool;
use Throwable;

final class Main extends PluginBase implements Listener{
	private ?AsyncPool $pool = null;
	private RewardConsole $console;
	private string $key;
	private string $announcement;
	private string $voteUrl;
	private bool $autoclaim;
	/** @var list<array{string, string}> */
	private array $commands = [];
	/** @var array<string, array{name: string, manual: bool, task?: VoteTask}> */
	private array $active = [];
	/** @var array<string, int> */
	private array $cooldowns = [];

	protected function onEnable() : void{
		try{
			$config = $this->getConfig();
		}catch(Throwable){
			$this->getLogger()->error("Could not load the voting configuration. Check config.toml.");
			throw new DisablePluginException();
		}
		$key = $config->get("key");
		$commands = $config->get("commands");
		$url = $config->get("vote_url", "");
		$announcement = $config->get("vote_announcement", "");
		$autoclaim = $config->get("autoclaim", true);
		if(!is_string($key) || trim($key) === "" || !is_array($commands) || !array_is_list($commands) || $commands === [] ||
			!is_string($url) || !is_string($announcement) || !is_bool($autoclaim)){
			$this->getLogger()->error("Configure the voting key and reward settings in " . $config->getPath());
			throw new DisablePluginException();
		}
		$this->commands = [];
		foreach($commands as $command){
			if(!is_string($command) || trim($command) === "" || $command !== trim($command) || $command[0] === "/" || strpbrk($command, "\r\n\0") !== false){
				$this->getLogger()->error("Expected a non-empty console command without a leading slash or surrounding whitespace.");
				throw new DisablePluginException();
			}
			$label = CommandStringHelper::parseQuoteAware($command)[0] ?? "";
			if($label === "" || str_contains($label, "{username}")){
				$this->getLogger()->error("Expected a fixed reward command name.");
				throw new DisablePluginException();
			}
			$this->commands[] = [$label, $command];
		}
		$this->key = trim($key);
		$this->voteUrl = $url;
		$this->announcement = $announcement;
		$this->autoclaim = $autoclaim;
		$server = $this->getServer();
		$this->console = new RewardConsole($server, $server->getLanguage());
		$this->pool = new AsyncPool(2, 128, $server->getLoader(), $server->getLogger(), $server->getTickSleeper());
		$server->getPluginManager()->registerEvents($this, $this);
	}

	protected function onDisable() : void{
		foreach($this->active as $claim){
			if(isset($claim["task"])){
				$claim["task"]->cancelled = true;
			}
		}
		try{
			$this->pool?->shutdown();
		}finally{
			$this->pool = null;
			unset($this->console, $this->key);
			$this->active = $this->cooldowns = [];
		}
	}

	public function onJoin(PlayerJoinEvent $event) : void{
		if($this->autoclaim && $event->getPlayer()->hasPermission("quarkvote.command.vote")){
			$this->check($event->getPlayer(), false);
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		unset($this->cooldowns[$event->getPlayer()->getUniqueId()->getBytes()]);
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		if(!$sender instanceof Player){
			$sender->sendMessage("Only players can claim votes.");
		}elseif($args !== []){
			return false;
		}else{
			if($this->voteUrl !== ""){
				$sender->sendMessage($this->voteUrl);
			}
			$this->check($sender, true);
		}
		return true;
	}

	private function check(Player $player, bool $manual) : void{
		if(!$player->isAuthenticated()){
			if($manual){
				$player->sendMessage("Sign in to Xbox to claim vote rewards.");
			}
			return;
		}
		$name = $player->getName();
		$id = strtolower($name);
		$uuid = $player->getUniqueId()->getBytes();
		$now = hrtime(true);
		if(isset($this->active[$uuid])){
			if($manual){
				$this->active[$uuid]["manual"] = true;
				$player->sendMessage("Your vote is being processed.");
			}
			return;
		}
		if(count($this->active) >= 16 || ($this->cooldowns[$uuid] ?? 0) > $now ||
			array_any($this->active, static fn(array $claim) : bool => $claim["name"] === $id)){
			if($manual){
				$player->sendMessage("Please try /vote again in a few seconds.");
			}
			return;
		}
		$this->cooldowns[$uuid] = $now + 5_000_000_000;
		foreach($this->commands as [$label]){
			if($this->console->resolve($label) === null){
				$this->getLogger()->error("Unavailable vote reward command '$label'. Check config.toml.");
				$player->sendMessage("Vote rewards are unavailable. Please contact staff.");
				return;
			}
		}
		$path = $this->getDataFolder() . bin2hex($uuid);
		try{
			$task = new VoteTask(VoteTask::CHECK, $path, $name, $this->key, $this->cooldowns[$uuid],
				fn(string $result) => $this->checked($name, $uuid, $path, $result)
			);
			$this->active[$uuid] = ["name" => $id, "manual" => $manual, "task" => $task];
			$this->pool->submitTask($task);
		}catch(Throwable){
			unset($this->active[$uuid]);
			$this->getLogger()->error("Could not start a vote check for $name.");
			$player->sendMessage("Voting is temporarily unavailable.");
		}
	}

	private function checked(string $name, string $uuid, string $path, string $result) : void{
		unset($this->active[$uuid]["task"]);
		$player = $this->isEnabled() ? $this->getServer()->getPlayerByRawUUID($uuid) : null;
		if($player !== null && (!$player->isConnected() || !$player->isAuthenticated() || $player->getName() !== $name ||
			!$player->spawned || !$player->hasPermission("quarkvote.command.vote"))){
			$player = null;
		}
		if($result === "reward"){
			$this->reward($player, $name, $uuid, $path);
			return;
		}
		$manual = $this->active[$uuid]["manual"];
		unset($this->active[$uuid]);
		if($result === "review"){
			$this->review($name, $path);
		}
		if($manual){
			$player?->sendMessage(match($result){
				"none" => "No vote found in the last 24 hours.",
				"claimed" => "Your vote was already claimed.",
				"review" => "Please contact staff to check your vote.",
				default => "Voting is temporarily unavailable. Try again shortly."
			});
		}
	}

	private function reward(?Player $player, string $name, string $uuid, string $path) : void{
		try{
			if($player !== null){
				foreach($this->commands as $index => [$label, $command]){
					$result = $this->isEnabled() && $player->isConnected()
						? $this->console->dispatch($label, str_replace("{username}", $name, $command), $name)
						: "review";
					if($result === "full" && $index === 0){
						$player->sendMessage("Make room in your inventory, then use /vote to collect your reward.");
						$player = null;
						break;
					}
					if($result !== "sent"){
						$this->review($name, $path);
						unset($this->active[$uuid]);
						$player->sendMessage("Please contact staff to check your vote reward.");
						return;
					}
				}
			}
			$operation = $player === null ? VoteTask::DEFER : VoteTask::COMPLETE;
			$this->pool->submitTask(new VoteTask($operation, $path, $name, "", 0,
				function(string $result) use ($uuid, $name, $path) : void{
					unset($this->active[$uuid]);
					if($result !== "saved"){
						$this->review($name, $path);
					}
				}
			));
		}catch(Throwable){
			unset($this->active[$uuid]);
			$this->review($name, $path);
			return;
		}
		if($player !== null && $this->announcement !== ""){
			$this->getServer()->broadcastMessage(str_replace("{username}", $name, $this->announcement));
		}
	}

	private function review(string $name, string $path) : void{
		$this->getLogger()->error("Check the vote and reward history for $name before resolving $path.pending");
	}
}
