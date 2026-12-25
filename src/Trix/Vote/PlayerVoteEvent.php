<?php

declare(strict_types=1);

namespace Trix\Vote;

use quark\event\player\PlayerEvent;
use quark\player\Player;

/** Fired after the confirmed vote's reward commands succeed. */
final class PlayerVoteEvent extends PlayerEvent{
	public function __construct(Player $player){
		$this->player = $player;
	}
}
