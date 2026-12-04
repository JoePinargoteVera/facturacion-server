<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Reporting\ReportingPeriod;
use App\Models\Category;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\Partner;
use App\Models\Payable;
use App\Models\Payment;
use App\Models\PosRefund;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseReturn;
use App\Models\Receivable;
use App\Models\User;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class ReportingService
{
    /** @return array<string, mixed> */
    public function report(string $companyId, ReportingPeriod $period, array $filters, bool $includeFilterOptions = true): array
    {
        $current = $this->snapshot($companyId, $period->from, $period->to, $period, $filters);
        $previous = $this->snapshot($companyId, $period->previousFrom, $period->previousTo, $period, $filters);
        $position = $this->financialPosition($companyId, $period->to, $period, $filters);
        $previousPosition = $this->financialPosition($companyId, $period->previousTo, $period, $filters);
        $stock = $this->stockPosition($companyId, $period->to, $filters, $current['products']);
        $customers = $this->customerAnalytics($companyId, $period, $filters, $current['customers'], $position['customers']);
        $suppliers = $this->supplierAnalytics($companyId, $filters, $current['suppliers'], $position['suppliers']);

        $grossMargin = $this->percentage($current['gross_profit'], $current['net_revenue']);
        $previousGrossMargin = $this->percentage($previous['gross_profit'], $previous['net_revenue']);
        $operatingResult = $this->money($current['gross_profit'])->minus($this->money($current['expenses']));
        $previousOperatingResult = $this->money($previous['gross_profit'])->minus($this->money($previous['expenses']));

        return [
            'meta' => [
                'currency' => 'USD',
                'timezone' => $period->timezone,
                'period' => $period->current(),
                'previous_period' => $period->previous(),
                'generated_at' => CarbonImmutable::now($period->timezone)->toIso8601String(),
                'filters' => collect($filters)->except(['timezone'])->all(),
                'scope_notes' => [
                    'product_and_category' => 'Aplican a ventas, rentabilidad, compras y stock.',
                    'customer' => 'Aplica a ventas, cobros y cuentas por cobrar.',
                    'supplier' => 'Aplica a compras, gastos y cuentas por pagar.',
                    'payment_method' => 'Aplica a cobros y pagos realizados; no cambia el devengo.',
                    'user' => 'Emisor en ventas e incidencias; responsable del registro en cobros y gastos. No filtra compras, stock ni clientes registrados.',
                    'warehouse' => 'Aplica al almacén de la venta, a compras y a stock. No atribuye cobros a almacenes.',
                ],
            ],
            'summary' => [
                'sales' => $this->metric('Vendido', $current['sales'], $previous['sales'], 'financial', 'currency', 'Comprobantes autorizados; incluye impuestos y resta notas de crédito.'),
                'collected' => $this->metric('Cobrado', $current['collected'], $previous['collected'], 'financial', 'currency', 'Cobros recibidos menos reversos según fecha del movimiento.'),
                'receivables' => $this->metric('Por cobrar', $position['receivables'], $previousPosition['receivables'], 'financial', 'currency', 'Saldo reconstruido de cuotas emitidas hasta el cierre del período.'),
                'expenses' => $this->metric('Gastos', $current['expenses'], $previous['expenses'], 'operational', 'currency', 'Gastos operativos devengados y no anulados; no incluye compras de inventario.'),
                'payables' => $this->metric('Por pagar', $position['payables'], $previousPosition['payables'], 'financial', 'currency', 'Obligaciones de compras y gastos menos créditos y aplicaciones hasta el cierre.'),
                'net_revenue' => $this->metric('Ingreso neto', $current['net_revenue'], $previous['net_revenue'], 'management_estimate', 'currency', 'Subtotal autorizado sin impuestos y neto de notas de crédito.'),
                'cogs' => $this->metric('Costo de ventas', $current['cogs'], $previous['cogs'], 'management_estimate', 'currency', 'Costo congelado por línea de los productos vendidos.'),
                'gross_profit' => $this->metric('Margen bruto', $current['gross_profit'], $previous['gross_profit'], 'management_estimate', 'currency', 'Ingreso neto sin impuestos menos COGS congelado por línea.'),
                'operating_result' => $this->metric('Resultado operativo estimado', $operatingResult, $previousOperatingResult, 'management_estimate', 'currency', 'Margen bruto menos gastos operativos; no sustituye estados financieros formales.'),
                'gross_margin_percent' => $this->metric('Margen porcentual', $grossMargin, $previousGrossMargin, 'management_estimate', 'percent', 'Margen bruto dividido para ingreso neto sin impuestos.'),
                'sales_count' => $this->metric('Número de ventas', $current['sales_count'], $previous['sales_count'], 'operational', 'count', 'Facturas y notas de débito autorizadas del período.'),
                'average_ticket' => $this->metric('Ticket promedio', $current['average_ticket'], $previous['average_ticket'], 'operational', 'currency', 'Vendido dividido para el número de ventas.'),
                'tax' => $this->metric('Impuestos de ventas', $current['tax'], $previous['tax'], 'financial', 'currency', 'Impuesto registrado por línea, neto de notas de crédito; no es una declaración tributaria.'),
                'returns' => $this->metric('Notas de crédito', $current['returns'], $previous['returns'], 'financial', 'currency', 'Valor autorizado de notas de crédito; puede incluir ajustes además de devoluciones.'),
                'new_customers' => $this->metric('Clientes registrados', $current['new_customers'], $previous['new_customers'], 'operational', 'count', 'Clientes creados en el período; no equivale a primeras compras.'),
            ],
            'details' => $current['details'],
            'series' => array_values($current['series']),
            'rankings' => [
                'products' => $this->rankWithPrevious($current['products'], $previous['products'], 'revenue'),
                'sales_by_category' => $this->rankWithPrevious($current['sales_categories'], $previous['sales_categories'], 'revenue'),
                'sales_by_user' => $this->rankWithPrevious($current['users'], $previous['users'], 'revenue'),
                'customers' => $customers,
                'suppliers' => $suppliers,
                'expense_categories' => $this->rankWithPrevious($current['expense_categories'], $previous['expense_categories'], 'amount'),
            ],
            'attention' => [
                'low_stock' => $stock['low_stock'],
                'immobilized_stock' => $stock['immobilized_stock'],
                'inactive_customers' => array_values(array_filter($customers, fn (array $row): bool => $row['inactive'])),
                'overdue_receivables' => $position['overdue_receivables'],
                'overdue_payables' => $position['overdue_payables'],
                'pending_documents' => $this->pendingDocuments($companyId, $period, $filters),
            ],
            'filter_options' => $includeFilterOptions ? $this->filterOptions($companyId) : [],
            'data_quality' => [
                'estimated_cogs_lines' => $current['estimated_cogs_lines'],
                'profitability_is_estimate' => true,
                'formal_accounting' => false,
                'note' => 'Rentabilidad y resultado operativo son aproximaciones gerenciales basadas en snapshots de costo; no incluyen asientos contables, depreciaciones ni impuestos a la renta.',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function dashboard(string $companyId, ReportingPeriod $period, array $filters): array
    {
        $report = $this->report($companyId, $period, $filters, false);
        $chartFilters = array_merge($filters, [
            'from' => $period->to->subDays(6)->toDateString(),
            'to' => $period->to->toDateString(),
            'comparison' => 'previous',
        ]);
        $chartPeriod = ReportingPeriod::fromFilters($chartFilters);
        $chartSnapshot = $this->snapshot($companyId, $chartPeriod->from, $chartPeriod->to, $chartPeriod, $chartFilters);
        $operation = $this->posOperation($companyId, $period->from, $period->to, $period);
        $previous = $this->posOperation($companyId, $period->previousFrom, $period->previousTo, $period);

        return [
            'operation' => [
                'sales' => $this->metric('Ventas POS realizadas', $operation['sales'], $previous['sales'], 'operational', 'currency', 'Ventas completadas en caja, aunque su autorización SRI siga en proceso. Antes de devoluciones.'),
                'count' => $this->metric('Ventas POS', $operation['count'], $previous['count'], 'operational', 'count', 'Operaciones completadas; excluye suspendidas, borradores y canceladas.'),
                'refunds' => $this->metric('Devoluciones POS', $operation['refunds'], $previous['refunds'], 'operational', 'currency', 'Devoluciones procesadas por fecha de devolución. No se suman a notas de crédito para evitar duplicarlas.'),
                'products' => $operation['products'],
            ],
            'meta' => $report['meta'],
            'summary' => $report['summary'],
            'details' => $report['details'],
            'series' => $report['series'],
            'chart_data' => [
                'period' => $chartPeriod->current(),
                'series' => array_values($chartSnapshot['series']),
                'sales_by_category' => $chartSnapshot['sales_categories'],
            ],
            'highlights' => [
                'products' => array_slice($report['rankings']['products'], 0, 5),
                'customers' => array_slice($report['rankings']['customers'], 0, 5),
                'expense_categories' => array_slice($report['rankings']['expense_categories'], 0, 5),
                'users' => array_slice($report['rankings']['sales_by_user'], 0, 5),
                'payment_methods' => collect($report['details']['customer_payments'])
                    ->groupBy('method')->map(fn (Collection $rows, string $method): array => [
                        'method' => $method, 'amount' => round((float) $rows->sum('amount'), 2), 'customers' => $rows->pluck('customer_id')->filter()->unique()->count(),
                    ])->sortByDesc('amount')->take(5)->values()->all(),
            ],
            'attention' => [
                'low_stock' => array_slice($report['attention']['low_stock'], 0, 8),
                'inactive_customers' => array_slice($report['attention']['inactive_customers'], 0, 8),
                'overdue_receivables' => $report['attention']['overdue_receivables'],
                'overdue_payables' => $report['attention']['overdue_payables'],
                'pending_documents' => $report['attention']['pending_documents'],
            ],
            'data_quality' => $report['data_quality'],
        ];
    }

    /** Operational checkout activity is distinct from authorized fiscal revenue. */
    private function posOperation(string $companyId, CarbonImmutable $from, CarbonImmutable $to, ReportingPeriod $period): array
    {
        $documents = Document::query()->where('company_id', $companyId)
            ->where('is_pos', true)->where('pos_status', 'completed')->where('status', '!=', 'cancelled')
            ->whereBetween('issued_at', [$period->databaseStart($from), $period->databaseEnd($to)])
            ->with('items.product:id,name')->get();
        $products = [];
        $sales = $this->zero();
        foreach ($documents as $document) {
            $sales = $sales->plus($this->money($document->total));
            foreach ($document->items as $item) {
                $key = (string) $item->product_id;
                $products[$key] ??= ['id' => $key, 'name' => $item->product?->name ?? $item->description, 'amount' => $this->zero()];
                $this->add($products[$key], 'amount', $item->subtotal);
            }
        }

        return [
            'sales' => $sales,
            'count' => $documents->count(),
            'refunds' => PosRefund::query()->where('company_id', $companyId)
                ->whereBetween('processed_at', [$period->databaseStart($from), $period->databaseEnd($to)])->sum('total'),
            'products' => array_slice($this->normalizeRows($products, 'amount'), 0, 5),
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(
        string $companyId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ReportingPeriod $period,
        array $filters,
    ): array {
        $series = $this->emptySeries($from, $to);
        $products = [];
        $salesCategories = [];
        $customers = [];
        $users = [];
        $expenseCategories = [];
        $suppliers = [];
        $sales = $this->zero();
        $netRevenue = $this->zero();
        $cogs = $this->zero();
        $expensesTotal = $this->zero();
        $salesCount = 0;
        $estimatedCogsLines = 0;
        $taxTotal = $this->zero();
        $returnsTotal = $this->zero();
        $productHistory = [];
        $expenseHistory = [];
        $expensesBySupplier = [];
        $paymentsByCustomer = [];
        $taxes = [];

        $itemFilter = function ($query) use ($filters): void {
            $query
                ->when($filters['product_id'] ?? null, fn ($builder, string $id) => $builder->where('product_id', $id))
                ->when($filters['product_category_id'] ?? null, fn ($builder, string $id) => $builder->whereHas('product', fn ($product) => $product->where('category_id', $id)));
        };

        $documents = Document::query()
            ->where('company_id', $companyId)
            ->where('status', 'authorized')
            ->whereIn('type', ['invoice', 'credit_note', 'debit_note'])
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->when($filters['customer_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->when($filters['user_id'] ?? null, fn (Builder $query, string $id) => $query->where('issued_by', $id))
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, string $id) => $query->where('warehouse_id', $id))
            ->when(($filters['product_id'] ?? null) || ($filters['product_category_id'] ?? null), fn (Builder $query) => $query->whereHas('items', $itemFilter))
            ->with([
                'items' => $itemFilter,
                'items.product:id,company_id,name,sku,category_id,type,base_unit_id',
                'items.product.category:id,name',
                'items.product.baseUnit',
                'partner:id,name,identification',
            ])->get();

        $issuerNames = User::query()->where('company_id', $companyId)
            ->whereIn('id', $documents->pluck('issued_by')->filter()->unique())
            ->pluck('name', 'id');

        foreach ($documents as $document) {
            $sign = $document->type === 'credit_note' ? -1 : 1;
            $documentTotal = $this->zero();
            $documentRevenue = $this->zero();
            $documentCogs = $this->zero();
            foreach ($document->items as $item) {
                $lineTotal = $this->signed($item->total ?? $item->subtotal, $sign);
                $lineRevenue = $this->signed($item->subtotal, $sign);
                $lineCogs = $this->signed($item->cost_total_snapshot ?? 0, $sign);
                $lineTax = $this->signed($item->tax_amount ?? 0, $sign);
                $taxTotal = $taxTotal->plus($lineTax);
                $taxKey = (string) $item->tax_rate;
                $taxes[$taxKey] ??= ['rate' => $taxKey, 'base' => $this->zero(), 'amount' => $this->zero()];
                $this->add($taxes[$taxKey], 'base', $lineRevenue);
                $this->add($taxes[$taxKey], 'amount', $lineTax);
                if ($filters['product_id'] ?? null) {
                    $key = $document->issue_date->toDateString();
                    // Price/cost history uses sales only: a credit note is not a new sale price.
                    if ($sign > 0) {
                        $productHistory[$key] ??= ['date' => $key, 'units' => $this->zero(), 'revenue' => $this->zero(), 'cost' => $this->zero()];
                        $this->add($productHistory[$key], 'units', $item->quantity, 6);
                        $this->add($productHistory[$key], 'revenue', $lineRevenue);
                        $this->add($productHistory[$key], 'cost', $lineCogs);
                    }
                }
                if ($sign < 0) {
                    $returnsTotal = $returnsTotal->minus($lineTotal);
                }
                $documentTotal = $documentTotal->plus($lineTotal);
                $documentRevenue = $documentRevenue->plus($lineRevenue);
                $documentCogs = $documentCogs->plus($lineCogs);
                if ($item->cost_snapshot_estimated) {
                    $estimatedCogsLines++;
                }
                if ($item->product) {
                    $key = (string) $item->product_id;
                    $products[$key] ??= $this->salesBucket([
                        'id' => $key,
                        'name' => $item->product->name,
                        'sku' => $item->product->sku,
                        'category' => $item->product->category?->name ?? 'Sin categoría',
                        ...$this->unitIdentity($item->product),
                    ]);
                    $this->add($products[$key], 'units', $this->signed($item->quantity, $sign), 6);
                    $this->add($products[$key], 'revenue', $lineRevenue);
                    $this->add($products[$key], 'sales', $lineTotal);
                    $this->add($products[$key], 'cogs', $lineCogs);
                    $this->add($products[$key], 'discounts', $this->signed($item->discount ?? 0, $sign));
                    if ($sign < 0) {
                        $this->add($products[$key], 'returns', $lineTotal->negated());
                    }
                    $products[$key]['last_sale_date'] = max((string) ($products[$key]['last_sale_date'] ?? ''), $document->issue_date->toDateString());
                }

                $unit = $item->product?->baseUnit;
                $dimension = $unit?->dimension ?? 'unit';
                $unitCode = $unit?->code ?? 'unit';
                $categoryKey = (string) ($item->product?->category_id ?? 'uncategorized').'|'.$dimension.'|'.$unitCode;
                $salesCategories[$categoryKey] ??= $this->salesBucket([
                    'id' => $categoryKey,
                    'category_id' => $item->product?->category_id,
                    'name' => $item->product?->category?->name ?? 'Sin categoría',
                    'unit_dimension' => $dimension,
                    'unit_code' => $unitCode,
                    'unit_symbol' => $unit?->symbol ?? 'u',
                    'unit_name' => $unit?->name ?? 'Unidad',
                ]);
                $this->add($salesCategories[$categoryKey], 'units', $this->signed($item->quantity, $sign), 6);
                $this->add($salesCategories[$categoryKey], 'revenue', $lineRevenue);
                $this->add($salesCategories[$categoryKey], 'sales', $lineTotal);
                $this->add($salesCategories[$categoryKey], 'cogs', $lineCogs);
            }

            $sales = $sales->plus($documentTotal);
            $netRevenue = $netRevenue->plus($documentRevenue);
            $cogs = $cogs->plus($documentCogs);
            if ($sign > 0) {
                $salesCount++;
            }
            $date = $document->issue_date->toDateString();
            $this->add($series[$date], 'sales', $documentTotal);
            $this->add($series[$date], 'net_revenue', $documentRevenue);
            $this->add($series[$date], 'cogs', $documentCogs);

            $customerKey = (string) ($document->partner_id ?? 'final-consumer');
            $customers[$customerKey] ??= $this->salesBucket([
                'id' => $document->partner_id,
                'name' => $document->partner?->name ?? 'Consumidor final',
            ]);
            $this->add($customers[$customerKey], 'revenue', $documentTotal);
            $customers[$customerKey]['sales_count'] += $sign > 0 ? 1 : 0;
            $customers[$customerKey]['last_purchase_date'] = max((string) ($customers[$customerKey]['last_purchase_date'] ?? ''), $date);

            $userKey = (string) ($document->issued_by ?? 'unassigned');
            $users[$userKey] ??= $this->salesBucket([
                'id' => $document->issued_by,
                'name' => $issuerNames->get($document->issued_by, 'Sin usuario asignado'),
            ]);
            $this->add($users[$userKey], 'revenue', $documentTotal);
            $users[$userKey]['sales_count'] += $sign > 0 ? 1 : 0;
        }

        $collected = $this->paymentFlow($companyId, 'inbound', $from, $to, $period, $filters, $series, $paymentsByCustomer);

        $expenses = Expense::query()->where('company_id', $companyId)
            ->where('status', '!=', 'cancelled')
            ->whereDate('expense_date', '>=', $from->toDateString())
            ->whereDate('expense_date', '<=', $to->toDateString())
            ->when($filters['expense_category_id'] ?? null, fn (Builder $query, string $id) => $query->where('expense_category_id', $id))
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->when(
                $filters['user_id'] ?? null,
                fn (Builder $query, string $id) => $query->whereHas(
                    'payments',
                    fn (Builder $payments) => $payments->where('created_by', $id),
                ),
            )
            ->with(['category:id,name', 'partner:id,name'])
            ->get();
        foreach ($expenses as $expense) {
            $amount = $this->money($expense->total);
            $expenseHistory[] = ['id' => $expense->id, 'date' => $expense->expense_date->toDateString(), 'supplier' => $expense->partner?->name ?? 'Sin proveedor', 'category' => $expense->category?->name ?? 'Sin categoría', 'description' => $expense->description, 'amount' => (float) $expense->total];
            $supplierKey = (string) ($expense->partner_id ?? 'unassigned');
            $expensesBySupplier[$supplierKey] ??= ['id' => $expense->partner_id, 'name' => $expense->partner?->name ?? 'Sin proveedor', 'amount' => $this->zero(), 'count' => 0];
            $this->add($expensesBySupplier[$supplierKey], 'amount', $amount);
            $expensesBySupplier[$supplierKey]['count']++;
            $expensesTotal = $expensesTotal->plus($amount);
            $date = $expense->expense_date->toDateString();
            $this->add($series[$date], 'expenses', $amount);
            $categoryKey = (string) $expense->expense_category_id;
            $expenseCategories[$categoryKey] ??= [
                'id' => $expense->expense_category_id,
                'name' => $expense->category?->name ?? 'Sin categoría',
                'amount' => $this->zero(),
                'count' => 0,
            ];
            $this->add($expenseCategories[$categoryKey], 'amount', $amount);
            $expenseCategories[$categoryKey]['count']++;
        }

        $this->purchaseFlow($companyId, $from, $to, $period, $filters, $suppliers);

        foreach ($series as &$point) {
            $point['gross_profit'] = $this->money($point['net_revenue'])->minus($this->money($point['cogs']));
            $point = $this->normalize($point);
        }
        unset($point);

        $grossProfit = $netRevenue->minus($cogs);
        ksort($productHistory);
        foreach ($productHistory as &$point) {
            $quantity = BigDecimal::of($point['units']);
            $point['price'] = $quantity->isZero() ? 0 : BigDecimal::of($point['revenue'])->dividedBy($quantity, 6, RoundingMode::HalfUp)->toFloat();
            $point['unit_cost'] = $quantity->isZero() ? 0 : BigDecimal::of($point['cost'])->dividedBy($quantity, 6, RoundingMode::HalfUp)->toFloat();
            $point = $this->normalize($point);
        }
        unset($point);

        return [
            'sales' => $sales,
            'tax' => $taxTotal,
            'returns' => $returnsTotal,
            'new_customers' => Partner::query()->where('company_id', $companyId)
                ->whereHas('roles', fn (Builder $query) => $query->where('role', 'customer')->where('active', true))
                ->whereBetween('created_at', [$period->databaseStart($from), $period->databaseEnd($to)])
                ->when($filters['customer_id'] ?? null, fn (Builder $query, string $id) => $query->whereKey($id))->count(),
            'details' => [
                'taxes' => array_values(array_map($this->normalize(...), $taxes)),
                'product_history' => array_values($productHistory),
                'expense_history' => $expenseHistory,
                'expenses_by_supplier' => $this->normalizeRows($expensesBySupplier, 'amount'),
                'customer_payments' => array_values(array_map($this->normalize(...), $paymentsByCustomer)),
            ],
            'net_revenue' => $netRevenue,
            'cogs' => $cogs,
            'gross_profit' => $grossProfit,
            'expenses' => $expensesTotal,
            'collected' => $collected,
            'sales_count' => $salesCount,
            'average_ticket' => $salesCount > 0 ? $sales->dividedBy($salesCount, 2, RoundingMode::HalfUp) : $this->zero(),
            'series' => $series,
            'products' => $this->finalizeSalesBuckets($products),
            'sales_categories' => $this->finalizeSalesBuckets($salesCategories),
            'customers' => $this->finalizeSalesBuckets($customers),
            'users' => $this->finalizeSalesBuckets($users),
            'expense_categories' => $this->normalizeRows($expenseCategories, 'amount'),
            'suppliers' => $this->normalizeRows($suppliers, 'purchases'),
            'estimated_cogs_lines' => $estimatedCogsLines,
        ];
    }

    private function paymentFlow(
        string $companyId,
        string $direction,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ReportingPeriod $period,
        array $filters,
        array &$series,
        array &$breakdown = [],
    ): BigDecimal {
        $total = $this->zero();
        $payments = Payment::query()->where('company_id', $companyId)
            ->where('direction', $direction)
            ->whereBetween('payment_date', [$period->databaseStart($from), $period->databaseEnd($to)])
            ->when($filters['payment_method'] ?? null, fn (Builder $query, string $method) => $query->where('method', $method))
            ->when($filters['user_id'] ?? null, fn (Builder $query, string $id) => $query->where('created_by', $id))
            ->when(
                $direction === 'inbound' ? ($filters['customer_id'] ?? null) : ($filters['supplier_id'] ?? null),
                fn (Builder $query, string $id) => $query->where('partner_id', $id),
            )
            ->with('partner:id,name')->get(['partner_id', 'method', 'amount', 'entry_type', 'payment_date']);

        foreach ($payments as $payment) {
            $amount = $this->signed($payment->amount, $payment->entry_type === 'reversal' ? -1 : 1);
            $total = $total->plus($amount);
            $key = $payment->partner_id.'|'.$payment->method;
            $breakdown[$key] ??= ['customer_id' => $payment->partner_id, 'customer' => $payment->partner?->name ?? 'Consumidor final', 'method' => $payment->method, 'amount' => $this->zero()];
            $this->add($breakdown[$key], 'amount', $amount);
            if ($direction === 'inbound') {
                $date = $payment->payment_date->setTimezone($period->timezone)->toDateString();
                if (isset($series[$date])) {
                    $this->add($series[$date], 'collected', $amount);
                }
            }
        }

        return $total;
    }

    private function purchaseFlow(
        string $companyId,
        CarbonImmutable $from,
        CarbonImmutable $to,
        ReportingPeriod $period,
        array $filters,
        array &$suppliers,
    ): void {
        $itemFilter = function ($query) use ($filters): void {
            $query
                ->when($filters['product_id'] ?? null, fn ($builder, string $id) => $builder->where('product_id', $id))
                ->when($filters['product_category_id'] ?? null, fn ($builder, string $id) => $builder->whereHas('product', fn ($product) => $product->where('category_id', $id)))
                ->when($filters['warehouse_id'] ?? null, fn ($builder, string $id) => $builder->where('warehouse_id', $id));
        };
        $purchases = Purchase::query()->where('company_id', $companyId)
            ->whereIn('status', ['received', 'partially_returned', 'returned'])
            ->whereDate('issue_date', '>=', $from->toDateString())
            ->whereDate('issue_date', '<=', $to->toDateString())
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->where('supplier_id', $id))
            ->when(($filters['product_id'] ?? null) || ($filters['product_category_id'] ?? null) || ($filters['warehouse_id'] ?? null), fn (Builder $query) => $query->whereHas('items', $itemFilter))
            ->with(['items' => $itemFilter, 'supplier:id,name'])
            ->get();

        foreach ($purchases as $purchase) {
            $key = (string) $purchase->supplier_id;
            $suppliers[$key] ??= [
                'id' => $purchase->supplier_id,
                'name' => $purchase->supplier?->name ?? 'Proveedor',
                'purchases' => $this->zero(),
                'paid' => $this->zero(),
                'purchase_count' => 0,
            ];
            $amount = $purchase->items->reduce(
                fn (BigDecimal $carry, $item): BigDecimal => $carry->plus($this->money($item->total)),
                $this->zero(),
            );
            $this->add($suppliers[$key], 'purchases', $amount);
            $suppliers[$key]['purchase_count']++;
        }

        $returnItemFilter = function ($query) use ($filters): void {
            $query
                ->when($filters['product_id'] ?? null, fn ($builder, string $id) => $builder->where('product_id', $id))
                ->when($filters['product_category_id'] ?? null, fn ($builder, string $id) => $builder->whereHas('product', fn ($product) => $product->where('category_id', $id)))
                ->when($filters['warehouse_id'] ?? null, fn ($builder, string $id) => $builder->where('warehouse_id', $id));
        };
        $returns = PurchaseReturn::query()->where('company_id', $companyId)
            ->whereDate('return_date', '>=', $from->toDateString())
            ->whereDate('return_date', '<=', $to->toDateString())
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->whereHas('purchase', fn (Builder $purchase) => $purchase->where('supplier_id', $id)))
            ->when(($filters['product_id'] ?? null) || ($filters['product_category_id'] ?? null) || ($filters['warehouse_id'] ?? null), fn (Builder $query) => $query->whereHas('items', $returnItemFilter))
            ->with(['items' => $returnItemFilter, 'purchase.supplier:id,name'])
            ->get();
        foreach ($returns as $return) {
            $key = (string) $return->purchase->supplier_id;
            $suppliers[$key] ??= [
                'id' => $return->purchase->supplier_id,
                'name' => $return->purchase->supplier?->name ?? 'Proveedor',
                'purchases' => $this->zero(),
                'paid' => $this->zero(),
                'purchase_count' => 0,
            ];
            $credit = $return->items->reduce(
                fn (BigDecimal $carry, $item): BigDecimal => $carry->plus($this->money($item->total)),
                $this->zero(),
            );
            $this->add($suppliers[$key], 'purchases', $credit->negated());
        }

        $payments = Payment::query()->where('company_id', $companyId)
            ->where('direction', 'outbound')
            ->whereBetween('payment_date', [$period->databaseStart($from), $period->databaseEnd($to)])
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->when($filters['payment_method'] ?? null, fn (Builder $query, string $method) => $query->where('method', $method))
            ->when($filters['user_id'] ?? null, fn (Builder $query, string $id) => $query->where('created_by', $id))
            ->with('partner:id,name')
            ->get();
        foreach ($payments as $payment) {
            $key = (string) $payment->partner_id;
            $suppliers[$key] ??= [
                'id' => $payment->partner_id,
                'name' => $payment->partner?->name ?? 'Proveedor',
                'purchases' => $this->zero(),
                'paid' => $this->zero(),
                'purchase_count' => 0,
            ];
            $this->add($suppliers[$key], 'paid', $this->signed($payment->amount, $payment->entry_type === 'reversal' ? -1 : 1));
        }
    }

    /** @return array<string, mixed> */
    private function financialPosition(
        string $companyId,
        CarbonImmutable $asOf,
        ReportingPeriod $period,
        array $filters,
    ): array {
        $end = $period->databaseEnd($asOf);
        $receivableTotal = $this->zero();
        $payableTotal = $this->zero();
        $customers = [];
        $suppliers = [];
        $overdueReceivables = [];
        $overduePayables = [];

        $receivables = Receivable::query()->where('company_id', $companyId)
            ->whereHas('document', fn (Builder $query) => $query
                ->where('status', 'authorized')
                ->whereDate('issue_date', '<=', $asOf->toDateString()))
            ->when($filters['customer_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->with(['partner:id,name', 'document:id,company_id,number,issue_date,currency', 'allocations.payment', 'creditSettlements'])
            ->get();
        foreach ($receivables as $receivable) {
            $creditedAtEnd = $receivable->creditSettlements
                ->filter(fn ($row) => $row->processed_at->lessThanOrEqualTo($end))
                ->reduce(fn (BigDecimal $total, $row) => $total->plus((string) $row->amount), $this->zero());
            $balance = $this->balanceAt($receivable->amount, $creditedAtEnd, $receivable->allocations, $end);
            if (! $balance->isPositive()) {
                continue;
            }
            $receivableTotal = $receivableTotal->plus($balance);
            $key = (string) $receivable->partner_id;
            $customers[$key] ??= [
                'id' => $receivable->partner_id,
                'name' => $receivable->partner?->name ?? 'Cliente',
                'outstanding' => $this->zero(),
                'overdue' => $this->zero(),
            ];
            $this->add($customers[$key], 'outstanding', $balance);
            $isOverdue = $receivable->due_date->isBefore($asOf);
            if ($isOverdue) {
                $this->add($customers[$key], 'overdue', $balance);
                $overdueReceivables[] = [
                    'id' => $receivable->id,
                    'document_number' => $receivable->document?->number,
                    'partner_id' => $receivable->partner_id,
                    'partner_name' => $receivable->partner?->name ?? 'Cliente',
                    'due_date' => $receivable->due_date->toDateString(),
                    'days_overdue' => $receivable->due_date->diffInDays($asOf),
                    'balance' => $this->number($balance),
                ];
            }
        }

        $payables = Payable::query()->where('company_id', $companyId)
            ->where(function (Builder $query) use ($asOf): void {
                $query->whereHas('purchase', fn (Builder $purchase) => $purchase->whereDate('issue_date', '<=', $asOf->toDateString()))
                    ->orWhereHas('expense', fn (Builder $expense) => $expense->whereDate('expense_date', '<=', $asOf->toDateString()));
            })
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->with(['partner:id,name', 'purchase:id,company_id,number,issue_date', 'expense:id,company_id,reference_number,description,expense_date', 'allocations.payment'])
            ->get();
        foreach ($payables as $payable) {
            $balance = $this->balanceAt($payable->amount, $payable->credit_amount, $payable->allocations, $end);
            if (! $balance->isPositive()) {
                continue;
            }
            $payableTotal = $payableTotal->plus($balance);
            $key = (string) $payable->partner_id;
            $suppliers[$key] ??= [
                'id' => $payable->partner_id,
                'name' => $payable->partner?->name ?? 'Proveedor',
                'outstanding' => $this->zero(),
                'overdue' => $this->zero(),
            ];
            $this->add($suppliers[$key], 'outstanding', $balance);
            $isOverdue = $payable->due_date->isBefore($asOf);
            if ($isOverdue) {
                $this->add($suppliers[$key], 'overdue', $balance);
                $overduePayables[] = [
                    'id' => $payable->id,
                    'source' => $payable->purchase_id ? 'purchase' : 'expense',
                    'source_number' => $payable->purchase?->number ?? $payable->expense?->reference_number ?? $payable->expense?->description,
                    'partner_id' => $payable->partner_id,
                    'partner_name' => $payable->partner?->name ?? 'Proveedor',
                    'due_date' => $payable->due_date->toDateString(),
                    'days_overdue' => $payable->due_date->diffInDays($asOf),
                    'balance' => $this->number($balance),
                ];
            }
        }

        usort($overdueReceivables, fn (array $a, array $b): int => $b['balance'] <=> $a['balance']);
        usort($overduePayables, fn (array $a, array $b): int => $b['balance'] <=> $a['balance']);

        return [
            'receivables' => $receivableTotal,
            'payables' => $payableTotal,
            'customers' => $this->normalizeRows($customers, 'outstanding'),
            'suppliers' => $this->normalizeRows($suppliers, 'outstanding'),
            'overdue_receivables' => array_slice($overdueReceivables, 0, 25),
            'overdue_payables' => array_slice($overduePayables, 0, 25),
        ];
    }

    private function balanceAt(mixed $amount, mixed $credit, Collection $allocations, CarbonImmutable $end): BigDecimal
    {
        $balance = $this->money($amount)->minus($this->money($credit));
        foreach ($allocations as $allocation) {
            if (! $allocation->payment || $allocation->payment->payment_date->isAfter($end)) {
                continue;
            }
            $allocated = $this->money($allocation->amount);
            $balance = $allocation->entry_type === 'reversal'
                ? $balance->plus($allocated)
                : $balance->minus($allocated);
        }

        return $balance->isNegative() ? $this->zero() : $balance->toScale(2, RoundingMode::HalfUp);
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function stockPosition(string $companyId, CarbonImmutable $asOf, array $filters, array $periodProducts): array
    {
        $lastSales = [];
        $lastSales = DocumentItem::query()
            ->join('documents', 'documents.id', '=', 'document_items.document_id')
            ->where('document_items.company_id', $companyId)
            ->where('documents.company_id', $companyId)
            ->where('documents.status', 'authorized')
            ->whereIn('documents.type', ['invoice', 'debit_note'])
            ->where('documents.issue_date', '<=', $asOf->toDateString())
            ->whereNotNull('document_items.product_id')
            ->groupBy('document_items.product_id')
            ->selectRaw('document_items.product_id, MAX(documents.issue_date) as last_sale_date')
            ->pluck('last_sale_date', 'document_items.product_id')
            ->all();

        $inventories = Inventory::query()->where('company_id', $companyId)
            ->when($filters['warehouse_id'] ?? null, fn (Builder $query, string $id) => $query->where('warehouse_id', $id))
            ->when($filters['product_id'] ?? null, fn (Builder $query, string $id) => $query->where('product_id', $id))
            ->when($filters['product_category_id'] ?? null, fn (Builder $query, string $id) => $query->whereHas('product', fn (Builder $product) => $product->where('category_id', $id)))
            ->with(['product:id,company_id,name,sku,category_id,type,base_unit_id', 'product.baseUnit', 'warehouse:id,name'])
            ->get();
        $lowStock = [];
        $stockByProduct = [];
        foreach ($inventories as $inventory) {
            $stock = BigDecimal::of((string) $inventory->stock)->toScale(6);
            $reserved = BigDecimal::of((string) $inventory->reserved_stock)->toScale(6);
            $available = $stock->minus($reserved);
            $minimum = BigDecimal::of((string) ($inventory->min_stock ?? 0))->toScale(6);
            if ($minimum->isPositive() && $available->isLessThanOrEqualTo($minimum)) {
                $lowStock[] = [
                    'product_id' => $inventory->product_id,
                    'product_name' => $inventory->product?->name ?? 'Producto',
                    'sku' => $inventory->product?->sku,
                    'warehouse_id' => $inventory->warehouse_id,
                    'warehouse_name' => $inventory->warehouse?->name,
                    'stock' => (string) $stock,
                    'reserved_stock' => (string) $reserved,
                    'available_stock' => (string) $available,
                    'min_stock' => (string) $minimum,
                    ...$this->unitIdentity($inventory->product),
                ];
            }
            $stockByProduct[$inventory->product_id] = ($stockByProduct[$inventory->product_id] ?? BigDecimal::zero()->toScale(6))->plus($stock);
        }
        usort($lowStock, fn (array $a, array $b): int => BigDecimal::of($a['available_stock'])->compareTo($b['available_stock']));

        $periodProductMap = collect($periodProducts)->keyBy(fn (array $row) => (string) $row['id']);
        $threshold = $asOf->subDays((int) ($filters['inactive_days'] ?? 60));
        $immobilized = [];
        foreach ($stockByProduct as $productId => $stock) {
            $lastSale = $lastSales[$productId] ?? null;
            if (! $stock->isPositive() || ($lastSale && ! CarbonImmutable::parse($lastSale)->isBefore($threshold))) {
                continue;
            }
            $inventory = $inventories->firstWhere('product_id', $productId);
            $immobilized[] = [
                'product_id' => $productId,
                'product_name' => $inventory?->product?->name ?? 'Producto',
                'sku' => $inventory?->product?->sku,
                'stock' => (string) $stock,
                ...$this->unitIdentity($inventory?->product),
                'last_sale_date' => $lastSale,
                'period_revenue' => (float) ($periodProductMap->get((string) $productId)['revenue'] ?? 0),
                'reason' => $lastSale ? 'Sin ventas recientes' : 'Sin ventas históricas',
            ];
        }

        return ['low_stock' => $lowStock, 'immobilized_stock' => $immobilized];
    }

    /** @return array{unit_id: ?string, unit_code: string, unit_name: string, unit_symbol: string, unit_dimension: string, unit_precision: int} */
    private function unitIdentity(?Product $product): array
    {
        $unit = $product?->baseUnit;

        return [
            'unit_id' => $unit?->id,
            'unit_code' => $unit?->code ?? 'unit',
            'unit_name' => $unit?->name ?? 'Unidad',
            'unit_symbol' => $unit?->symbol ?? 'u',
            'unit_dimension' => $unit?->dimension ?? 'unit',
            'unit_precision' => (int) ($unit?->decimal_precision ?? 0),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function customerAnalytics(
        string $companyId,
        ReportingPeriod $period,
        array $filters,
        array $currentRows,
        array $positionRows,
    ): array {
        $partners = Partner::query()->where('company_id', $companyId)->where('active', true)
            ->whereHas('roles', fn (Builder $query) => $query->where('role', 'customer')->where('active', true))
            ->when($filters['customer_id'] ?? null, fn (Builder $query, string $id) => $query->whereKey($id))
            ->orderBy('name')->get(['id', 'name']);
        $history = Document::query()->where('company_id', $companyId)
            ->where('status', 'authorized')->whereIn('type', ['invoice', 'debit_note'])
            ->whereDate('issue_date', '<=', $period->to->toDateString())
            ->whereNotNull('partner_id')
            ->when($filters['customer_id'] ?? null, fn (Builder $query, string $id) => $query->where('partner_id', $id))
            ->orderBy('issue_date')->get(['partner_id', 'issue_date', 'total']);
        $historyByPartner = $history->groupBy('partner_id');
        $current = collect($currentRows)->keyBy(fn (array $row) => (string) $row['id']);
        $position = collect($positionRows)->keyBy(fn (array $row) => (string) $row['id']);
        $rows = [];
        foreach ($partners as $partner) {
            $partnerHistory = $historyByPartner->get($partner->id, collect());
            $dates = $partnerHistory->pluck('issue_date')->map(fn ($date) => $date->toDateString())->unique()->values();
            $first = $dates->first();
            $last = $dates->last();
            $periodRow = $current->get((string) $partner->id, []);
            $positionRow = $position->get((string) $partner->id, []);
            $sales = (float) ($periodRow['revenue'] ?? 0);
            $salesCount = (int) ($periodRow['sales_count'] ?? 0);
            $daysSince = $last ? CarbonImmutable::parse($last, $period->timezone)->diffInDays($period->to) : null;
            $intervals = [];
            for ($index = 1; $index < $dates->count(); $index++) {
                $intervals[] = CarbonImmutable::parse($dates[$index - 1])->diffInDays(CarbonImmutable::parse($dates[$index]));
            }
            $rows[] = [
                'id' => $partner->id,
                'name' => $partner->name,
                'revenue' => round($sales, 2),
                'sales_count' => $salesCount,
                'average_ticket' => $salesCount > 0 ? round($sales / $salesCount, 2) : 0.0,
                'first_purchase_date' => $first,
                'last_purchase_date' => $last,
                'days_since_purchase' => $daysSince,
                'frequency_days' => $intervals !== [] ? round(array_sum($intervals) / count($intervals), 1) : null,
                'outstanding' => (float) ($positionRow['outstanding'] ?? 0),
                'overdue' => (float) ($positionRow['overdue'] ?? 0),
                'new' => $first !== null && $first >= $period->from->toDateString(),
                'frequent' => $partnerHistory->count() >= 3,
                'inactive' => $last === null || $daysSince >= (int) ($filters['inactive_days'] ?? 60),
            ];
        }
        usort($rows, fn (array $a, array $b): int => [$b['revenue'], $b['overdue']] <=> [$a['revenue'], $a['overdue']]);

        return array_slice($rows, 0, 250);
    }

    /** @return array<int, array<string, mixed>> */
    private function supplierAnalytics(string $companyId, array $filters, array $currentRows, array $positionRows): array
    {
        $partners = Partner::query()->where('company_id', $companyId)->where('active', true)
            ->whereHas('roles', fn (Builder $query) => $query->where('role', 'supplier')->where('active', true))
            ->when($filters['supplier_id'] ?? null, fn (Builder $query, string $id) => $query->whereKey($id))
            ->orderBy('name')->get(['id', 'name']);
        $current = collect($currentRows)->keyBy(fn (array $row) => (string) $row['id']);
        $position = collect($positionRows)->keyBy(fn (array $row) => (string) $row['id']);
        $rows = $partners->map(function (Partner $partner) use ($current, $position): array {
            $period = $current->get((string) $partner->id, []);
            $balance = $position->get((string) $partner->id, []);

            return [
                'id' => $partner->id,
                'name' => $partner->name,
                'purchases' => (float) ($period['purchases'] ?? 0),
                'paid' => (float) ($period['paid'] ?? 0),
                'purchase_count' => (int) ($period['purchase_count'] ?? 0),
                'outstanding' => (float) ($balance['outstanding'] ?? 0),
                'overdue' => (float) ($balance['overdue'] ?? 0),
            ];
        })->all();
        usort($rows, fn (array $a, array $b): int => [$b['purchases'], $b['outstanding']] <=> [$a['purchases'], $a['outstanding']]);

        return array_slice($rows, 0, 250);
    }

    /** @return array<string, int> */
    private function pendingDocuments(string $companyId, ReportingPeriod $period, array $filters): array
    {
        $query = Document::query()->where('company_id', $companyId)
            ->whereIn('status', ['issued', 'rejected'])
            ->whereDate('issue_date', '>=', $period->from->toDateString())
            ->whereDate('issue_date', '<=', $period->to->toDateString())
            ->when($filters['customer_id'] ?? null, fn (Builder $builder, string $id) => $builder->where('partner_id', $id))
            ->when($filters['user_id'] ?? null, fn (Builder $builder, string $id) => $builder->where('issued_by', $id));

        return [
            'total' => (clone $query)->count(),
            'issued' => (clone $query)->where('status', 'issued')->count(),
            'rejected' => (clone $query)->where('status', 'rejected')->count(),
        ];
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function filterOptions(string $companyId): array
    {
        $partners = Partner::query()
            ->where('company_id', $companyId)
            ->where('active', true)
            ->with('roles:id,partner_id,role,active')
            ->orderBy('name')
            ->get(['id', 'company_id', 'name']);

        return [
            'products' => Product::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name', 'sku'])->toArray(),
            'product_categories' => Category::query()->where('company_id', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
            'expense_categories' => ExpenseCategory::query()->where('company_id', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
            'customers' => $partners->filter(fn (Partner $partner) => $partner->roles->contains(fn ($role) => $role->active && $role->role === 'customer'))->map->only(['id', 'name'])->values()->all(),
            'suppliers' => $partners->filter(fn (Partner $partner) => $partner->roles->contains(fn ($role) => $role->active && $role->role === 'supplier'))->map->only(['id', 'name'])->values()->all(),
            'users' => User::query()->where('company_id', $companyId)->orderBy('name')->get(['id', 'name'])->toArray(),
            'warehouses' => Warehouse::query()->where('company_id', $companyId)->where('active', true)->orderBy('name')->get(['id', 'name'])->toArray(),
            'payment_methods' => Payment::query()->where('company_id', $companyId)->whereNotNull('method')->distinct()->orderBy('method')->pluck('method')->values()->all(),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function emptySeries(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $series = [];
        for ($date = $from; $date->lessThanOrEqualTo($to); $date = $date->addDay()) {
            $key = $date->toDateString();
            $series[$key] = [
                'date' => $key,
                'sales' => $this->zero(),
                'net_revenue' => $this->zero(),
                'collected' => $this->zero(),
                'expenses' => $this->zero(),
                'cogs' => $this->zero(),
                'gross_profit' => $this->zero(),
            ];
        }

        return $series;
    }

    /** @return array<string, mixed> */
    private function salesBucket(array $identity): array
    {
        return [
            ...$identity,
            'units' => $this->quantityZero(),
            'revenue' => $this->zero(),
            'sales' => $this->zero(),
            'cogs' => $this->zero(),
            'sales_count' => 0,
            'discounts' => $this->zero(),
            'returns' => $this->zero(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function finalizeSalesBuckets(array $buckets): array
    {
        $rows = [];
        foreach ($buckets as $bucket) {
            $bucket['gross_profit'] = $this->money($bucket['revenue'])->minus($this->money($bucket['cogs']));
            $bucket['margin_percent'] = $this->number($this->percentage($bucket['gross_profit'], $bucket['revenue']));
            $rows[] = $this->normalize($bucket);
        }
        usort($rows, fn (array $a, array $b): int => $b['revenue'] <=> $a['revenue']);

        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function normalizeRows(array $rows, string $sortField): array
    {
        $normalized = array_values(array_map(fn (array $row): array => $this->normalize($row), $rows));
        usort($normalized, fn (array $a, array $b): int => ($b[$sortField] ?? 0) <=> ($a[$sortField] ?? 0));

        return $normalized;
    }

    /** @return array<int, array<string, mixed>> */
    private function rankWithPrevious(array $current, array $previous, string $valueField): array
    {
        $previousMap = collect($previous)->keyBy(fn (array $row): string => (string) ($row['id'] ?? $row['name']));

        return array_map(function (array $row) use ($previousMap, $valueField): array {
            $previousRow = $previousMap->get((string) ($row['id'] ?? $row['name']), []);
            $previousValue = (float) ($previousRow[$valueField] ?? 0);
            $row['previous_'.$valueField] = $previousValue;
            $row['change_percent'] = $this->changePercent((float) ($row[$valueField] ?? 0), $previousValue);

            return $row;
        }, $current);
    }

    /** @return array<string, mixed> */
    private function metric(
        string $label,
        mixed $current,
        mixed $previous,
        string $kind,
        string $unit,
        string $help,
    ): array {
        $currentNumber = $this->number($current, $unit === 'count' ? 0 : 2);
        $previousNumber = $this->number($previous, $unit === 'count' ? 0 : 2);
        $change = $this->changePercent($currentNumber, $previousNumber);

        return [
            'label' => $label,
            'value' => $currentNumber,
            'previous' => $previousNumber,
            'change_percent' => $change,
            'trend' => $change === null ? 'new' : ($change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat')),
            'kind' => $kind,
            'unit' => $unit,
            'currency' => $unit === 'currency' ? 'USD' : null,
            'help' => $help,
        ];
    }

    private function changePercent(float|int $current, float|int $previous): ?float
    {
        if (abs((float) $previous) < 0.000001) {
            return abs((float) $current) < 0.000001 ? 0.0 : null;
        }

        return round((((float) $current - (float) $previous) / abs((float) $previous)) * 100, 2);
    }

    private function percentage(mixed $numerator, mixed $denominator): BigDecimal
    {
        $denominatorDecimal = $this->money($denominator);
        if ($denominatorDecimal->isZero()) {
            return $this->zero();
        }

        return $this->money($numerator)
            ->dividedBy($denominatorDecimal, 6, RoundingMode::HalfUp)
            ->multipliedBy(100)
            ->toScale(2, RoundingMode::HalfUp);
    }

    private function add(array &$bucket, string $key, mixed $amount, int $scale = 2): void
    {
        $current = $bucket[$key] instanceof BigDecimal
            ? $bucket[$key]
            : BigDecimal::of((string) ($bucket[$key] ?? 0))->toScale($scale, RoundingMode::HalfUp);
        $bucket[$key] = $current->plus(BigDecimal::of((string) $amount))->toScale($scale, RoundingMode::HalfUp);
    }

    /** @return array<string, mixed> */
    private function normalize(array $row): array
    {
        foreach ($row as $key => $value) {
            if ($value instanceof BigDecimal) {
                $row[$key] = $this->number($value, $key === 'units' ? 6 : 2);
            }
        }

        return $row;
    }

    private function number(mixed $value, int $scale = 2): float|int
    {
        $decimal = $value instanceof BigDecimal ? $value : BigDecimal::of((string) ($value ?? 0));
        $normalized = (string) $decimal->toScale($scale, RoundingMode::HalfUp);

        return $scale === 0 ? (int) $normalized : (float) $normalized;
    }

    private function signed(mixed $value, int $sign): BigDecimal
    {
        $decimal = BigDecimal::of((string) ($value ?? 0));

        return ($sign < 0 ? $decimal->negated() : $decimal)->toScale(6, RoundingMode::HalfUp);
    }

    private function money(mixed $value): BigDecimal
    {
        return BigDecimal::of((string) ($value ?? 0))->toScale(2, RoundingMode::HalfUp);
    }

    private function zero(): BigDecimal
    {
        return BigDecimal::zero()->toScale(2);
    }

    private function quantityZero(): BigDecimal
    {
        return BigDecimal::zero()->toScale(6);
    }
}
