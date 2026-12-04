<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Invoice\PreviewInvoiceRequest;
use App\Http\Requests\Pos\PosSaleRequest;
use App\Http\Requests\Pos\RecordDocumentPrintRequest;
use App\Http\Requests\Pos\RefundPosSaleRequest;
use App\Http\Requests\Pos\SuspendPosSaleRequest;
use App\Http\Resources\CashSessionResource;
use App\Http\Resources\PosRefundResource;
use App\Http\Resources\PosSaleResource;
use App\Models\Document;
use App\Models\DocumentPrintEvent;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\PosRefundItem;
use App\Models\PosSuspendedSale;
use App\Models\Product;
use App\Models\Tax;
use App\Services\CashSessionService;
use App\Services\InvoiceCalculationService;
use App\Services\PaymentLedgerService;
use App\Services\PosRefundService;
use App\Services\PosSaleService;
use App\Services\PromotionService;
use App\Support\SerializedData;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

final class PosController extends Controller
{
    public function preview(PreviewInvoiceRequest $request, PromotionService $promotions, InvoiceCalculationService $calculator): JsonResponse
    {
        $payload = $request->validated();
        $applied = $promotions->apply(
            (string) $request->user()->company_id,
            $payload['items'],
            $request->input('partner_id'),
        );
        $result = $calculator->calculate((string) $request->user()->company_id, $applied['items']);

        return response()->json(['data' => [
            ...$result->toArray(), 'promotions' => $applied['applied'],
        ]]);
    }

    public function setup(Request $request, CashSessionService $cash): JsonResponse
    {
        $methods = PaymentMethod::query()->where('active', true)->orderBy('name')->get()->map(fn (PaymentMethod $method): array => [
            'id' => $method->id,
            'name' => $method->name,
            'type' => $method->type,
            'sri_code' => $method->sri_code,
            'affects_cash' => (bool) $method->affects_cash,
            'requires_reference' => (bool) $method->requires_reference,
        ])->values();
        $terms = PaymentTerm::query()->where('active', true)->orderBy('days')->get(['id', 'name', 'days']);
        $taxes = Tax::query()->where('active', true)->orderBy('percentage')->get(['id', 'name', 'percentage', 'sri_code']);
        $session = $cash->current($request->user());

        return response()->json(['data' => [
            'session' => $session ? (new CashSessionResource($session))->resolve() : null,
            'allow_credit_sales' => (bool) $request->user()?->company?->allow_credit_sales,
            'payment_methods' => $methods,
            'payment_terms' => $terms,
            'taxes' => $taxes,
            'permissions' => $request->user()?->permissions()->values()->all() ?? [],
        ]]);
    }

    public function sell(PosSaleRequest $request, PosSaleService $service): JsonResponse
    {
        try {
            $result = $service->sell(
                $request->validated(),
                $request->user(),
                (string) $request->header('Idempotency-Key'),
            );

            return response()->json([
                'message' => 'Venta registrada. El comprobante continúa en el flujo SRI.',
                'data' => (new PosSaleResource($result))->resolve($request),
            ], 202);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function customerCredits(Request $request, Partner $partner, PaymentLedgerService $payments): JsonResponse
    {
        abort_unless((string) $partner->company_id === (string) $request->user()?->company_id, 404);
        $credits = $payments->creditsForPartner((string) $partner->company_id, (string) $partner->id);

        return response()->json(['data' => [
            'total' => round((float) $credits->sum(
                fn ($payment): string => (string) $payments->availableAmount($payment),
            ), 2),
            'credits' => $credits->map(fn ($payment): array => [
                'payment_id' => $payment->id,
                'available_amount' => (float) (string) $payments->availableAmount($payment),
                'payment_date' => $payment->payment_date?->toISOString(),
                'method' => $payment->paymentMethod?->name ?? $payment->method,
            ])->values(),
        ]]);
    }

    public function sales(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cash_register_id' => ['nullable', 'uuid'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));
        $documents = Document::query()
            ->where('is_pos', true)
            ->where('pos_status', 'completed')
            ->whereIn('status', ['issued', 'authorized'])
            ->when($validated['cash_register_id'] ?? null, fn ($query, $value) => $query->where('cash_register_id', $value))
            ->when($search !== '', fn ($query) => $query->where(fn ($nested) => $nested
                ->where('number', 'ilike', "%{$search}%")
                ->orWhereHas('partner', fn ($partner) => $partner->where('name', 'ilike', "%{$search}%"))))
            ->with(['partner', 'items.tax', 'items.product', 'cashRegister', 'cashSession'])
            ->latest('issued_at')
            ->limit((int) ($validated['limit'] ?? 20))
            ->get();

        $returnedByItem = PosRefundItem::query()
            ->whereIn('document_item_id', $documents->flatMap->items->pluck('id'))
            ->selectRaw('document_item_id, SUM(quantity) AS quantity')
            ->groupBy('document_item_id')
            ->pluck('quantity', 'document_item_id');

        return response()->json(['data' => $documents->map(function (Document $document) use ($returnedByItem): array {
            $serialized = SerializedData::serializeDocument($document);
            $serialized['items'] = collect($serialized['items'])->map(function (array $item) use ($returnedByItem): array {
                $returned = BigDecimal::of((string) ($returnedByItem[$item['id']] ?? 0))->toScale(6);
                $item['refunded_quantity'] = (string) $returned;
                $item['refundable_quantity'] = (string) BigDecimal::of((string) $item['quantity'])->minus($returned)->toScale(6);

                return $item;
            })->values()->all();

            return $serialized;
        })->values()]);
    }

    public function refund(RefundPosSaleRequest $request, Document $document, PosRefundService $service): JsonResponse
    {
        try {
            $refund = $service->refund($document, $request->validated(), $request->user(), (string) $request->header('Idempotency-Key'));

            return response()->json([
                'message' => $refund->fiscal_status === 'not_permitted'
                    ? 'Devolución y reembolso registrados. La factura de consumidor final transmitida al SRI no admite nota de crédito.'
                    : 'Devolución y reembolso registrados. Debe emitirse la nota de crédito correspondiente.',
                'data' => (new PosRefundResource($refund))->resolve($request),
            ], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function suspended(Request $request): JsonResponse
    {
        $documents = PosSuspendedSale::query()->with('partner')->latest('parked_at')->limit(100)->get();

        return response()->json(['data' => $documents->map(fn (PosSuspendedSale $sale): array => $this->serializeSuspended($sale))->values()]);
    }

    public function suspend(SuspendPosSaleRequest $request, PosSaleService $service): JsonResponse
    {
        try {
            $document = $service->suspend($request->validated(), $request->user(), (string) $request->header('Idempotency-Key'));

            return response()->json(['message' => 'Venta suspendida.', 'data' => $this->serializeSuspended($document)], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function resume(Request $request, PosSuspendedSale $suspendedSale): JsonResponse
    {
        try {
            abort_unless((string) $suspendedSale->company_id === (string) $request->user()?->company_id, 404);
            $suspendedSale->load('partner');

            return response()->json(['message' => 'Venta recuperada.', 'data' => $this->serializeSuspended($suspendedSale)]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    private function serializeSuspended(PosSuspendedSale $sale): array
    {
        $taxes = Tax::query()->whereIn('id', collect($sale->items)->pluck('tax_id')->filter())->get()->keyBy('id');
        $products = Product::query()->whereIn('id', collect($sale->items)->pluck('product_id')->filter())->get(['id', 'type', 'tax_id'])->keyBy('id');
        $items = collect($sale->items)->map(function (array $item) use ($taxes, $products): array {
            $tax = $taxes->get($item['tax_id'] ?? null);
            $product = $products->get($item['product_id'] ?? null);

            return [
                ...$item,
                'product_type' => $product?->type ?? 'product',
                'product_tax_id' => $product?->tax_id,
                'tax_rate' => $tax ? (float) $tax->percentage : 0,
                'tax' => $tax ? ['id' => $tax->id, 'name' => $tax->name, 'percentage' => (float) $tax->percentage] : null,
            ];
        })->values()->all();

        return [
            'id' => $sale->id, 'company_id' => $sale->company_id, 'status' => 'suspended',
            'pos_status' => 'suspended', 'total' => (float) $sale->total, 'items' => $items,
            'partner' => $sale->partner, 'parked_at' => $sale->parked_at?->toIso8601String(),
        ];
    }

    public function recordPrint(RecordDocumentPrintRequest $request, Document $document): JsonResponse
    {
        abort_unless($document->is_pos && (string) $document->company_id === (string) $request->user()?->company_id, 404);

        $event = DocumentPrintEvent::query()->create([
            'company_id' => $document->company_id,
            'document_id' => $document->id,
            'user_id' => $request->user()->id,
            'document_kind' => $request->validated('document_kind'),
            'paper_width_mm' => $request->validated('paper_width_mm'),
            'printed_at' => now(),
            'metadata' => ['user_agent' => mb_substr((string) $request->userAgent(), 0, 255)],
        ]);

        return response()->json(['message' => 'Impresión registrada.', 'data' => [
            'id' => $event->id,
            'printed_at' => $event->printed_at->toISOString(),
            'print_count' => $document->printEvents()->count(),
        ]], 201);
    }
}
