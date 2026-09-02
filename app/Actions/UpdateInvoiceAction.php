<?php

declare(strict_types=1);

namespace App\Actions;

use App\Domain\Billing\CreditSalesPolicy;
use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\FinalConsumerInvoicePolicy;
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
        private FinalConsumerInvoicePolicy $finalConsumerPolicy,
        private CreditSalesPolicy $creditSalesPolicy,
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

            $isFinalConsumer = (bool) ($data['is_final_consumer'] ?? false);
            $partner = null;
            if (! $isFinalConsumer) {
                $partner = Partner::query()
                    ->whereKey($data['partner_id'] ?? null)
                    ->where('company_id', $locked->company_id)
                    ->where('active', true)
                    ->first();

                if (! $partner) {
                    throw new RuntimeException('El cliente no existe, esta inactivo o pertenece a otra empresa.');
                }
            }

            $calculation = $this->calculationService->calculate(
                (string) $locked->company_id,
                $data['items'],
                (string) ($data['currency'] ?? 'USD'),
            );
            $this->finalConsumerPolicy->assertValidInput($data, $calculation->total);
            $locked->loadMissing('company');
            $paymentData = $this->creditSalesPolicy->resolvePaymentData(
                $locked->company,
                [
                    'sale_condition' => $data['sale_condition'] ?? $locked->sale_condition ?? CreditSalesPolicy::CASH,
                    'payment_term_id' => array_key_exists('payment_term_id', $data)
                        ? $data['payment_term_id']
                        : $locked->payment_term_id,
                    'installments' => array_key_exists('installments', $data)
                        ? $data['installments']
                        : $locked->payment_schedule,
                ],
                $data['issue_date'] ?? $locked->issue_date,
            );

            $locked->forceFill([
                'partner_id' => $partner?->id,
                'payment_method_id' => array_key_exists('payment_method_id', $data) ? $data['payment_method_id'] : $locked->payment_method_id,
                'sale_condition' => $paymentData['sale_condition'],
                'payment_term_id' => $paymentData['payment_term_id'],
                'is_final_consumer' => $isFinalConsumer,
                'issue_date' => $data['issue_date'] ?? $locked->issue_date,
                'currency' => $calculation->currency,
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

            return $locked->fresh(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);
        });
    }
}
