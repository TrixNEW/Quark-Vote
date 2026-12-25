<?php

declare(strict_types=1);

namespace Trix\Vote\task;

enum VoteResult : string{
	case BUSY = "busy";
	case REVIEW = "review";
	case REWARD = "reward";
	case ERROR = "error";
	case NONE = "none";
	case CLAIMED = "claimed";
	case SAVED = "saved";
}
