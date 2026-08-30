<?php

declare(strict_types=1);

namespace App\Actions;

use App\Domain\Billing\DocumentStateMachine;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Services\InvoiceCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class UpdateInvoiceAction
{
    public function __construct(
        private InvoiceCalculationService $calculationService,
        private DocumentStateMachine $stateMachine,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(Document $document, array $data): Document
    {
        return DB::transaction(function () use ($document, $data): Document {
            $locked = Document::query()->whereKey($document->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->type !== 'invoice' || (string) $locked->company_id !== (string) $data['company_id']) {
                throw new RuntimeException('La factura no pertenece a la empresa indicada.');
            }

            $this->stateMachine->assertEditable($locked);

            $partner = Partner::query()
                ->whereKey($data['partner_id'])
                ->where('company_id', $locked->company_id)
                ->where('active', true)
                ->first();

            if (! $partner) {
                throw new RuntimeException('El cliente no existe, esta inactivo o pertenece a otra empresa.');
            }

            $calculation = $this->calculationService->calculate(
                (string) $locked->company_id,
                $data['items'],
                (string) ($data['currency'] ?? 'USD'),
            );

            $locked->forceFill([
                'partner_id' => $partner->id,
                'issue_date' => $data['issue_date'] ?? $locked->issue_date,
                'currency' => $calculation->currency,
                'discount_total' => $calculation->discountTotal,
                'subtotal' => $calculation->subtotal,
                'tax_total' => $calculation->taxTotal,
                'total' => $calculation->total,
                'payment_terms_days' => $data['payment_terms_days'] ?? $locked->payment_terms_days,
                'due_date' => array_key_exists('due_date', $data) ? $data['due_date'] : $locked->due_date,
                'payment_schedule' => array_key_exists('installments', $data) ? $data['installments'] : $locked->payment_schedule,
                'paid_amount' => '0.00',
                'balance' => $calculation->total,
                'payment_status' => 'unpaid',
            ])->save();

            $locked->items()->delete();

            foreach ($calculation->lines as $line) {
                DocumentItem::query()->create([
                    'id' => (string) Str::uuid(),
                    'document_id' => $locked->id,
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

            return $locked->fresh(['company', 'partner', 'items.tax', 'items.product']);
        });
    }
}
