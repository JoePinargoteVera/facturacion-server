<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Payment\AllocatePaymentRequest;
use App\Http\Requests\Payment\ReversePaymentRequest;
use App\Http\Requests\Payment\StorePaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\PaymentLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $payments = Payment::query()
            ->where('direction', 'inbound')
            ->when($request->filled('partner_id'), fn ($query) => $query->where('partner_id', $request->query('partner_id')))
            ->when($request->filled('batch_id'), fn ($query) => $query->where('batch_id', $request->query('batch_id')))
            ->with(['partner:id,name,identification', 'document:id,number', 'paymentMethod:id,name,type,affects_cash', 'allocations.document:id,number', 'allocations.receivable.document', 'reversal'])
            ->latest('payment_date')
            ->limit(250)
            ->get();

        return response()->json(['data' => PaymentResource::collection($payments)->resolve()]);
    }

    public function store(StorePaymentRequest $request, PaymentLedgerService $service): JsonResponse
    {
        try {
            $payments = $service->collect(
                (string) $request->user()?->company_id,
                $request->validated(),
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return response()->json([
                'message' => 'Cobro registrado y aplicado.',
                'batch_id' => $payments->first()?->batch_id,
                'data' => PaymentResource::collection($payments)->resolve(),
            ], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function show(Payment $payment): JsonResponse
    {
        $this->ensurePaymentBelongsToTenant($payment, request());
        $payment->load(['partner:id,name,identification', 'document:id,number', 'paymentMethod:id,name,type,affects_cash', 'allocations.document:id,number', 'allocations.receivable.document', 'reversal', 'reversedPayment']);

        return response()->json(['data' => (new PaymentResource($payment))->resolve()]);
    }

    public function allocate(
        AllocatePaymentRequest $request,
        Payment $payment,
        PaymentLedgerService $service,
    ): JsonResponse {
        $this->ensurePaymentBelongsToTenant($payment, $request);
        try {
            $updated = $service->allocate($payment, $request->validated());

            return response()->json([
                'message' => 'Anticipo aplicado a cartera.',
                'data' => (new PaymentResource($updated))->resolve(),
            ]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function reverse(
        ReversePaymentRequest $request,
        Payment $payment,
        PaymentLedgerService $service,
    ): JsonResponse {
        $this->ensurePaymentBelongsToTenant($payment, $request);
        try {
            $reversal = $service->reverse(
                $payment,
                $request->validated(),
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return response()->json([
                'message' => 'Reverso contable registrado.',
                'data' => (new PaymentResource($reversal))->resolve(),
            ], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    private function ensurePaymentBelongsToTenant(Payment $payment, Request $request): void
    {
        if ((string) $payment->company_id !== (string) $request->user()?->company_id || $payment->direction !== 'inbound') {
            throw new NotFoundHttpException('Cobro no encontrado.');
        }
    }
}
