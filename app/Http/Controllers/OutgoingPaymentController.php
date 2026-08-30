<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Payment\AllocateOutgoingPaymentRequest;
use App\Http\Requests\Payment\ReversePaymentRequest;
use App\Http\Requests\Payment\StoreOutgoingPaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use App\Services\OutgoingPaymentLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class OutgoingPaymentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rows = Payment::query()->where('direction', 'outbound')
            ->when($request->filled('partner_id'), fn ($query) => $query->where('partner_id', $request->query('partner_id')))
            ->with(['partner:id,name,identification', 'allocations.payable.purchase', 'allocations.payable.expense', 'reversal'])
            ->latest('payment_date')->limit(250)->get();

        return response()->json(['data' => PaymentResource::collection($rows)->resolve()]);
    }

    public function store(StoreOutgoingPaymentRequest $request, OutgoingPaymentLedgerService $service): JsonResponse
    {
        try {
            $payments = $service->pay(
                (string) $request->user()?->company_id, $request->validated(), $request->user()?->getAuthIdentifier(),
            );

            return response()->json([
                'message' => 'Pago saliente registrado y aplicado.', 'batch_id' => $payments->first()?->batch_id,
                'data' => PaymentResource::collection($payments)->resolve(),
            ], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function allocate(AllocateOutgoingPaymentRequest $request, Payment $payment, OutgoingPaymentLedgerService $service): JsonResponse
    {
        $this->ensureOutgoing($payment, $request);
        try {
            $updated = $service->allocate($payment, $request->validated(), $request->user()?->getAuthIdentifier());

            return response()->json(['message' => 'Anticipo aplicado a cuentas por pagar.', 'data' => (new PaymentResource($updated))->resolve()]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    public function reverse(ReversePaymentRequest $request, Payment $payment, OutgoingPaymentLedgerService $service): JsonResponse
    {
        $this->ensureOutgoing($payment, $request);
        try {
            $reversal = $service->reverse($payment, $request->validated(), $request->user()?->getAuthIdentifier());

            return response()->json(['message' => 'Reverso de pago saliente registrado.', 'data' => (new PaymentResource($reversal))->resolve()], 201);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        }
    }

    private function ensureOutgoing(Payment $payment, Request $request): void
    {
        if ((string) $payment->company_id !== (string) $request->user()?->company_id || $payment->direction !== 'outbound') {
            throw new NotFoundHttpException('Pago saliente no encontrado.');
        }
    }
}
