<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Resources\PayableResource;
use App\Models\Payable;
use Carbon\CarbonImmutable;

final readonly class PayableAgingService
{
    public function __construct(private PayableService $payables) {}

    public function report(string $companyId, CarbonImmutable $asOf, ?string $partnerId = null, ?string $source = null): array
    {
        $this->payables->refreshStatuses($companyId, $asOf);
        $rows = Payable::query()->where('company_id', $companyId)->where('balance', '>', 0)
            ->when($partnerId, fn ($query) => $query->where('partner_id', $partnerId))
            ->when($source === 'purchase', fn ($query) => $query->whereNotNull('purchase_id'))
            ->when($source === 'expense', fn ($query) => $query->whereNotNull('expense_id'))
            ->with(['partner:id,name,identification', 'purchase:id,company_id,number', 'expense:id,company_id,reference_number,description'])
            ->orderBy('due_date')->limit(500)->get();

        $buckets = ['current' => 0.0, 'days_1_30' => 0.0, 'days_31_60' => 0.0, 'days_61_90' => 0.0, 'days_91_plus' => 0.0];
        foreach ($rows as $row) {
            $days = CarbonImmutable::parse((string) $row->due_date)->startOfDay()->diffInDays($asOf, false);
            $bucket = match (true) {
                $days <= 0 => 'current', $days <= 30 => 'days_1_30', $days <= 60 => 'days_31_60',
                $days <= 90 => 'days_61_90', default => 'days_91_plus',
            };
            $buckets[$bucket] = round($buckets[$bucket] + (float) $row->balance, 2);
        }

        return [
            'as_of' => $asOf->toDateString(),
            'totals' => [
                'outstanding' => round((float) $rows->sum('balance'), 2),
                'overdue' => round((float) $rows->where('status', 'overdue')->sum('balance'), 2),
                'open_count' => $rows->count(),
            ],
            'buckets' => $buckets,
            'payables' => PayableResource::collection($rows)->resolve(),
        ];
    }
}
