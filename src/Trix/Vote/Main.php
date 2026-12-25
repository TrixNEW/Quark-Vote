<?php

declare(strict_types=1);

namespace Trix\Vote;

use quark\command\Command;
use quark\command\CommandSender;
use quark\console\ConsoleCommandSender;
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
	private ConsoleCommandSender $console;
	private string $key;
	private string $announcement;
	private string $voteUrl;
	private bool $autoclaim;
	/** @var list<string> */
	private array $commands;
	/** @var array<string, bool> Lowercase username to manual feedback requested */
	private array $active = [];
	/** @var array<string, float> */
	private array $cooldowns = [];

	protected function onEnable() : void{
		$config = $this->getConfig();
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
		foreach($commands as $command){
			if(!is_string($command) || trim($command) === "" || $command !== trim($command) || $command[0] === "/" || strpbrk($command, "\r\n\0") !== false){
				$this->getLogger()->error("Expected a non-empty console command without a leading slash or surrounding whitespace.");
				throw new DisablePluginException();
			}
		}
		$this->key = trim($key);
		$this->commands = $commands;
		$this->voteUrl = $url;
		$this->announcement = $announcement;
		$this->autoclaim = $autoclaim;
		$server = $this->getServer();
		$this->console = new ConsoleCommandSender($server, $server->getLanguage());
		$this->pool = new AsyncPool(2, 128, $server->getLoader(), $server->getLogger(), $server->getTickSleeper());
		$server->getPluginManager()->registerEvents($this, $this);
	}

	protected function onDisable() : void{
		$this->pool?->shutdown();
		$this->pool = null;
		$this->active = $this->cooldowns = [];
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
		$name = $player->getName();
		$id = strtolower($name);
		$uuid = $player->getUniqueId()->getBytes();
		$now = microtime(true);
		if(isset($this->active[$id])){
			if($manual){
				$this->active[$id] = true;
				$player->sendMessage("Your vote is being processed.");
			}
			return;
		}
		if(count($this->active) >= 16 || ($this->cooldowns[$uuid] ?? 0) > $now){
			if($manual){
				$player->sendMessage("Please try /vote again in a few seconds.");
			}
			return;
		}
		foreach($this->commands as $command){
			$label = explode(" ", $command, 2)[0];
			if($this->getServer()->getCommandMap()->getCommand($label) === null){
				$this->getLogger()->error("Unknown vote reward command '$label'. Check config.toml.");
				$player->sendMessage("Vote rewards are unavailable. Please contact staff.");
				return;
			}
		}
		$this->active[$id] = $manual;
		$this->cooldowns[$uuid] = $now + 5;
		$path = $this->getDataFolder() . bin2hex($uuid);
		try{
			$this->pool->submitTask(new VoteTask(VoteTask::CHECK, $path, $name, $this->key, $now + 5,
				fn(string $result) => $this->checked($name, $uuid, $path, $result)
			));
		}catch(Throwable $e){
			unset($this->active[$id], $this->cooldowns[$uuid]);
			throw $e;
		}
	}

	private function checked(string $name, string $uuid, string $path, string $result) : void{
		$id = strtolower($name);
		$player = $this->isEnabled() ? $this->getServer()->getPlayerByRawUUID($uuid) : null;
		if($player !== null && (!$player->isConnected() || $player->getName() !== $name || !$player->spawned)){
			$player = null;
		}
		if($result === "reward"){
			$this->reward($player, $name, $id, $path);
			return;
		}
		$manual = $this->active[$id];
		unset($this->active[$id]);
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

	private function reward(?Player $player, string $name, string $id, string $path) : void{
		try{
			if($player !== null){
				foreach($this->commands as $command){
					if(!$player->isConnected() || !$this->isEnabled() || !$this->getServer()->dispatchCommand(
						$this->console, str_replace("{username}", $name, $command)
					)){
						$this->review($name, $path);
						unset($this->active[$id]);
						return;
					}
				}
			}
			$operation = $player === null ? VoteTask::DEFER : VoteTask::COMPLETE;
			$this->pool->submitTask(new VoteTask($operation, $path, $name, "", 0,
				function(string $result) use ($id, $name, $path) : void{
					unset($this->active[$id]);
					if($result !== "saved"){
						$this->review($name, $path);
					}
				}
			));
		}catch(Throwable){
			unset($this->active[$id]);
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
