<?php

namespace App\Jobs;

use App\Models\Document;
use App\Services\SriService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

class ProcessSriInvoice implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public function __construct(
        public string $documentId
    )
    {
    }

    /**
     * Execute the job.
     */
    public function handle(SriService $sriService): void
    {
        $document = Document::query()->find($this->documentId);

        if (!$document) {
            throw new RuntimeException("No existe documento {$this->documentId} para proceso SRI.");
        }

        $sriService->process($document);
    }
}
