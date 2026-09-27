<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\Purchase;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

final class PurchasePricingService
{
    public function __construct(private BusinessNotificationService $notifications) {}

    public function evaluate(Purchase $purchase, Product $product, array $policy): void
    {
        $markup = $policy['price_markup_percent'];
        if ($markup === null || ! $product->tracksInventory()) return;

        $stock = BigDecimal::zero();
        $value = BigDecimal::zero();
        foreach ($product->inventories()->get(['stock', 'inventory_value']) as $inventory) {
            $stock = $stock->plus((string) $inventory->stock);
            $value = $value->plus((string) $inventory->inventory_value);
        }
        if (! $stock->isPositive()) return;

        $average = $value->dividedBy($stock, 6, RoundingMode::HalfUp);
        $suggested = $average->multipliedBy(BigDecimal::of('1')->plus(
            BigDecimal::of((string) $markup)->dividedBy('100', 6, RoundingMode::HalfUp)
        ));
        if ($product->tax_included && $product->tax_id) {
            $product->loadMissing('tax');
            $rate = BigDecimal::of((string) ($product->tax?->percentage ?? 0));
            $suggested = $suggested->multipliedBy(BigDecimal::of('1')->plus(
                $rate->dividedBy('100', 6, RoundingMode::HalfUp)
            ));
        }
        $suggested = $suggested->toScale(2, RoundingMode::HalfUp);
        $current = $product->prices()->where('type', 'sale')->where('active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->latest('created_at')->first();
        if ($current && ! $suggested->isGreaterThan(BigDecimal::of((string) $current->price))) return;

        $before = $current?->price !== null ? '$'.number_format((float) $current->price, 2) : 'sin precio';
        $after = '$'.number_format((float) (string) $suggested, 2);
        if ($policy['price_mode'] === 'automatic') {
            ProductPrice::query()->create([
                'id' => (string) Str::uuid(), 'product_id' => $product->id, 'type' => 'sale',
                'price' => (string) $suggested, 'currency' => $purchase->currency ?: 'USD',
                'starts_at' => now(), 'active' => true,
            ]);
            $this->notifications->publish((string) $purchase->company_id, 'price_changed',
                'Precio actualizado automáticamente',
                "{$product->name}: {$before} → {$after} tras recibir la compra {$purchase->number}.",
                "price_changed:{$purchase->id}:{$product->id}",
                ['product_id' => $product->id, 'purchase_id' => $purchase->id]);
            return;
        }

        $this->notifications->publish((string) $purchase->company_id, 'price_suggestion',
            'Revisar precio de venta',
            "{$product->name}: precio actual {$before}; sugerido {$after} tras la compra {$purchase->number}.",
            "price_suggestion:{$purchase->id}:{$product->id}",
            ['product_id' => $product->id, 'purchase_id' => $purchase->id]);
    }
}
