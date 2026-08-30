<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Services\InvoiceCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class CreateInvoiceAction
{
    public function __construct(private InvoiceCalculationService $calculationService) {}

    /** @param array<string, mixed> $data */
    public function execute(array $data): Document
    {
        return DB::transaction(function () use ($data): Document {
            $partner = Partner::query()
                ->whereKey($data['partner_id'])
                ->where('company_id', $data['company_id'])
                ->where('active', true)
                ->first();

            if (! $partner) {
                throw new RuntimeException('El cliente no existe, esta inactivo o pertenece a otra empresa.');
            }

            $calculation = $this->calculationService->calculate(
                (string) $data['company_id'],
                $data['items'],
                (string) ($data['currency'] ?? 'USD'),
            );

            $documentId = (string) Str::uuid();
            $document = Document::query()->create([
                'id' => $documentId,
                'company_id' => $data['company_id'],
                'type' => 'invoice',
                'partner_id' => $data['partner_id'],
                'number' => 'DRAFT-'.substr($documentId, 0, 8),
                'issue_date' => $data['issue_date'] ?? now(),
                'currency' => $calculation->currency,
                'status' => 'draft',
                'discount_total' => $calculation->discountTotal,
                'subtotal' => $calculation->subtotal,
                'tax_total' => $calculation->taxTotal,
                'total' => $calculation->total,
                'payment_terms_days' => $data['payment_terms_days'] ?? 0,
                'due_date' => $data['due_date'] ?? null,
                'payment_schedule' => $data['installments'] ?? null,
                'paid_amount' => '0.00',
                'balance' => $calculation->total,
                'payment_status' => 'unpaid',
            ]);

            foreach ($calculation->lines as $line) {
                DocumentItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'document_id' => $document->id,
                    'product_id' => $line->productId,
                    'tax_id' => $line->taxId,
                    'description' => $line->description,
                    'quantity' => $line->quantity,
                    'source_unit_price' => $line->sourceUnitPrice,
                    'source_discount' => $line->sourceDiscount,
                    'tax_included' => $line->taxIncluded,
                    'unit_price' => $line->unitPrice,
                    'discount' => $line->discount,
                    'subtotal' => $line->subtotal,
                    'tax_rate' => $line->taxRate,
                    'tax_amount' => $line->taxAmount,
                    'total' => $line->total,
                ]);
            }

            return $document->fresh(['company', 'partner', 'items.tax', 'items.product']);
        });
    }
}
