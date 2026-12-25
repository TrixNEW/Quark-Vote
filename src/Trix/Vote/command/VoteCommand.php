<?php

declare(strict_types=1);

namespace Trix\Vote\command;

use quark\command\Command;
use quark\command\CommandExecutor;
use quark\command\CommandSender;
use quark\player\Player;
use Trix\Vote\Main;

final readonly class VoteCommand implements CommandExecutor{
	public function __construct(private Main $plugin, private string $voteUrl){}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
		if(!$sender instanceof Player){
			$sender->sendMessage("Only players can claim votes.");
		}elseif($args !== []){
			return false;
		}else{
			if($this->voteUrl !== ""){
				$sender->sendMessage($this->voteUrl);
			}
			$this->plugin->check($sender, true);
		}
		return true;
	}
}
