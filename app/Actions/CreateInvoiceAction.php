<?php

namespace App\Actions;

use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Tax;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CreateInvoiceAction
{
    public function execute(array $data): Document
    {
        return DB::transaction(function () use ($data) {
            $partner = Partner::query()->find($data['partner_id']);
            if (!$partner) {
                throw new RuntimeException('El cliente indicado no existe.');
            }

            if ((string) $partner->company_id !== (string) $data['company_id']) {
                throw new RuntimeException('El cliente no pertenece a la compania indicada.');
            }

            if (!(bool) $partner->active) {
                throw new RuntimeException('El cliente indicado esta inactivo.');
            }

            $documentId = (string) Str::uuid();

            $document = Document::create([
                'id' => $documentId,
                'company_id' => $data['company_id'],
                'type' => 'invoice',
                'partner_id' => $data['partner_id'],
                'number' => 'DRAFT-' . substr($documentId, 0, 8),
                'issue_date' => $data['issue_date'] ?? now(),
                'currency' => $data['currency'] ?? 'USD',
                'status' => 'draft',
            ]);

            foreach ($data['items'] as $item) {
                $productId = $item['product_id'] ?? null;
                $taxId = $item['tax_id'] ?? null;

                $this->ensureProductBelongsToCompany($productId, $data['company_id']);
                $this->ensureTaxBelongsToCompany($taxId, $data['company_id']);

                $quantity = (float) $item['quantity'];
                $unitPrice = (float) $item['unit_price'];
                $discount = (float) ($item['discount'] ?? 0);
                $subtotal = max(0, round(($quantity * $unitPrice) - $discount, 2));

                DocumentItem::create([
                    'id' => (string) Str::uuid(),
                    'document_id' => $document->id,
                    'product_id' => $productId,
                    'tax_id' => $taxId,
                    'description' => $item['description'],
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'subtotal' => $subtotal,
                ]);
            }

            return $document->fresh(['company', 'partner', 'items.tax', 'items.product']);
        });
    }

    private function ensureProductBelongsToCompany(?string $productId, string $companyId): void
    {
        if (!$productId) {
            return;
        }

        $product = Product::query()->find($productId);
        if (!$product) {
            throw new RuntimeException("No existe el producto {$productId}.");
        }

        if ((string) $product->company_id !== (string) $companyId) {
            throw new RuntimeException("El producto {$productId} no pertenece a la compania de la factura.");
        }

        if (!(bool) $product->active) {
            throw new RuntimeException("El producto {$productId} esta inactivo.");
        }
    }

    private function ensureTaxBelongsToCompany(?string $taxId, string $companyId): void
    {
        if (!$taxId) {
            return;
        }

        $tax = Tax::query()->find($taxId);
        if (!$tax) {
            throw new RuntimeException("No existe el impuesto {$taxId}.");
        }

        if ((string) $tax->company_id !== (string) $companyId) {
            throw new RuntimeException("El impuesto {$taxId} no pertenece a la compania de la factura.");
        }

        if (!(bool) $tax->active) {
            throw new RuntimeException("El impuesto {$taxId} esta inactivo.");
        }
    }
}
