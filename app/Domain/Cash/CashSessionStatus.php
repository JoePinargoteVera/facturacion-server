<?php

declare(strict_types=1);

namespace App\Domain\Cash;

enum CashSessionStatus: string
{
    case Open = 'open';
    case Closing = 'closing';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Open => in_array($next, [self::Closing, self::Cancelled], true),
            self::Closing => $next === self::Closed,
            self::Closed, self::Cancelled => false,
        };
    }
}
