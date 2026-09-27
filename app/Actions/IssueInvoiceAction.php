<?php

namespace App\Actions;

use App\Domain\Billing\CreditSalesPolicy;
use App\Domain\Billing\DocumentStateException;
use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\DocumentStatus;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
use App\Domain\Billing\SriPipelineState;
use App\Jobs\ProcessSriInvoice;
use App\Models\Document;
use App\Models\SriProcess;
use App\Services\InventoryCostingService;
use App\Services\InvoiceService;
use App\Services\InvoiceSnapshotService;
use App\Services\ReceivableService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IssueInvoiceAction
{
    public function __construct(
        private InvoiceService $invoiceService,
        private DocumentStateMachine $stateMachine,
        private InvoiceSnapshotService $snapshotService,
        private InventoryCostingService $costingService,
        private ReceivableService $receivableService,
        private FinalConsumerInvoicePolicy $finalConsumerPolicy,
        private CreditSalesPolicy $creditSalesPolicy,
    ) {}

    public function execute(Document $doc): Document
    {
        $document = DB::transaction(function () use ($doc) {
            /** @var Document|null $document */
            $document = Document::query()
                ->whereKey($doc->getKey())
                ->lockForUpdate()
                ->first();

            if (! $document) {
                throw new RuntimeException('No existe el documento a emitir.');
            }

            $document->load(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);

            if ($document->type !== 'invoice') {
                throw new RuntimeException('Solo se pueden emitir documentos de tipo invoice.');
            }

            if ($document->items->isEmpty()) {
                throw new RuntimeException('No se puede emitir una factura sin items.');
            }

            if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
                return $document;
            }

            $status = $this->stateMachine->statusOf($document);

            if (! in_array($status, [DocumentStatus::Draft, DocumentStatus::Issued, DocumentStatus::Rejected], true)) {
                throw new DocumentStateException("No se puede emitir una factura en estado {$status->value}.");
            }

            if ($status === DocumentStatus::Draft) {
                $this->invoiceService->calculateTotals($document);
                $document->refresh()->load(['company', 'partner', 'items.tax', 'items.product']);
            }

            $this->finalConsumerPolicy->assertIssuable($document);
            $this->creditSalesPolicy->assertIssuable($document);

            $requiresNumbering = $status === DocumentStatus::Draft
                || str_starts_with((string) $document->number, 'DRAFT-')
                || empty($document->access_key)
                || empty($document->establishment)
                || empty($document->emission_point);

            if ($requiresNumbering) {
                $numberData = $this->invoiceService->reserveInvoiceNumberData((string) $document->company_id);

                $document->number = implode('-', [
                    $numberData['establishment'],
                    $numberData['emission_point'],
                    $numberData['sequential'],
                ]);
                $document->establishment = $numberData['establishment'];
                $document->emission_point = $numberData['emission_point'];
                $document->access_key = $this->invoiceService->generateAccessKey(
                    $document,
                    $numberData['establishment'],
                    $numberData['emission_point'],
                    $numberData['sequential']
                );
            }

            if ($status === DocumentStatus::Draft && $document->inventory_applied_at === null) {
                $this->applyInventoryMovements($document);
                $document->inventory_applied_at = now();
            }

            $document->sri_status = 'processing';

            if (! $this->creditSalesPolicy->isCredit($document)) {
                $document->paid_amount = $document->total;
                $document->balance = '0.00';
                $document->payment_status = 'paid';
            }

            if ($document->issued_snapshot === null) {
                $document->issued_snapshot = $this->snapshotService->capture($document);
            }

            if ($status === DocumentStatus::Draft || $status === DocumentStatus::Rejected) {
                $this->stateMachine->transition(
                    $document,
                    DocumentStatus::Issued,
                    $status === DocumentStatus::Rejected ? 'Reintento de envio al SRI.' : 'Emision de factura.',
                    auth()->id(),
                );
            } else {
                $document->save();
            }

            $this->receivableService->createForInvoice($document);

            $process = SriProcess::query()->firstOrNew([
                'document_id' => $document->id,
            ]);
            $shouldDispatch = ! $process->exists
                || in_array($process->state, [
                    SriPipelineState::Received,
                    SriPipelineState::Pending,
                    SriPipelineState::Failed,
                    SriPipelineState::Rejected,
                ], true);

            if (! $process->exists) {
                $process->forceFill([
                    'company_id' => $document->company_id,
                    'state' => SriPipelineState::Queued,
                    'stage' => 'queued',
                    'attempts' => 0,
                ]);
            } elseif (in_array($process->state, [SriPipelineState::Failed, SriPipelineState::Rejected], true)) {
                $process->forceFill([
                    'state' => SriPipelineState::Queued,
                    'stage' => 'queued',
                    'reception_accepted_at' => null,
                    'next_attempt_at' => null,
                    'finished_at' => null,
                    'last_error' => null,
                ]);
            }

            $process->save();
            if ($shouldDispatch) {
                ProcessSriInvoice::dispatch(
                    (string) $document->company_id,
                    (string) $document->id,
                )->afterCommit();
            }

            return $document->fresh(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product', 'receivables']);
        });

        if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
            return $document;
        }

        return $document->fresh(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product', 'sriLogs', 'sriProcess', 'receivables']);
    }

    private function applyInventoryMovements(Document $document): void
    {
        foreach ($document->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->tracksInventory()) {
                continue;
            }

            $cost = $this->costingService->issue($product, $item->quantity, $document->warehouse_id, [
                'reason' => 'Venta por factura',
                'reference_id' => $document->id,
                'document_item_id' => $item->id,
                'reference_type' => Document::class,
                'movement_date' => now(),
            ]);

            $item->forceFill([
                'unit_cost_snapshot' => $cost['unit_cost'],
                'cost_total_snapshot' => $cost['cost_total'],
                'cost_snapshot_source' => 'weighted_average',
                'cost_snapshot_estimated' => $cost['estimated'],
                'cost_snapshot_at' => now(),
            ])->save();
        }
    }
}
