<?php

namespace App\support;

use App\Models\Category;
use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Document;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Sequence;
use App\Models\Tax;

class SerializedData
{
    public static function serializeCompany(Company $company): array
    {
        return [
            'id' => $company->id,
            'name' => $company->name,
            'trade_name' => $company->trade_name,
            'ruc' => $company->ruc,
            'email' => $company->email,
            'phone' => $company->phone,
            'address' => $company->address,
            'environment' => $company->environment,
            'allow_credit_sales' => (bool) $company->allow_credit_sales,
            'created_at' => optional($company->created_at)->toDateTimeString(),
            'updated_at' => optional($company->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializePartner(Partner $partner): array
    {
        $partner->loadMissing('roles');
        $roles = $partner->roles->where('active', true)->pluck('role')->values()->all();

        return [
            'id' => $partner->id,
            'company_id' => $partner->company_id,
            'type' => $partner->type,
            'roles' => $roles,
            'name' => $partner->name,
            'identification_type' => $partner->identification_type,
            'identification' => $partner->identification,
            'email' => $partner->email,
            'phone' => $partner->phone,
            'address' => $partner->address,
            'active' => (bool) $partner->active,
            'created_at' => optional($partner->created_at)->toDateTimeString(),
            'updated_at' => optional($partner->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeTax(Tax $tax): array
    {
        return [
            'id' => $tax->id,
            'company_id' => $tax->company_id,
            'name' => $tax->name,
            'percentage' => (float) $tax->percentage,
            'sri_code' => $tax->sri_code,
            'active' => (bool) $tax->active,
            'created_at' => optional($tax->created_at)->toDateTimeString(),
            'updated_at' => optional($tax->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'company_id' => $product->company_id,
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'type' => $product->type,
            'active' => (bool) $product->active,
            'default_discount_percent' => $product->default_discount_percent !== null
                ? (float) $product->default_discount_percent
                : null,
            'tax_id' => $product->tax_id,
            'tax_included' => (bool) $product->tax_included,
            'price' => $product->latestPrice?->price !== null ? (float) $product->latestPrice->price : null,
            'cost' => $product->latestCost?->cost !== null ? (float) $product->latestCost->cost : null,
            'currency' => $product->latestPrice?->currency,
            'created_at' => optional($product->created_at)->toDateTimeString(),
            'updated_at' => optional($product->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeSequence(Sequence $sequence): array
    {
        return [
            'id' => $sequence->id,
            'company_id' => $sequence->company_id,
            'document_type' => $sequence->document_type,
            'establishment' => $sequence->establishment,
            'emission_point' => $sequence->emission_point,
            'current_number' => (int) $sequence->current_number,
            'created_at' => optional($sequence->created_at)->toDateTimeString(),
            'updated_at' => optional($sequence->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeCertificate(DigitalCertificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'company_id' => $certificate->company_id,
            'alias' => $certificate->alias,
            'keystore_type' => $certificate->keystore_type,
            'full_chain' => (bool) $certificate->full_chain,
            'is_active' => (bool) $certificate->is_active,
            'expires_at' => optional($certificate->expires_at)->toDateString(),
            'created_at' => optional($certificate->created_at)->toDateTimeString(),
            'updated_at' => optional($certificate->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeCategory(Category $category): array
    {
        return [
            'id' => $category->id,
            'name' => $category->name,
            'company_id' => $category->company_id,
            'description' => $category->description,
            'active' => $category->active,
            'products_count' => $category->products_count ?? 0,
            'created_at' => optional($category->created_at)->toDateTimeString(),
            'updated_at' => optional($category->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeDocument(Document $document): array
    {
        return [
            'id' => $document->id,
            'company_id' => $document->company_id,
            'partner_id' => $document->partner_id,
            'payment_method_id' => $document->payment_method_id,
            'sale_condition' => $document->sale_condition ?? 'cash',
            'payment_term_id' => $document->payment_term_id,
            'is_final_consumer' => (bool) $document->is_final_consumer,
            'type' => $document->type,
            'number' => $document->number,
            'authorization_number' => data_get(
                $document->sri_response,
                'RespuestaAutorizacionComprobante.autorizaciones.autorizacion.numeroAutorizacion'
            ),
            'establishment' => $document->establishment,
            'emission_point' => $document->emission_point,
            'access_key' => $document->access_key,
            'status' => $document->status,
            'sri_status' => $document->sri_status,
            'discount_total' => (float) ($document->discount_total ?? 0),
            'subtotal' => (float) $document->subtotal,
            'tax_total' => (float) $document->tax_total,
            'total' => (float) $document->total,
            'currency' => $document->currency,
            'issue_date' => optional($document->issue_date)->toDateString(),
            'payment_terms_days' => (int) ($document->payment_terms_days ?? 0),
            'due_date' => optional($document->due_date)->toDateString(),
            'payment_schedule' => $document->payment_schedule,
            'paid_amount' => (float) ($document->paid_amount ?? 0),
            'balance' => (float) ($document->balance ?? $document->total),
            'payment_status' => $document->payment_status ?? 'unpaid',
            'sri_authorization_date' => optional($document->sri_authorization_date)->toDateTimeString(),
            'issued_at' => optional($document->issued_at)->toDateTimeString(),
            'inventory_applied_at' => optional($document->inventory_applied_at)->toDateTimeString(),
            'inventory_reversed_at' => optional($document->inventory_reversed_at)->toDateTimeString(),
            'issued_by' => $document->issued_by,
            'cancelled_at' => optional($document->cancelled_at)->toDateTimeString(),
            'cancelled_by' => $document->cancelled_by,
            'cancellation_reason' => $document->cancellation_reason,
            'has_issued_snapshot' => is_array($document->issued_snapshot),
            'sri_response' => $document->sri_response,
            'sri_process' => $document->relationLoaded('sriProcess') && $document->sriProcess ? [
                'state' => $document->sriProcess->state->value,
                'stage' => $document->sriProcess->stage,
                'attempts' => $document->sriProcess->attempts,
                'reception_accepted_at' => optional($document->sriProcess->reception_accepted_at)->toDateTimeString(),
                'next_attempt_at' => optional($document->sriProcess->next_attempt_at)->toDateTimeString(),
                'last_error' => $document->sriProcess->last_error,
                'started_at' => optional($document->sriProcess->started_at)->toDateTimeString(),
                'finished_at' => optional($document->sriProcess->finished_at)->toDateTimeString(),
            ] : null,
            'company' => $document->company ? [
                'id' => $document->company->id,
                'name' => $document->company->name,
                'ruc' => $document->company->ruc,
                'environment' => $document->company->environment,
            ] : null,
            'partner' => $document->partner ? [
                'id' => $document->partner->id,
                'name' => $document->partner->name,
                'email' => $document->partner->email,
                'address' => $document->partner->address,
                'identification_type' => $document->partner->identification_type,
                'identification' => $document->partner->identification,
            ] : null,
            'payment_method' => $document->paymentMethod ? [
                'id' => $document->paymentMethod->id,
                'name' => $document->paymentMethod->name,
                'sri_code' => $document->paymentMethod->sri_code,
            ] : null,
            'payment_term' => $document->paymentTerm ? [
                'id' => $document->paymentTerm->id,
                'name' => $document->paymentTerm->name,
                'days' => (int) $document->paymentTerm->days,
                'active' => (bool) $document->paymentTerm->active,
            ] : null,
            'items' => $document->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'description' => $item->description,
                'quantity' => (float) $item->quantity,
                'source_unit_price' => (float) ($item->source_unit_price ?? $item->unit_price),
                'source_discount' => (float) ($item->source_discount ?? $item->discount),
                'tax_included' => (bool) $item->tax_included,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount,
                'subtotal' => (float) $item->subtotal,
                'tax_rate' => (float) ($item->tax_rate ?? $item->tax?->percentage ?? 0),
                'tax_amount' => (float) ($item->tax_amount ?? 0),
                'total' => (float) ($item->total ?? $item->subtotal),
                'unit_cost_snapshot' => $item->unit_cost_snapshot !== null ? (float) $item->unit_cost_snapshot : null,
                'cost_total_snapshot' => $item->cost_total_snapshot !== null ? (float) $item->cost_total_snapshot : null,
                'cost_snapshot_source' => $item->cost_snapshot_source,
                'cost_snapshot_estimated' => (bool) $item->cost_snapshot_estimated,
                'cost_snapshot_at' => optional($item->cost_snapshot_at)->toDateTimeString(),
                'tax' => $item->tax ? [
                    'id' => $item->tax->id,
                    'name' => $item->tax->name,
                    'percentage' => (float) ($item->tax_rate ?? $item->tax->percentage),
                    'sri_code' => $item->tax->sri_code,
                ] : null,
            ])->values()->all(),
            'receivables' => $document->relationLoaded('receivables')
                ? $document->receivables->map(fn ($receivable) => [
                    'id' => $receivable->id,
                    'installment_number' => (int) $receivable->installment_number,
                    'due_date' => optional($receivable->due_date)->toDateString(),
                    'amount' => (float) $receivable->amount,
                    'paid_amount' => (float) $receivable->paid_amount,
                    'balance' => (float) $receivable->balance,
                    'status' => $receivable->status,
                ])->values()->all()
                : [],
            'created_at' => optional($document->created_at)->toDateTimeString(),
            'updated_at' => optional($document->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeInventoryData(Product $product): array
    {
        $inventoryRows = Inventory::query()
            ->with('warehouse:id,name')
            ->where('product_id', $product->id)
            ->get();

        $movements = InventoryMovement::query()
            ->with('warehouse:id,name')
            ->where('product_id', $product->id)
            ->latest('movement_date')
            ->latest()
            ->limit(10)
            ->get();

        $stock = (int) $inventoryRows->sum('stock');
        $reservedStock = (int) $inventoryRows->sum('reserved_stock');
        $inventoryValue = round((float) $inventoryRows->sum('inventory_value'), 2);
        $minStock = $inventoryRows->pluck('min_stock')->filter(fn ($value) => $value !== null)->min();

        return [
            'summary' => [
                'stock' => $stock,
                'reserved_stock' => $reservedStock,
                'available_stock' => max(0, $stock - $reservedStock),
                'min_stock' => $minStock !== null ? (int) $minStock : null,
                'average_unit_cost' => $stock > 0 ? round($inventoryValue / $stock, 6) : 0.0,
                'inventory_value' => $inventoryValue,
                'cost_is_estimated' => $inventoryRows->contains(fn (Inventory $row): bool => (bool) $row->cost_is_estimated),
                'rows' => $inventoryRows
                    ->map(fn (Inventory $inventory) => self::serializeInventory($inventory))
                    ->values(),
            ],
            'movements' => $movements
                ->map(fn (InventoryMovement $movement) => self::serializeInventoryMovement($movement))
                ->values(),
        ];
    }

    public static function serializeInventory(Inventory $inventory): array
    {
        return [
            'id' => $inventory->id,
            'product_id' => $inventory->product_id,
            'warehouse_id' => $inventory->warehouse_id,
            'warehouse_name' => $inventory->warehouse?->name ?? null,
            'stock' => (int) $inventory->stock,
            'reserved_stock' => (int) $inventory->reserved_stock,
            'available_stock' => max(0, (int) $inventory->stock - (int) $inventory->reserved_stock),
            'min_stock' => $inventory->min_stock !== null ? (int) $inventory->min_stock : null,
            'average_unit_cost' => (float) $inventory->average_unit_cost,
            'inventory_value' => (float) $inventory->inventory_value,
            'cost_is_estimated' => (bool) $inventory->cost_is_estimated,
            'cost_calculated_at' => optional($inventory->cost_calculated_at)->toDateTimeString(),
        ];
    }

    public static function serializeInventoryMovement(InventoryMovement $movement): array
    {
        return [
            'id' => $movement->id,
            'product_id' => $movement->product_id,
            'warehouse_id' => $movement->warehouse_id,
            'warehouse_name' => $movement->warehouse?->name ?? null,
            'type' => $movement->type,
            'quantity' => (float) $movement->quantity,
            'quantity_before' => $movement->quantity_before,
            'quantity_after' => $movement->quantity_after,
            'unit_cost' => $movement->unit_cost !== null ? (float) $movement->unit_cost : null,
            'cost_total' => $movement->cost_total !== null ? (float) $movement->cost_total : null,
            'cost_source' => $movement->cost_source,
            'cost_is_estimated' => (bool) $movement->cost_is_estimated,
            'batch' => $movement->batch,
            'reason' => $movement->reason,
            'reference_id' => $movement->reference_id,
            'reference_type' => $movement->reference_type,
            'movement_date' => optional($movement->movement_date)->toDateTimeString(),
            'created_at' => optional($movement->created_at)->toDateTimeString(),
            'updated_at' => optional($movement->updated_at)->toDateTimeString(),
        ];
    }
}
