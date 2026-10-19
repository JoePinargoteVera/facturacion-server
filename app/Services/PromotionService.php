<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PromotionService
{
    public function __construct(private readonly \App\Contracts\PromotionSchedule $schedule) {}

    /** @var array<string, array<int, Promotion>> */
    private array $advertised = [];
    /** @var array<string, bool> */
    private array $advertisingEnabled = [];
    private ?bool $schemaReady = null;

    public function enabled(string $companyId): bool
    {
        $this->schemaReady ??= Schema::hasTable('promotion_settings');
        if (! $this->schemaReady) {
            return false;
        }
        $enabled = DB::table('promotion_settings')->where('company_id', $companyId)->value('enabled');

        // A company without an explicit setting uses its individually active promotions.
        return $enabled === null ? true : (bool) $enabled;
    }

    /** @return array<int, Promotion> */
    public function current(string $companyId, ?CarbonImmutable $at = null): array
    {
        if (! $this->enabled($companyId)) {
            return [];
        }
        $at ??= CarbonImmutable::now();

        return Promotion::query()->with('festivity')->where('company_id', $companyId)
            ->where('active', true)->where('starts_at', '<=', $at)->where('ends_at', '>=', $at)
            ->orderByDesc('priority')->get()->filter(fn (Promotion $promotion): bool => $this->inSchedule($promotion, $at))
            ->values()->all();
    }

    public function inSchedule(Promotion $promotion, CarbonImmutable $at): bool
    {
        return $this->schedule->matches($promotion, $at);
    }

    /** @param list<array<string, mixed>> $items
     * @return array{items: list<array<string, mixed>>, applied: list<array<string, mixed>>, candidates: list<list<array<string, mixed>>>}
     */
    public function apply(string $companyId, array $items, ?string $partnerId = null): array
    {
        $promotions = $this->current($companyId);
        if ($promotions === [] || $items === []) {
            return ['items' => $items, 'applied' => [], 'candidates' => []];
        }
        $products = Product::query()->where('company_id', $companyId)->whereIn('id', array_column($items, 'product_id'))
            ->get(['id', 'category_id'])->keyBy('id');
        $applied = [];
        $candidates = [];
        foreach ($items as $index => &$item) {
            $candidates[$index] = [];
            $product = $products->get($item['product_id'] ?? null);
            if (! $product) {
                continue;
            }
            $quantity = (float) ($item['quantity'] ?? 0);
            $gross = round($quantity * (float) ($item['unit_price'] ?? 0), 2);
            $manual = max(0, (float) ($item['discount'] ?? 0));
            $best = 0.0;
            $winner = null;
            foreach ($promotions as $promotion) {
                if (! $this->matches($promotion, $product)) {
                    continue;
                }
                $candidates[$index][] = [
                    'name' => $promotion->name,
                    'kind' => $promotion->kind,
                    'value' => (string) $promotion->value,
                    'buy_quantity' => $promotion->buy_quantity,
                    'get_quantity' => $promotion->get_quantity,
                ];
                $discount = $this->discount($promotion, $companyId, $partnerId, $product->id, $quantity, $gross);
                if ($discount > $best) {
                    $best = $discount;
                    $winner = $promotion;
                }
            }
            if ($winner && $best > 0) {
                $discount = round(min(max(0, $gross - $manual), $best), 2);
                if ($discount > 0) {
                    $item['discount'] = number_format($manual + $discount, 2, '.', '');
                    $applied[] = ['line' => $index, 'product_id' => $product->id, 'promotion_id' => $winner->id,
                        'name' => $winner->name, 'kind' => $winner->kind, 'amount' => $discount];
                }
            }
        }
        unset($item);

        return ['items' => $items, 'applied' => $applied, 'candidates' => array_values($candidates)];
    }

    public function matches(Promotion $promotion, Product $product): bool
    {
        return match ($promotion->scope) {
            'all' => true,
            'product' => (string) $promotion->product_id === (string) $product->id,
            'category' => (string) $promotion->category_id === (string) $product->category_id,
            default => false,
        };
    }

    /** @return list<array<string, mixed>> */
    public function advertisedForProduct(Product $product): array
    {
        $companyId = (string) $product->company_id;
        $this->advertisingEnabled[$companyId] ??= $this->enabled($companyId);
        if (! $this->advertisingEnabled[$companyId]) {
            return [];
        }

        $this->advertised[$companyId] ??= Promotion::query()->with('festivity')->where('company_id', $companyId)
            ->where('active', true)->where('ends_at', '>=', now())->orderBy('starts_at')->get()->all();

        return collect($this->advertised[$companyId])
            ->filter(fn (Promotion $promotion): bool => $this->matches($promotion, $product) &&
                (! $promotion->festivity_id || ($promotion->festivity?->active && $promotion->festivity->ends_on->toDateString() >= today()->toDateString())))
            ->map(fn (Promotion $promotion): array => [
                'id' => $promotion->id, 'name' => $promotion->name, 'kind' => $promotion->kind,
                'value' => (string) $promotion->value, 'buy_quantity' => $promotion->buy_quantity,
                'get_quantity' => $promotion->get_quantity, 'required_purchases' => $promotion->required_purchases,
                'starts_at' => $promotion->starts_at->toIso8601String(), 'ends_at' => $promotion->ends_at->toIso8601String(),
                'weekdays' => $promotion->weekdays, 'time_from' => $promotion->time_from, 'time_to' => $promotion->time_to,
                'festivity' => $promotion->festivity?->name,
            ])->values()->all();
    }

    public function unitDiscountForProduct(Product $product, float $unitPrice, ?string $partnerId = null): float
    {
        $companyId = (string) $product->company_id;
        $this->advertisingEnabled[$companyId] ??= $this->enabled($companyId);
        if (! $this->advertisingEnabled[$companyId] || $unitPrice <= 0) {
            return 0.0;
        }

        // The catalog serializer calls advertisedForProduct first, which loads this request's offers.
        $this->advertised[$companyId] ??= Promotion::query()->with('festivity')->where('company_id', $companyId)
            ->where('active', true)->where('ends_at', '>=', now())->orderBy('starts_at')->get()->all();
        $at = CarbonImmutable::now();
        $best = 0.0;
        foreach ($this->advertised[$companyId] as $promotion) {
            if ($promotion->starts_at > $at || ! $this->matches($promotion, $product) || ! $this->inSchedule($promotion, $at)) {
                continue;
            }
            $best = max($best, $this->discount($promotion, $companyId, $partnerId, (string) $product->id, 1, $unitPrice));
        }

        return round(min($unitPrice, $best), 2);
    }

    private function discount(Promotion $promotion, string $companyId, ?string $partnerId, string $productId, float $quantity, float $gross): float
    {
        return match ($promotion->kind) {
            'percent' => round($gross * (float) $promotion->value / 100, 2),
            'fixed' => round(min($gross, (float) $promotion->value * $quantity), 2),
            'bundle' => $this->bundleDiscount($promotion, $quantity, $gross),
            'loyalty' => $this->loyaltyDiscount($promotion, $companyId, $partnerId, $productId, $quantity, $gross),
            default => 0.0,
        };
    }

    private function bundleDiscount(Promotion $promotion, float $quantity, float $gross): float
    {
        $get = (int) $promotion->get_quantity;
        $buy = (int) $promotion->buy_quantity;
        if ($get <= $buy || $buy < 1 || $quantity < $get) {
            return 0.0;
        }

        return round(floor($quantity / $get) * ($get - $buy) * ($gross / $quantity), 2);
    }

    private function loyaltyDiscount(Promotion $promotion, string $companyId, ?string $partnerId, string $productId, float $quantity, float $gross): float
    {
        $required = (int) $promotion->required_purchases;
        if (! $partnerId || $required < 1 || $quantity <= 0) {
            return 0.0;
        }
        $bought = (float) DB::table('document_items as i')->join('documents as d', 'd.id', '=', 'i.document_id')
            ->where('d.company_id', $companyId)->where('d.partner_id', $partnerId)->where('i.product_id', $productId)
            ->where('d.type', 'invoice')->whereIn('d.status', ['issued', 'authorized'])->distinct()->count('d.id');
        $earned = max(0, floor(($bought + 1) / ($required + 1)) - floor($bought / ($required + 1)));

        return round(min($quantity, $earned) * ($gross / $quantity) * (float) $promotion->value / 100, 2);
    }
}
