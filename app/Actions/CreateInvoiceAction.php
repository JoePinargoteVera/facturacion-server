<?php

declare(strict_types=1);

namespace App\Actions;

use App\Domain\Billing\CreditSalesPolicy;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Services\InvoiceCalculationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class CreateInvoiceAction
{
    public function __construct(
        private InvoiceCalculationService $calculationService,
        private FinalConsumerInvoicePolicy $finalConsumerPolicy,
        private CreditSalesPolicy $creditSalesPolicy,
    ) {}

    /** @param array<string, mixed> $data */
    public function execute(array $data): Document
    {
        return DB::transaction(function () use ($data): Document {
            $isFinalConsumer = (bool) ($data['is_final_consumer'] ?? false);
            $company = Company::query()->findOrFail($data['company_id']);
            $partner = null;
            if (! $isFinalConsumer) {
                $partner = Partner::query()
                    ->whereKey($data['partner_id'] ?? null)
                    ->where('company_id', $data['company_id'])
                    ->where('active', true)
                    ->first();

                if (! $partner) {
                    throw new RuntimeException('El cliente no existe, esta inactivo o pertenece a otra empresa.');
                }
            }

            $calculation = $this->calculationService->calculate(
                (string) $data['company_id'],
                $data['items'],
                (string) ($data['currency'] ?? 'USD'),
            );
            $this->finalConsumerPolicy->assertValidInput($data, $calculation->total);
            $paymentData = $this->creditSalesPolicy->resolvePaymentData(
                $company,
                $data,
                $data['issue_date'] ?? now(),
            );

            $documentId = (string) Str::uuid();
            $document = Document::query()->create([
                'id' => $documentId,
                'company_id' => $data['company_id'],
                'type' => 'invoice',
                'partner_id' => $partner?->id,
                'payment_method_id' => $data['payment_method_id'] ?? null,
                'sale_condition' => $paymentData['sale_condition'],
                'payment_term_id' => $paymentData['payment_term_id'],
                'is_final_consumer' => $isFinalConsumer,
                'number' => 'DRAFT-'.substr($documentId, 0, 8),
                'issue_date' => $data['issue_date'] ?? now(),
                'currency' => $calculation->currency,
                'status' => 'draft',
                'discount_total' => $calculation->discountTotal,
                'subtotal' => $calculation->subtotal,
                'tax_total' => $calculation->taxTotal,
                'total' => $calculation->total,
                'payment_terms_days' => $paymentData['payment_terms_days'],
                'due_date' => $paymentData['due_date'],
                'payment_schedule' => $paymentData['payment_schedule'],
                'paid_amount' => '0.00',
                'balance' => $calculation->total,
                'payment_status' => 'unpaid',
                'warehouse_id' => $data['warehouse_id'] ?? null,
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

            return $document->fresh(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);
        });
    }
}
