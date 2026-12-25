<?php

declare(strict_types=1);

namespace Trix\Vote\listener;

use quark\event\Listener;
use quark\event\player\PlayerJoinEvent;
use quark\event\player\PlayerQuitEvent;
use Trix\Vote\Main;

final readonly class VoteListener implements Listener{
	public function __construct(private Main $plugin, private bool $autoclaim){}

	public function onJoin(PlayerJoinEvent $event) : void{
		if($this->autoclaim && $event->getPlayer()->hasPermission("quarkvote.command.vote")){
			$this->plugin->check($event->getPlayer(), false);
		}
	}

	public function onQuit(PlayerQuitEvent $event) : void{
		$this->plugin->clearCooldown($event->getPlayer());
	}
}
