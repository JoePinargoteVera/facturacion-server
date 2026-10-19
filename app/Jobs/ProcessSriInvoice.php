<?php

namespace App\Jobs;

use App\Domain\Billing\SriPipelineState;
use App\Models\Document;
use App\Models\SriProcess;
use App\Services\SriService;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ProcessSriInvoice implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 150;

    public int $uniqueFor = 300;

    /**
     * Create a new job instance.
     */
    public function __construct(public string $companyId, public string $documentId)
    {
        $queue = trim((string) config('services.sri.queue', 'default'));
        $this->onQueue($queue !== '' ? $queue : 'default');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->documentId;
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("sri:{$this->documentId}"))->expireAfter(180)->releaseAfter(10)];
    }

    public function backoff(): array
    {
        return [15, 60, 180, 300];
    }

    /**
     * Execute the job.
     */
    public function handle(SriService $sriService, TenantContext $tenantContext): void
    {
        $tenantContext->run($this->companyId, function () use ($sriService): void {
            $this->processForTenant($sriService);
        });
    }

    private function processForTenant(SriService $sriService): void
    {
        [$document, $process] = DB::transaction(function (): array {
            $document = Document::query()
                ->whereKey($this->documentId)
                ->where('company_id', $this->companyId)
                ->lockForUpdate()
                ->first();

            if (! $document) {
                throw new RuntimeException("No existe documento {$this->documentId} para proceso SRI.");
            }

            $process = SriProcess::query()->where('document_id', $document->id)->lockForUpdate()->first();
            if (! $process) {
                throw new RuntimeException("No existe outbox SRI para el documento {$this->documentId}.");
            }

            if ($process->state->isTerminal()) {
                return [$document, $process];
            }

            $process->forceFill([
                'state' => SriPipelineState::Processing,
                'attempts' => $process->attempts + 1,
                'started_at' => $process->started_at ?? now(),
                'next_attempt_at' => null,
                'last_error' => null,
            ])->save();

            return [$document, $process];
        });

        if ($process->state->isTerminal()) {
            return;
        }

        $sriService->process($document, $process);

        $process->refresh();
        if ($process->state === SriPipelineState::Pending && $this->job) {
            $this->release(max(1, (int) config('services.sri.authorization_retry_seconds', 15)));
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->run($this->companyId, function () use ($exception): void {
            SriProcess::query()
                ->where('document_id', $this->documentId)
                ->where('company_id', $this->companyId)
                ->whereNotIn('state', [SriPipelineState::Authorized->value, SriPipelineState::Rejected->value])
                ->update([
                    'state' => SriPipelineState::Failed->value,
                    'stage' => 'failed',
                    'last_error' => mb_substr($exception?->getMessage() ?? 'Fallo definitivo del worker SRI.', 0, 4000),
                    'finished_at' => now(),
                    'updated_at' => now(),
                ]);
        });
    }
}
