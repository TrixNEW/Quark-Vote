<?php

declare(strict_types=1);

namespace Trix\Vote\task;

enum VoteOperation : string{
	case CHECK = "check";
	case DEFER = "defer";
	case COMPLETE = "complete";
}
