<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Inventory\InventoryIndexRequest;
use App\Http\Resources\InventoryResource;
use App\Models\Inventory;
use App\Models\Warehouse;
use App\Support\ApiResponse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

final class InventoryController extends Controller
{
    public function index(InventoryIndexRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = Inventory::query()
            ->with(['product:id,name,sku,barcode,base_unit_id,type,category_id,track_batches,track_expiration', 'product.baseUnit', 'product.category:id,name', 'warehouse:id,name'])
            ->when($filters['search'] ?? null, function (Builder $builder, string $search): void {
                $term = '%'.mb_strtolower(trim($search)).'%';
                $builder->whereHas('product', function (Builder $product) use ($term): void {
                    $product->whereRaw('LOWER(name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(sku, ?)) LIKE ?', ['', $term])
                        ->orWhereRaw('LOWER(COALESCE(barcode, ?)) LIKE ?', ['', $term]);
                });
            })
            ->when($filters['warehouse_id'] ?? null, fn (Builder $builder, string $warehouseId): Builder => $builder->where('warehouse_id', $warehouseId));

        $status = $filters['status'] ?? 'all';
        match ($status) {
            'available' => $query->whereRaw('(stock - reserved_stock) > 0'),
            'low' => $query->where('min_stock', '>', 0)->whereRaw('(stock - reserved_stock) <= min_stock'),
            'out' => $query->whereRaw('(stock - reserved_stock) <= 0'),
            default => null,
        };

        $summary = (clone $query)->toBase()->selectRaw(
            'COALESCE(SUM(stock), 0) AS stock, '
            .'COALESCE(SUM(reserved_stock), 0) AS reserved_stock, '
            .'COALESCE(SUM(CASE WHEN stock > reserved_stock THEN stock - reserved_stock ELSE 0 END), 0) AS available_stock, '
            .'COALESCE(SUM(inventory_value), 0) AS inventory_value, '
            .'COALESCE(SUM(CASE WHEN min_stock > 0 AND (stock - reserved_stock) <= min_stock THEN 1 ELSE 0 END), 0) AS low_stock_count, '
            .'COALESCE(SUM(CASE WHEN (stock - reserved_stock) <= 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count'
        )->first();

        $quantityGroups = (clone $query)
            ->with(['product:id,base_unit_id', 'product.baseUnit'])
            ->get(['id', 'product_id', 'stock', 'reserved_stock'])
            ->groupBy(fn (Inventory $inventory): string => ($inventory->product?->baseUnit?->dimension ?? 'count').'|'.($inventory->product?->baseUnit?->code ?? 'unit'))
            ->map(function ($rows): array {
                $unit = $rows->first()?->product?->baseUnit;
                $stock = BigDecimal::zero()->toScale(6);
                $reserved = BigDecimal::zero()->toScale(6);
                foreach ($rows as $row) {
                    $stock = $stock->plus((string) $row->stock);
                    $reserved = $reserved->plus((string) $row->reserved_stock);
                }

                return [
                    'unit_code' => $unit?->code ?? 'unit',
                    'unit_name' => $unit?->name ?? 'Unidad',
                    'unit_symbol' => $unit?->symbol ?? 'und',
                    'unit_dimension' => $unit?->dimension ?? 'count',
                    'unit_precision' => (int) ($unit?->decimal_precision ?? 0),
                    'stock' => (string) $stock,
                    'reserved_stock' => (string) $reserved,
                    'available_stock' => (string) $stock->minus($reserved),
                ];
            })->values()->all();

        $paginator = $query
            ->orderBy('product_id')
            ->orderBy('warehouse_id')
            ->paginate((int) ($filters['per_page'] ?? 25));

        $rows = InventoryResource::collection($paginator->getCollection())->resolve($request);
        $warehouses = Warehouse::query()->where('active', true)->orderBy('name')->get(['id', 'name']);

        return ApiResponse::success('Inventario obtenido con éxito', [
            'rows' => $rows,
            'summary' => [
                'stock' => (string) ($summary->stock ?? '0.000000'),
                'reserved_stock' => (string) ($summary->reserved_stock ?? '0.000000'),
                'available_stock' => (string) ($summary->available_stock ?? '0.000000'),
                'inventory_value' => (string) ($summary->inventory_value ?? '0.00'),
                'low_stock_count' => (int) ($summary->low_stock_count ?? 0),
                'out_of_stock_count' => (int) ($summary->out_of_stock_count ?? 0),
                'quantity_groups' => $quantityGroups,
            ],
            'warehouses' => $warehouses,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
