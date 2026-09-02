<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Models\Document;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use RuntimeException;

final class FinalConsumerInvoicePolicy
{
    public const MAX_TOTAL = '50.00';

    /** @param array<string, mixed> $data */
    public function assertValidInput(array $data, mixed $calculatedTotal): void
    {
        $isFinalConsumer = (bool) ($data['is_final_consumer'] ?? false);

        if (! $isFinalConsumer) {
            if (empty($data['partner_id'])) {
                throw new RuntimeException('Selecciona un cliente para emitir la factura.');
            }

            return;
        }

        if (! empty($data['partner_id'])) {
            throw new RuntimeException('Una factura a consumidor final no puede tener un cliente identificado.');
        }

        $total = BigDecimal::of((string) $calculatedTotal)->toScale(2, RoundingMode::HalfUp);
        if ($total->compareTo(BigDecimal::of(self::MAX_TOTAL)) > 0) {
            throw new RuntimeException('El total para consumidor final no puede superar USD 50,00. Identifica al cliente para continuar.');
        }

        if (($data['sale_condition'] ?? CreditSalesPolicy::CASH) !== CreditSalesPolicy::CASH) {
            throw new RuntimeException('La venta a consumidor final debe registrarse al contado.');
        }

        if (! empty($data['payment_term_id']) || (int) ($data['payment_terms_days'] ?? 0) !== 0) {
            throw new RuntimeException('La venta a consumidor final debe registrarse al contado.');
        }

        if (! empty($data['due_date']) || ! empty($data['installments'])) {
            throw new RuntimeException('Una factura a consumidor final no puede tener vencimiento ni cuotas.');
        }
    }

    public function assertIssuable(Document $document): void
    {
        $this->assertValidInput([
            'is_final_consumer' => (bool) $document->is_final_consumer,
            'partner_id' => $document->partner_id,
            'sale_condition' => $document->sale_condition,
            'payment_term_id' => $document->payment_term_id,
            'payment_terms_days' => $document->payment_terms_days,
            'due_date' => $document->due_date,
            'installments' => $document->payment_schedule,
        ], $document->total);
    }

    public function assertCancellable(Document $document): void
    {
        if ((bool) $document->is_final_consumer && $document->status !== DocumentStatus::Draft->value) {
            throw new DocumentStateException(
                'Una factura de consumidor final emitida o transmitida al SRI no puede anularse ni modificarse con nota de crédito.',
            );
        }
    }
}
