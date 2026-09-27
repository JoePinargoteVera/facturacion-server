<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashSession;
use App\Models\Document;
use App\Models\Inventory;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

final class MobileOverviewService
{
    /** @return array<string, mixed> */
    public function overview(User $user): array
    {
        $timezone = (string) config('app.timezone', 'UTC');
        $today = CarbonImmutable::today($timezone);

        return [
            'period' => [
                'from' => $today->subDays(6)->toDateString(),
                'to' => $today->toDateString(),
                'timezone' => $timezone,
            ],
            'sales' => $user->hasPermission('dashboard.view') ? $this->sales((string) $user->company_id, $today) : null,
            'cash' => $user->hasPermission('cash.sessions.read') ? $this->cash((string) $user->company_id) : null,
            'low_stock' => $user->hasPermission('inventory.read') ? $this->lowStock((string) $user->company_id) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function sales(string $companyId, CarbonImmutable $today): array
    {
        $start = $today->subDays(6)->startOfDay();
        $end = $today->endOfDay();
        $base = Document::query()->where('company_id', $companyId)
            ->where('is_pos', true)->where('pos_status', 'completed')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('issued_at', [$start, $end]);

        $grouped = (clone $base)->selectRaw('DATE(issued_at) AS day, COUNT(*) AS operations, COALESCE(SUM(total), 0) AS total')
            ->groupByRaw('DATE(issued_at)')->get()->keyBy('day');
        $series = [];
        $total = BigDecimal::zero()->toScale(2);
        $operations = 0;
        for ($offset = 6; $offset >= 0; $offset--) {
            $day = $today->subDays($offset)->toDateString();
            $row = $grouped->get($day);
            $amount = BigDecimal::of((string) ($row?->total ?? '0'))->toScale(2);
            $count = (int) ($row?->operations ?? 0);
            $series[] = ['day' => $day, 'total' => (string) $amount, 'operations' => $count];
            $total = $total->plus($amount);
            $operations += $count;
        }

        $recent = (clone $base)->orderByDesc('issued_at')->limit(5)
            ->get(['id', 'number', 'total', 'issued_at'])
            ->map(fn (Document $document): array => [
                'id' => $document->id,
                'number' => $document->number,
                'total' => (string) $document->total,
                'issued_at' => $document->issued_at?->toIso8601String(),
            ])->values()->all();

        return [
            'today_total' => $series[6]['total'],
            'seven_day_total' => (string) $total,
            'operations' => $operations,
            'series' => $series,
            'recent' => $recent,
        ];
    }

    /** @return array<string, mixed> */
    private function cash(string $companyId): array
    {
        $query = CashSession::query()->where('company_id', $companyId)
            ->whereIn('status', ['open', 'closing']);
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $rows = (clone $query)->with(['cashier:id,name', 'closingRequester:id,name', 'register:id,name,warehouse_id', 'register.warehouse:id,name'])
            ->orderByDesc('opened_at')->limit(6)->get()
            ->map(fn (CashSession $session): array => [
                'id' => $session->id,
                'status' => $session->status->value,
                'register' => $session->register?->name,
                'warehouse' => $session->register?->warehouse?->name,
                'cashier' => $session->cashier?->name,
                'opened_at' => $session->opened_at?->toIso8601String(),
                'counted_cash' => $session->status->value === 'closing' ? (string) $session->counted_cash : null,
                'difference' => $session->status->value === 'closing' ? (string) $session->difference : null,
                'closing_notes' => $session->status->value === 'closing' ? $session->closing_notes : null,
                'closing_requester' => $session->status->value === 'closing' ? $session->closingRequester?->name : null,
                'difference_reason' => $session->status->value === 'closing' ? $session->difference_reason : null,
                'count_breakdown' => $session->status->value === 'closing' ? ($session->count_breakdown ?? []) : [],
            ])->values()->all();

        return [
            'open_count' => (int) ($counts['open'] ?? 0),
            'closing_count' => (int) ($counts['closing'] ?? 0),
            'rows' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function lowStock(string $companyId): array
    {
        $query = Inventory::query()->where('company_id', $companyId)
            ->where('min_stock', '>', 0)
            ->whereRaw('(stock - reserved_stock) <= min_stock')
            ->whereHas('product', fn ($product) => $product->where('active', true));
        $count = (clone $query)->count();
        $rows = (clone $query)->with(['product:id,name,sku', 'warehouse:id,name'])
            ->orderByRaw('(stock - reserved_stock) ASC')->limit(8)->get()
            ->map(fn (Inventory $inventory): array => [
                'product_id' => $inventory->product_id,
                'product_name' => $inventory->product?->name,
                'sku' => $inventory->product?->sku,
                'warehouse_name' => $inventory->warehouse?->name,
                'available_stock' => (string) BigDecimal::of((string) $inventory->stock)->minus((string) $inventory->reserved_stock),
                'min_stock' => (string) $inventory->min_stock,
            ])->values()->all();

        return ['count' => $count, 'rows' => $rows];
    }
}
