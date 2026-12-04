<?php

declare(strict_types=1);

namespace App\Actions;

use App\Domain\Billing\DocumentStateException;
use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\DocumentStatus;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
use App\Models\Document;
use App\Services\InventoryCostingService;
use App\Services\ReceivableService;
use Illuminate\Support\Facades\DB;

final readonly class CancelInvoiceAction
{
    public function __construct(
        private DocumentStateMachine $stateMachine,
        private InventoryCostingService $costingService,
        private ReceivableService $receivableService,
        private FinalConsumerInvoicePolicy $finalConsumerPolicy,
    ) {}

    public function execute(Document $document, string $reason, ?string $actorId): Document
    {
        return DB::transaction(function () use ($document, $reason, $actorId): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();
            $previousStatus = $this->stateMachine->statusOf($locked);
            $this->finalConsumerPolicy->assertCancellable($locked);
            if ($locked->type !== 'invoice' || $locked->creditNotes()->where('status', '!=', 'cancelled')->exists()) {
                throw new DocumentStateException('La factura tiene notas de crédito vinculadas y no puede anularse por este flujo.');
            }

            if ($locked->receivables()->exists()) {
                $this->receivableService->cancelForDocument($locked);
            }

            if (
                $previousStatus === DocumentStatus::Rejected
                && $locked->inventory_applied_at !== null
                && $locked->inventory_reversed_at === null
            ) {
                $locked->load('items.product');
                foreach ($locked->items as $item) {
                    if (! $item->product || ! $item->product->tracksInventory()) {
                        continue;
                    }

                    $this->costingService->returnSaleItem($item, $item->quantity);
                }

                $locked->inventory_reversed_at = now();
                $locked->save();
            }

            $this->stateMachine->transition(
                $locked,
                DocumentStatus::Cancelled,
                trim($reason),
                $actorId,
            );

            return $locked->fresh(['company', 'partner', 'items.tax', 'items.product', 'sriLogs', 'receivables']);
        });
    }
}
