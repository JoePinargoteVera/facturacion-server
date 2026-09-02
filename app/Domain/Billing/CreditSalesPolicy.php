<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Models\Company;
use App\Models\Document;
use App\Models\PaymentTerm;
use Carbon\CarbonImmutable;
use RuntimeException;

final class CreditSalesPolicy
{
    public const CASH = 'cash';

    public const CREDIT = 'credit';

    /**
     * @param  array<string, mixed>  $data
     * @return array{sale_condition: string, payment_term_id: ?string, payment_terms_days: int, due_date: ?string, payment_schedule: ?array}
     */
    public function resolvePaymentData(Company $company, array $data, mixed $issueDate): array
    {
        $condition = (string) ($data['sale_condition'] ?? self::CASH);
        if (! in_array($condition, [self::CASH, self::CREDIT], true)) {
            throw new RuntimeException('La condicion de venta debe ser contado o credito.');
        }

        if ($condition === self::CASH) {
            if (! empty($data['installments'])) {
                throw new RuntimeException('Una venta al contado no puede tener cuotas.');
            }

            return [
                'sale_condition' => self::CASH,
                'payment_term_id' => null,
                'payment_terms_days' => 0,
                'due_date' => null,
                'payment_schedule' => null,
            ];
        }

        if (! $company->allow_credit_sales) {
            throw new RuntimeException('La empresa no permite ventas a credito. Un administrador puede habilitarlas en Configuracion.');
        }

        $termId = (string) ($data['payment_term_id'] ?? '');
        $term = PaymentTerm::query()
            ->whereKey($termId)
            ->where('company_id', $company->id)
            ->where('active', true)
            ->first();

        if (! $term) {
            throw new RuntimeException('Selecciona un plazo de pago activo definido por el administrador.');
        }

        $issuedOn = CarbonImmutable::parse($issueDate ?? now())->startOfDay();
        $dueOn = $issuedOn->addDays((int) $term->days);
        $schedule = is_array($data['installments'] ?? null) ? $data['installments'] : null;

        foreach ($schedule ?? [] as $installment) {
            $installmentDue = CarbonImmutable::parse((string) ($installment['due_date'] ?? ''))->startOfDay();
            if ($installmentDue->lt($issuedOn) || $installmentDue->gt($dueOn)) {
                throw new RuntimeException('Las cuotas deben vencer entre la fecha de emision y el plazo autorizado.');
            }
        }

        return [
            'sale_condition' => self::CREDIT,
            'payment_term_id' => (string) $term->id,
            'payment_terms_days' => (int) $term->days,
            'due_date' => $dueOn->toDateString(),
            'payment_schedule' => $schedule,
        ];
    }

    public function assertIssuable(Document $document): void
    {
        if (! $document->company) {
            throw new RuntimeException('La factura no tiene empresa asociada.');
        }

        if (! $this->isCredit($document)) {
            if ((int) $document->payment_terms_days !== 0 || $document->due_date !== null || ! empty($document->payment_schedule)) {
                throw new RuntimeException('Una venta al contado no puede conservar plazo, vencimiento ni cuotas.');
            }

            return;
        }

        if (! $document->company->allow_credit_sales) {
            throw new RuntimeException('La empresa no permite ventas a credito. Un administrador puede habilitarlas en Configuracion.');
        }

        $document->loadMissing('paymentTerm');
        if (
            ! $document->paymentTerm
            || (string) $document->paymentTerm->company_id !== (string) $document->company_id
            || ! $document->paymentTerm->active
            || (int) $document->payment_terms_days <= 0
            || $document->due_date === null
        ) {
            throw new RuntimeException('La factura a credito no tiene un plazo de pago activo y valido.');
        }
    }

    public function isCredit(Document $document): bool
    {
        return $document->sale_condition === self::CREDIT;
    }
}
