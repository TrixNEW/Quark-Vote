<?php

declare(strict_types=1);

namespace Trix\Vote\reward;

use quark\command\Command;
use quark\command\defaults\GiveCommand;
use quark\command\SimpleCommandMap;
use quark\console\ConsoleCommandSender;
use quark\lang\KnownTranslationKeys;
use quark\lang\Translatable;
use quark\utils\TextFormat;

final class RewardConsole extends ConsoleCommandSender{
	private ?Translatable $receipt = null;

	public function resolve(string $label) : ?Command{
		$command = $this->getServer()->getCommandMap()->getCommand($label);
		return $command !== null && SimpleCommandMap::isOwnerEnabled($command) && $command->testPermissionSilent($this) ? $command : null;
	}

	public function sendMessage(Translatable|string $message) : void{
		if($message instanceof Translatable){
			$this->receipt = $message;
		}
		parent::sendMessage($message);
	}

	/** Quark returns true even when give rejects the arguments or inventory is full. */
	public function dispatch(string $label, string $line, string $name) : RewardResult{
		$command = $this->resolve($label);
		$this->receipt = null;
		try{
			if($command === null || !$this->getServer()->dispatchCommand($this, $line)){
				return RewardResult::REVIEW;
			}
			if(!$command instanceof GiveCommand){
				return RewardResult::SENT;
			}
			if($this->receipt?->getText() === KnownTranslationKeys::COMMANDS_GIVE_SUCCESS && $this->receipt->getParameter(2) === $name){
				return RewardResult::SENT;
			}
			if($this->receipt?->getText() === TextFormat::RED . "%" . KnownTranslationKeys::QUARK_COMMAND_GIVE_NOSPACE &&
				$this->receipt->getParameter("player") === $name){
				return RewardResult::FULL;
			}
			return RewardResult::REVIEW;
		}finally{
			$this->receipt = null;
		}
	}
}
