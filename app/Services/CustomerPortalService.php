<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Receivable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class CustomerPortalService
{
    public function __construct(private InvoiceCalculationService $calculator, private PromotionService $promotions) {}

    public function documentsQuery(Partner $partner): Builder
    {
        return Document::withoutGlobalScopes()
            ->where('company_id', $partner->company_id)
            ->where('partner_id', $partner->id)
            ->whereIn('type', ['invoice', 'credit_note'])
            ->where('status', 'authorized')
            ->where('sri_status', 'authorized')
            ->where('is_final_consumer', false);
    }

    public function document(Partner $partner, string $id): Document
    {
        return $this->documentsQuery($partner)
            ->with(['company:id,name,trade_name,ruc,email,phone,address,environment', 'items.product:id,name,sku', 'receivables:id,document_id,due_date,amount,paid_amount,balance,status', 'payments:id,document_id,payment_method_id,method,amount,currency,reference,payment_date,entry_type', 'payments.paymentMethod:id,name'])
            ->whereKey($id)->firstOrFail();
    }

    public function dashboard(Partner $partner): array
    {
        $documents = $this->documentsQuery($partner)->where('type', 'invoice');
        $receivables = Receivable::withoutGlobalScopes()->where('company_id', $partner->company_id)->where('partner_id', $partner->id);
        $open = (clone $receivables)->whereIn('status', ['open', 'partial', 'overdue']);

        return [
            'authorized_documents' => (clone $documents)->count(),
            'billed_total' => (string) (clone $documents)->sum('total'),
            'outstanding_balance' => (string) (clone $open)->sum('balance'),
            'overdue_balance' => (string) (clone $open)->whereDate('due_date', '<', today())->sum('balance'),
            'currency' => 'USD',
            'recent_documents' => (clone $documents)->with('company:id,name,ruc')->latest('issue_date')->limit(5)->get()->map(fn (Document $document) => $this->serializeDocument($document))->values(),
        ];
    }

    public function paginateDocuments(Partner $partner, array $filters): LengthAwarePaginator
    {
        $query = $this->documentsQuery($partner)->with('company:id,name,ruc');
        $query->when($filters['search'] ?? null, fn (Builder $q, string $value) => $q->where(fn (Builder $nested) => $nested->where('number', 'ilike', "%{$value}%")->orWhere('access_key', 'like', "%{$value}%")))
            ->when($filters['type'] ?? null, fn (Builder $q, string $value) => $q->where('type', $value))
            ->when($filters['status'] ?? null, function (Builder $q, string $value): void {
                if ($value !== 'authorized') {
                    $q->where('payment_status', $value);
                }
            })
            ->when($filters['date_from'] ?? null, fn (Builder $q, string $value) => $q->whereDate('issue_date', '>=', $value))
            ->when($filters['date_to'] ?? null, fn (Builder $q, string $value) => $q->whereDate('issue_date', '<=', $value));

        return $query->latest('issue_date')->latest('created_at')->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function paginatePayments(Partner $partner, int $perPage): LengthAwarePaginator
    {
        return Payment::withoutGlobalScopes()->where('company_id', $partner->company_id)->where('partner_id', $partner->id)
            ->with(['paymentMethod:id,name', 'document:id,number'])
            ->select(['id', 'company_id', 'partner_id', 'document_id', 'payment_method_id', 'method', 'amount', 'currency', 'reference', 'payment_date', 'entry_type'])
            ->latest('payment_date')->paginate($perPage);
    }

    public function productsQuery(Partner $partner): Builder
    {
        return Product::withoutGlobalScopes()->where('company_id', $partner->company_id)->where('active', true)->where('type', '!=', 'raw_material')
            ->whereHas('prices', fn ($q) => $q->withoutGlobalScopes()->where('active', true)->where('type', 'sale')->where(fn (Builder $d) => $d->whereNull('starts_at')->orWhere('starts_at', '<=', now()))->where(fn (Builder $d) => $d->whereNull('ends_at')->orWhere('ends_at', '>=', now())))
            ->with([
                'category:id,name', 'tax:id,name,percentage', 'baseUnit:id,name,symbol', 'images',
                'prices' => fn ($q) => $q->withoutGlobalScopes()->where('active', true)->where('type', 'sale')
                    ->where(fn (Builder $d) => $d->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where(fn (Builder $d) => $d->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
                    ->orderByDesc('starts_at')->orderByDesc('created_at'),
            ])
            ->withSum('inventories as stock_total', 'stock')->withSum('inventories as reserved_stock_total', 'reserved_stock')->withSum('inventories as min_stock_total', 'min_stock');
    }

    public function catalogProduct(Partner $partner, string $id): Product
    {
        return $this->productsQuery($partner)->whereKey($id)->firstOrFail();
    }

    public function currentPrice(Product $product): mixed
    {
        if ($product->relationLoaded('prices')) {
            return $product->prices->first();
        }

        return $product->prices()->withoutGlobalScopes()->where('active', true)->where('type', 'sale')
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
            ->latest('starts_at')->latest('created_at')->first();
    }

    public function previewQuote(Partner $partner, array $requested): array
    {
        $ids = collect($requested)->pluck('product_id')->map(fn ($id) => (string) $id)->unique();
        $products = Product::withoutGlobalScopes()->where('company_id', $partner->company_id)->whereIn('id', $ids)
            ->with([
                'tax', 'category',
                'prices' => fn ($q) => $q->withoutGlobalScopes()->where('active', true)->where('type', 'sale')
                    ->where(fn (Builder $d) => $d->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                    ->where(fn (Builder $d) => $d->whereNull('ends_at')->orWhere('ends_at', '>=', now()))
                    ->orderByDesc('starts_at')->orderByDesc('created_at'),
            ])->get()->keyBy('id');
        $unavailable = [];
        $items = [];
        foreach ($requested as $line) {
            $product = $products->get((string) $line['product_id']);
            $price = $product ? $this->currentPrice($product) : null;
            if (! $product || ! $product->active || $product->type === 'raw_material' || ! $price) {
                $unavailable[] = ['product_id' => (string) $line['product_id'], 'name' => $product?->name, 'reason' => ! $product ? 'not_found' : (! $product->active ? 'inactive' : ($product->type === 'raw_material' ? 'not_sellable' : 'price_unavailable'))];

                continue;
            }
            $items[] = ['product_id' => $product->id, 'description' => $product->name, 'quantity' => (string) $line['quantity'], 'unit_price' => (string) $price->price, 'discount' => '0', 'tax_id' => $product->tax_id, 'tax_included' => (bool) $product->tax_included];
        }
        if ($items === []) {
            return ['calculated_at' => now()->toIso8601String(), 'currency' => 'USD', 'lines' => [], 'unavailable_items' => $unavailable, 'totals' => null, 'disclaimer' => $this->quoteDisclaimer()];
        }
        $offers = $this->promotions->apply((string) $partner->company_id, $items);
        $result = $this->calculator->calculate((string) $partner->company_id, $offers['items'], 'USD')->toArray();
        $result['lines'] = array_map(
            static fn (array $line, int $index): array => [...$line, 'promotion_rules' => $offers['candidates'][$index] ?? []],
            $result['lines'], array_keys($result['lines']),
        );

        return ['calculated_at' => now()->toIso8601String(), 'currency' => $result['currency'], 'lines' => $result['lines'], 'unavailable_items' => $unavailable, 'totals' => collect($result)->except('lines')->all(), 'disclaimer' => $this->quoteDisclaimer()];
    }

    public function serializeDocument(Document $document, bool $detail = false): array
    {
        $data = ['id' => $document->id, 'type' => $document->type, 'number' => $document->number, 'access_key' => $document->access_key, 'issue_date' => $document->issue_date?->toDateString(), 'authorization_date' => $document->sri_authorization_date?->toIso8601String(), 'subtotal' => (string) $document->subtotal, 'discount_total' => (string) ($document->discount_total ?? '0.00'), 'tax_total' => (string) $document->tax_total, 'total' => (string) $document->total, 'paid_amount' => (string) ($document->paid_amount ?? '0.00'), 'balance' => (string) ($document->balance ?? '0.00'), 'payment_status' => $document->payment_status, 'currency' => $document->currency, 'issuer' => ['name' => $document->company?->trade_name ?: $document->company?->name, 'ruc' => $document->company?->ruc]];
        if ($detail) {
            $data['issuer'] += ['email' => $document->company?->email, 'phone' => $document->company?->phone, 'address' => $document->company?->address];
            $data['items'] = $document->items->map(fn ($i) => ['id' => $i->id, 'description' => $i->description, 'sku' => $i->product?->sku, 'quantity' => (string) $i->quantity, 'unit_price' => (string) $i->unit_price, 'discount' => (string) $i->discount, 'subtotal' => (string) $i->subtotal, 'tax_rate' => (string) ($i->tax_rate ?? 0), 'tax_amount' => (string) ($i->tax_amount ?? 0), 'total' => (string) ($i->total ?? $i->subtotal)])->values();
            $data['receivables'] = $document->receivables->map(fn ($r) => ['due_date' => $r->due_date?->toDateString(), 'amount' => (string) $r->amount, 'paid_amount' => (string) $r->paid_amount, 'balance' => (string) $r->balance, 'status' => $r->status])->values();
        }

        return $data;
    }

    public function serializeProduct(Product $product, ?Partner $partner = null): array
    {
        $price = $this->currentPrice($product);
        $promotions = $this->promotions->advertisedForProduct($product);
        $discount = $price ? $this->promotions->unitDiscountForProduct($product, (float) $price->price, $partner?->id) : 0.0;
        $promotionalPrice = $discount > 0 ? number_format(max(0, (float) $price->price - $discount), 2, '.', '') : null;
        $available = max(0, (float) ($product->stock_total ?? 0) - (float) ($product->reserved_stock_total ?? 0));
        $availability = ! $product->tracksInventory() ? 'available' : ($available <= 0 ? 'out_of_stock' : ($available <= (float) ($product->min_stock_total ?? 0) ? 'low_stock' : 'available'));

        return ['id' => $product->id, 'name' => $product->name, 'description' => $product->description, 'sku' => $product->sku, 'type' => $product->type, 'category' => $product->category ? ['id' => $product->category->id, 'name' => $product->category->name] : null, 'unit' => $product->baseUnit ? ['name' => $product->baseUnit->name, 'symbol' => $product->baseUnit->symbol] : null, 'price' => $price ? (string) $price->price : null, 'promotional_price' => $promotionalPrice, 'currency' => $price?->currency ?? 'USD', 'tax_included' => (bool) $product->tax_included, 'tax' => $product->tax ? ['name' => $product->tax->name, 'rate' => (string) $product->tax->percentage] : null, 'availability' => $availability, 'available_quantity' => $product->tracksInventory() ? (string) $available : null, 'images' => $product->images->map(fn ($image) => ['id' => $image->id, 'url' => $image->url, 'alt_text' => $image->alt_text, 'is_primary' => (bool) $image->is_primary, 'sort_order' => (int) $image->sort_order])->values()->all(), 'promotions' => $promotions];
    }

    private function quoteDisclaimer(): string
    {
        return 'Valores referenciales calculados con precios e impuestos vigentes. No constituye una venta, reserva ni comprobante electrónico.';
    }
}
