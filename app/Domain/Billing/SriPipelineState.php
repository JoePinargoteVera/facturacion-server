<?php

namespace App\Domain\Billing;

enum SriPipelineState: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Received = 'received';
    case Pending = 'pending';
    case Authorized = 'authorized';
    case Rejected = 'rejected';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Authorized, self::Rejected], true);
    }
}
