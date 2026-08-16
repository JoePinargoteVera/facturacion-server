<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Product;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class IssueInvoiceAction
{
    public function __construct(
        private InvoiceService $invoiceService,
        private SriService $sriService
    ) {
    }

    public function execute(Document $doc): Document
    {
        $document = DB::transaction(function () use ($doc) {
            /** @var Document|null $document */
            $document = Document::query()
                ->whereKey($doc->getKey())
                ->lockForUpdate()
                ->first();

            if (!$document) {
                throw new RuntimeException('No existe el documento a emitir.');
            }

            $document->load(['company', 'partner', 'items.tax', 'items.product']);

            if ($document->type !== 'invoice') {
                throw new RuntimeException('Solo se pueden emitir documentos de tipo invoice.');
            }

            if ($document->items->isEmpty()) {
                throw new RuntimeException('No se puede emitir una factura sin items.');
            }

            if ($document->status === 'cancelled') {
                throw new RuntimeException('No se puede emitir una factura anulada.');
            }

            if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
                return $document;
            }

            $this->invoiceService->calculateTotals($document);

            $requiresNumbering = $document->status === 'draft'
                || str_starts_with((string) $document->number, 'DRAFT-')
                || empty($document->access_key)
                || empty($document->establishment)
                || empty($document->emission_point);

            if ($requiresNumbering) {
                $numberData = $this->invoiceService->reserveInvoiceNumberData((string) $document->company_id);

                $document->number = $numberData['sequential'];
                $document->establishment = $numberData['establishment'];
                $document->emission_point = $numberData['emission_point'];
                $document->access_key = $this->invoiceService->generateAccessKey(
                    $document,
                    $numberData['establishment'],
                    $numberData['emission_point'],
                    $numberData['sequential']
                );
            }

            $this->applyInventoryMovements($document);

            $document->status = 'issued';
            $document->sri_status = 'processing';
            $document->save();

            return $document->fresh(['company', 'partner', 'items.tax', 'items.product']);
        });

        if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
            return $document;
        }

        $this->sriService->process($document);

        return $document->fresh(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);
    }

    private function applyInventoryMovements(Document $document): void
    {
        foreach ($document->items as $item) {
            $product = $item->product;
            if (!$product || $product->type !== 'product') {
                continue;
            }

            $quantity = (int) round((float) $item->quantity);
            if ($quantity <= 0) {
                continue;
            }

            $inventory = Inventory::query()
                ->where('product_id', $product->id)
                ->whereNull('warehouse_id')
                ->lockForUpdate()
                ->first();

            if (!$inventory) {
                $inventory = Inventory::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $product->id,
                    'warehouse_id' => null,
                    'stock' => 0,
                    'reserved_stock' => 0,
                    'min_stock' => null,
                ]);
            }

            $nextStock = $inventory->stock - $quantity;
            if ($nextStock < 0) {
                throw new RuntimeException("No hay stock suficiente para {$product->name}.");
            }

            $inventory->fill([
                'stock' => $nextStock,
                'reserved_stock' => $inventory->reserved_stock,
            ]);
            $inventory->save();

            InventoryMovement::query()->create([
                'id' => (string) Str::uuid(),
                'product_id' => $product->id,
                'warehouse_id' => null,
                'type' => 'out',
                'quantity' => $quantity,
                'batch' => null,
                'reason' => 'Venta por factura',
                'reference_id' => $document->id,
                'reference_type' => Document::class,
                'movement_date' => now(),
            ]);
        }
    }
}
