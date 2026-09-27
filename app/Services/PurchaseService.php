<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Catalog\ProductQuantityPolicy;
use App\Domain\Tax\TaxCalculator;
use App\Models\PartnerRole;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\PurchaseReturn;
use App\Models\PurchaseReturnItem;
use App\Models\Tax;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class PurchaseService
{
    public function __construct(
        private InventoryCostingService $inventory,
        private PayableService $payables,
        private ProductQuantityPolicy $quantities,
        private TaxCalculator $taxes,
        private BusinessPolicyService $businessPolicies,
        private PurchasePricingService $purchasePricing,
    ) {}

    public function create(string $companyId, array $payload): Purchase
    {
        return DB::transaction(function () use ($companyId, $payload): Purchase {
            $this->assertSupplier($companyId, (string) $payload['supplier_id']);
            [$totals, $lines] = $this->calculate($companyId, $payload['items']);
            $purchase = Purchase::query()->create([
                'company_id' => $companyId,
                'supplier_id' => $payload['supplier_id'],
                'warehouse_id' => $payload['warehouse_id'] ?? null,
                'number' => trim((string) $payload['number']),
                'issue_date' => $payload['issue_date'],
                'due_date' => $payload['due_date'] ?? $payload['issue_date'],
                'currency' => strtoupper((string) ($payload['currency'] ?? 'USD')),
                'status' => 'draft',
                ...$totals,
                'notes' => $payload['notes'] ?? null,
            ]);
            $this->replaceItems($purchase, $lines);
            $this->rememberSupplierProducts($companyId, (string) $payload['supplier_id'], $lines);

            return $purchase->fresh($this->relations());
        });
    }

    public function update(Purchase $purchase, array $payload): Purchase
    {
        return DB::transaction(function () use ($purchase, $payload): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new RuntimeException('Solo se puede editar una compra en borrador.');
            }

            $supplierId = (string) ($payload['supplier_id'] ?? $locked->supplier_id);
            $this->assertSupplier((string) $locked->company_id, $supplierId);
            $locked->fill(collect($payload)->only([
                'supplier_id', 'warehouse_id', 'number', 'issue_date', 'due_date', 'currency', 'notes',
            ])->all());
            if (isset($payload['number'])) {
                $locked->number = trim((string) $payload['number']);
            }

            if (isset($payload['items'])) {
                [$totals, $lines] = $this->calculate((string) $locked->company_id, $payload['items']);
                $locked->forceFill($totals);
                $locked->save();
                $locked->items()->delete();
                $this->replaceItems($locked, $lines);
                $this->rememberSupplierProducts((string) $locked->company_id, $supplierId, $lines);
            } else {
                $locked->save();
            }

            return $locked->fresh($this->relations());
        });
    }

    public function receive(Purchase $purchase, array $payload, ?string $actorId): Purchase
    {
        return DB::transaction(function () use ($purchase, $payload, $actorId): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->received_at !== null || $locked->status !== 'draft') {
                throw new RuntimeException('La compra ya fue procesada y no puede recibirse otra vez.');
            }

            $items = $locked->items()->with('product')->orderBy('line_number')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw new RuntimeException('La compra no contiene líneas.');
            }

            $policy = $this->businessPolicies->forCompany((string) $locked->company_id);
            $receivedProducts = [];
            foreach ($items as $item) {
                if (! $item->product || ! $item->product->tracksInventory()) {
                    continue;
                }
                $inventoryUnitCost = $policy['consider_purchase_discount']
                    ? BigDecimal::of((string) $item->subtotal)
                        ->dividedBy((string) $item->quantity, 6, RoundingMode::HalfUp)
                    : BigDecimal::of((string) $item->unit_cost);
                $this->inventory->receive(
                    $item->product,
                    $item->quantity,
                    (string) $inventoryUnitCost,
                    $item->warehouse_id ?? $locked->warehouse_id,
                    [
                        'reason' => "Recepción de compra {$locked->number}",
                        'reference_id' => $item->id,
                        'reference_type' => PurchaseItem::class,
                        'movement_date' => $payload['received_at'] ?? now(),
                        'cost_source' => 'purchase_receipt',
                        'batch' => $item->batch_code,
                        'expires_on' => $item->expires_on?->toDateString(),
                    ],
                );
                ProductCost::query()->create([
                    'id' => (string) Str::uuid(),
                    'product_id' => $item->product_id,
                    'cost' => $item->unit_cost,
                    'effective_from' => $payload['received_at'] ?? now(),
                ]);
                $receivedProducts[$item->product_id] = $item->product;
            }

            foreach ($receivedProducts as $product) {
                $this->purchasePricing->evaluate($locked, $product, $policy);
            }

            $locked->forceFill([
                'status' => 'received',
                'received_at' => $payload['received_at'] ?? now(),
                'received_by' => $actorId,
            ])->save();
            $this->payables->createForPurchase($locked);

            return $locked->fresh($this->relations());
        });
    }

    public function cancel(Purchase $purchase, string $reason, ?string $actorId): Purchase
    {
        return DB::transaction(function () use ($purchase, $reason, $actorId): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw new RuntimeException('Solo una compra en borrador puede anularse; una recibida debe devolverse.');
            }
            $this->payables->cancelForPurchase($locked);
            $locked->forceFill([
                'status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actorId,
                'cancellation_reason' => trim($reason),
            ])->save();

            return $locked->fresh($this->relations());
        });
    }

    public function returnItems(Purchase $purchase, array $payload, ?string $actorId): Purchase
    {
        return DB::transaction(function () use ($purchase, $payload, $actorId): Purchase {
            $locked = Purchase::query()->whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, ['received', 'partially_returned'], true)) {
                throw new RuntimeException('Solo una compra recibida admite devoluciones.');
            }
            $items = $locked->items()->with('product')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $credit = BigDecimal::zero()->toScale(2);
            $return = PurchaseReturn::query()->create([
                'company_id' => $locked->company_id,
                'purchase_id' => $locked->id,
                'number' => $payload['number'],
                'return_date' => $payload['return_date'],
                'total' => '0.00',
                'reason' => trim((string) $payload['reason']),
                'created_by' => $actorId,
            ]);

            foreach ($payload['items'] as $row) {
                /** @var PurchaseItem|null $item */
                $item = $items->get($row['purchase_item_id']);
                if (! $item) {
                    throw new RuntimeException('Una línea no pertenece a la compra seleccionada.');
                }
                $quantity = $item->product
                    ? $this->quantities->normalize($item->product, $row['quantity'], 'La cantidad devuelta')
                    : BigDecimal::of((string) $row['quantity'])->toScale(ProductQuantityPolicy::SCALE, RoundingMode::Unnecessary);
                $available = BigDecimal::of((string) $item->quantity)->minus((string) $item->returned_quantity);
                if ($quantity->isGreaterThan($available)) {
                    throw new RuntimeException('La devolución supera la cantidad recibida.');
                }

                $lineCredit = $quantity->isEqualTo($available)
                    ? BigDecimal::of((string) $item->total)
                        ->minus((string) PurchaseReturnItem::query()->where('purchase_item_id', $item->id)->sum('total'))
                        ->toScale(2, RoundingMode::HalfUp)
                    : BigDecimal::of((string) $item->total)
                        ->multipliedBy($quantity)
                        ->dividedBy((string) $item->quantity, 2, RoundingMode::HalfUp);
                $credit = $credit->plus($lineCredit);

                if ($item->product?->tracksInventory()) {
                    $this->inventory->issue($item->product, $quantity, $item->warehouse_id ?? $locked->warehouse_id, [
                        'reason' => "Devolución de compra {$locked->number}",
                        'reference_id' => $return->id,
                        'reference_type' => PurchaseReturn::class,
                        'movement_date' => $payload['return_date'],
                        'cost_source' => 'purchase_return',
                        'batch' => $item->batch_code,
                        'allow_expired' => true,
                    ]);
                }

                PurchaseReturnItem::query()->create([
                    'company_id' => $locked->company_id,
                    'purchase_return_id' => $return->id,
                    'purchase_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'warehouse_id' => $item->warehouse_id ?? $locked->warehouse_id,
                    'quantity' => (string) $quantity,
                    'unit_cost' => $item->unit_cost,
                    'total' => (string) $lineCredit,
                ]);
                $item->forceFill(['returned_quantity' => (string) BigDecimal::of((string) $item->returned_quantity)->plus($quantity)])->save();
            }

            $return->forceFill(['total' => (string) $credit])->save();
            $payable = $locked->payable()->lockForUpdate()->firstOrFail();
            $this->payables->applyCredit($payable, $credit);
            $fullyReturned = $locked->items()->get()->every(
                fn (PurchaseItem $item): bool => BigDecimal::of((string) $item->returned_quantity)->isEqualTo(BigDecimal::of((string) $item->quantity)),
            );
            $locked->forceFill(['status' => $fullyReturned ? 'returned' : 'partially_returned'])->save();

            return $locked->fresh($this->relations());
        });
    }

    public function relations(): array
    {
        return [
            'supplier.roles', 'warehouse', 'items.product.baseUnit', 'items.tax', 'items.warehouse',
            'attachments', 'returns.items', 'payable',
        ];
    }

    /** @return array{array<string, string>, list<array<string, mixed>>} */
    private function calculate(string $companyId, array $items): array
    {
        $taxes = Tax::query()->where('company_id', $companyId)
            ->whereIn('id', collect($items)->pluck('tax_id')->filter()->unique())->get()->keyBy('id');
        $products = Product::query()->where('company_id', $companyId)
            ->whereIn('id', collect($items)->pluck('product_id')->filter()->unique())->get()->keyBy('id');
        $subtotal = BigDecimal::zero()->toScale(2);
        $discountTotal = BigDecimal::zero()->toScale(2);
        $taxTotal = BigDecimal::zero()->toScale(2);
        $lines = [];

        foreach ($items as $index => $item) {
            /** @var Product|null $product */
            $product = isset($item['product_id']) ? $products->get((string) $item['product_id']) : null;
            if (isset($item['product_id']) && ! $product) {
                throw new RuntimeException('Uno de los productos no pertenece a la empresa.');
            }
            $quantity = $product
                ? $this->quantities->normalize($product, $item['quantity'])
                : BigDecimal::of((string) $item['quantity'])->toScale(ProductQuantityPolicy::SCALE, RoundingMode::Unnecessary);
            $unitCost = BigDecimal::of((string) $item['unit_cost'])->toScale(6, RoundingMode::HalfUp);
            $discount = $this->money($item['discount'] ?? '0');
            $gross = $quantity->multipliedBy($unitCost)->toScale(2, RoundingMode::HalfUp);
            if ($discount->isGreaterThan($gross)) {
                throw new RuntimeException('El descuento de una línea no puede superar su importe.');
            }
            $lineSubtotal = $gross->minus($discount)->toScale(2, RoundingMode::HalfUp);
            $taxId = $item['tax_id'] ?? null;
            $tax = $taxId ? $taxes->get($taxId) : null;
            if (($item['tax_id'] ?? null) && ! $tax) {
                throw new RuntimeException('Uno de los impuestos no pertenece a la empresa.');
            }
            $rate = $this->taxes->rate($tax?->percentage ?? 0);
            $lineTax = $this->taxes->exclusiveAmount($lineSubtotal, $rate);
            $lineTotal = $lineSubtotal->plus($lineTax)->toScale(2, RoundingMode::HalfUp);

            $subtotal = $subtotal->plus($lineSubtotal);
            $discountTotal = $discountTotal->plus($discount);
            $taxTotal = $taxTotal->plus($lineTax);
            $lines[] = [
                ...$item,
                'line_number' => $index + 1,
                'quantity' => (string) $quantity,
                'unit_cost' => (string) $unitCost,
                'discount' => (string) $discount,
                'tax_rate' => (string) $rate,
                'subtotal' => (string) $lineSubtotal,
                'tax_total' => (string) $lineTax,
                'total' => (string) $lineTotal,
            ];
        }

        return [[
            'subtotal' => (string) $subtotal,
            'discount_total' => (string) $discountTotal,
            'tax_total' => (string) $taxTotal,
            'total' => (string) $subtotal->plus($taxTotal)->toScale(2, RoundingMode::HalfUp),
        ], $lines];
    }

    private function replaceItems(Purchase $purchase, array $lines): void
    {
        foreach ($lines as $line) {
            $purchase->items()->create([
                'company_id' => $purchase->company_id,
                ...collect($line)->only([
                    'product_id', 'tax_id', 'warehouse_id', 'line_number', 'description', 'quantity',
                    'unit_cost', 'discount', 'tax_rate', 'subtotal', 'tax_total', 'total',
                    'batch_code', 'expires_on',
                ])->all(),
                'returned_quantity' => '0.000000',
            ]);
        }
    }

    private function rememberSupplierProducts(string $companyId, string $supplierId, array $lines): void
    {
        $productIds = collect($lines)->pluck('product_id')->filter()->unique()->values();
        foreach ($productIds as $productId) {
            DB::table('product_partner')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'company_id' => $companyId,
                'product_id' => $productId,
                'partner_id' => $supplierId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function assertSupplier(string $companyId, string $partnerId): void
    {
        if (! PartnerRole::query()->where('company_id', $companyId)->where('partner_id', $partnerId)
            ->where('role', 'supplier')->where('active', true)
            ->whereHas('partner', fn ($query) => $query->where('active', true))
            ->exists()) {
            throw new RuntimeException('El partner seleccionado no tiene el rol de proveedor activo.');
        }
    }

    private function money(mixed $amount): BigDecimal
    {
        return BigDecimal::of((string) $amount)->toScale(2, RoundingMode::HalfUp);
    }
}
