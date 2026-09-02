<?php

namespace App\Jobs;

use App\Mail\AuthorizedInvoiceMail;
use App\Models\Document;
use App\Models\InvoiceEmailDelivery;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class SendAuthorizedInvoiceEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 90;

    public function __construct(
        public string $companyId,
        public string $documentId,
        public string $deliveryId,
    ) {}

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping("invoice-email:{$this->deliveryId}"))->expireAfter(120)];
    }

    public function handle(AuthorizedInvoiceArtifacts $artifacts, TenantContext $tenantContext): void
    {
        $tenantContext->run($this->companyId, function () use ($artifacts): void {
            $delivery = InvoiceEmailDelivery::query()->whereKey($this->deliveryId)->first();
            $document = Document::query()->whereKey($this->documentId)->first();
            if (! $delivery || ! $document) {
                throw new RuntimeException('No se encontro la entrega o la factura que se debe enviar.');
            }

            if ($delivery->status === 'sent') {
                return;
            }

            $document->load(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);
            $delivery->forceFill([
                'attempts' => $delivery->attempts + 1,
                'status' => 'pending',
                'error' => null,
            ])->save();

            Mail::to($delivery->recipient)->send(new AuthorizedInvoiceMail(
                $document,
                $artifacts->ridePdf($document),
                $artifacts->authorizedXml($document),
            ));

            $delivery->forceFill([
                'status' => 'sent',
                'sent_at' => now(),
                'failed_at' => null,
                'error' => null,
            ])->save();
        });
    }

    public function failed(?Throwable $exception): void
    {
        app(TenantContext::class)->run($this->companyId, function () use ($exception): void {
            InvoiceEmailDelivery::query()->whereKey($this->deliveryId)->update([
                'status' => 'failed',
                'failed_at' => now(),
                'error' => mb_substr($exception?->getMessage() ?? 'No se pudo enviar el correo.', 0, 4000),
                'updated_at' => now(),
            ]);
        });
    }
}
