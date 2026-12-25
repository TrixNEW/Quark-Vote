<?php

declare(strict_types=1);

namespace Trix\Vote\reward;

enum RewardResult{
	case SENT;
	case FULL;
	case REVIEW;
}
