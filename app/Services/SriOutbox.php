<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Billing\SriPipelineState;
use App\Jobs\ProcessSriInvoice;
use App\Models\Document;
use App\Models\SriProcess;

final class SriOutbox
{
    /** Call while holding the document lock, inside a transaction. */
    public function enqueue(Document $document): void
    {
        $process = SriProcess::query()->firstOrNew(['document_id' => $document->id]);
        $dispatch = ! $process->exists || in_array($process->state, [
            SriPipelineState::Received, SriPipelineState::Pending, SriPipelineState::Failed, SriPipelineState::Rejected,
        ], true);
        if (! $process->exists) {
            $process->forceFill([
                'company_id' => $document->company_id, 'state' => SriPipelineState::Queued,
                'stage' => 'queued', 'attempts' => 0,
            ]);
        } elseif (in_array($process->state, [SriPipelineState::Failed, SriPipelineState::Rejected], true)) {
            $process->forceFill([
                'state' => SriPipelineState::Queued, 'stage' => 'queued',
                'reception_accepted_at' => $process->state === SriPipelineState::Rejected ? null : $process->reception_accepted_at,
                'next_attempt_at' => null, 'finished_at' => null, 'last_error' => null,
            ]);
        }
        $process->save();
        if ($dispatch) {
            ProcessSriInvoice::dispatch((string) $document->company_id, (string) $document->id)->afterCommit();
        }
    }
}
