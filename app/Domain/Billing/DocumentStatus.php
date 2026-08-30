<?php

declare(strict_types=1);

namespace App\Domain\Billing;

enum DocumentStatus: string
{
    case Draft = 'draft';
    case Issued = 'issued';
    case Authorized = 'authorized';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Issued, self::Cancelled],
            self::Issued => [self::Authorized, self::Rejected],
            self::Rejected => [self::Issued, self::Cancelled],
            self::Authorized, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }
}
