<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Resources\ReceivableResource;
use App\Models\Document;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\Receivable;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

final readonly class AgingReportService
{
    public function __construct(
        private ReceivableService $receivableService,
        private PaymentLedgerService $paymentLedgerService,
    ) {}

    /** @return array<string, mixed> */
    public function report(string $companyId, CarbonImmutable $asOf, ?string $partnerId = null): array
    {
        $this->receivableService->refreshStatuses($companyId, $asOf);

        $receivables = Receivable::query()
            ->where('company_id', $companyId)
            ->where('balance', '>', 0)
            ->whereNotIn('status', ['cancelled'])
            ->when($partnerId, fn ($query) => $query->where('partner_id', $partnerId))
            ->with(['partner:id,name,identification', 'document:id,company_id,number,issue_date,currency,status'])
            ->orderBy('due_date')
            ->get();

        $buckets = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'days_91_plus' => 0.0,
        ];
        foreach ($receivables as $receivable) {
            $buckets[$this->bucket($receivable->due_date->toImmutable(), $asOf)] += (float) $receivable->balance;
        }

        $credits = Payment::query()
            ->where('company_id', $companyId)
            ->where('entry_type', 'receipt')
            ->whereNull('document_id')
            ->whereDoesntHave('reversal')
            ->when($partnerId, fn ($query) => $query->where('partner_id', $partnerId))
            ->with('partner:id,name,identification')
            ->get()
            ->map(function (Payment $payment): array {
                $available = (float) (string) $this->paymentLedgerService->availableAmount($payment);

                return [
                    'payment_id' => $payment->id,
                    'partner_id' => $payment->partner_id,
                    'partner_name' => $payment->partner?->name,
                    'currency' => $payment->currency,
                    'available_amount' => $available,
                    'payment_date' => $payment->payment_date?->toISOString(),
                ];
            })
            ->filter(fn (array $credit): bool => $credit['available_amount'] > 0)
            ->values();

        $creditNotes = Document::query()->where('company_id', $companyId)->where('type', 'credit_note')
            ->where('status', 'authorized')->whereNotNull('credit_applied_at')
            ->when($partnerId, fn ($query) => $query->where('partner_id', $partnerId))
            ->with(['partner:id,name', 'creditSettlements'])->get()->map(function (Document $note): array {
                $available = BigDecimal::of((string) $note->total);
                foreach ($note->creditSettlements as $settlement) {
                    $available = $available->minus((string) $settlement->amount);
                }

                return ['id' => $note->id, 'number' => $note->number, 'partner_name' => $note->partner?->name,
                    'currency' => $note->currency, 'available_amount' => (float) (string) $available];
            })->filter(fn (array $row) => $row['available_amount'] > 0)->values();

        return [
            'as_of' => $asOf->toDateString(),
            'currency' => 'USD',
            'totals' => [
                ...array_map(fn (float $amount): float => round($amount, 2), $buckets),
                'outstanding' => round(array_sum($buckets), 2),
                'unapplied_credits' => round((float) $credits->sum('available_amount') + (float) $creditNotes->sum('available_amount'), 2),
            ],
            'receivables' => ReceivableResource::collection($receivables)->resolve(),
            'credits' => $credits,
            'credit_notes' => $creditNotes,
            'customers' => Partner::query()
                ->where('company_id', $companyId)
                ->where('active', true)
                ->where(fn ($query) => $query
                    ->where('type', 'customer')
                    ->orWhereHas('roles', fn ($roles) => $roles->where('role', 'customer')))
                ->orderBy('name')
                ->get(['id', 'name', 'identification'])
                ->map(fn (Partner $partner): array => [
                    'id' => $partner->id,
                    'name' => $partner->name,
                    'identification' => $partner->identification,
                ])->values(),
        ];
    }

    private function bucket(CarbonImmutable $dueDate, CarbonImmutable $asOf): string
    {
        if ($dueDate->startOfDay()->gte($asOf->startOfDay())) {
            return 'current';
        }

        $days = $dueDate->startOfDay()->diffInDays($asOf->startOfDay());

        return match (true) {
            $days <= 30 => 'days_1_30',
            $days <= 60 => 'days_31_60',
            $days <= 90 => 'days_61_90',
            default => 'days_91_plus',
        };
    }
}
