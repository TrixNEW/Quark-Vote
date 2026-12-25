<?php

declare(strict_types=1);

namespace Trix\Vote;

enum VoteOperation : string{
	case CHECK = "check";
	case DEFER = "defer";
	case COMPLETE = "complete";
}
