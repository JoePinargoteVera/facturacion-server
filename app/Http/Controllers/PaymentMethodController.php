<?php

namespace App\Http\Controllers;

use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PaymentMethodController extends Controller
{
    private const SRI_CODES = ['01', '15', '16', '17', '18', '19', '20', '21'];

    private const TYPES = ['cash', 'bank_transfer', 'card', 'check', 'credit', 'other'];

    public function index(Request $request): JsonResponse
    {
        $items = PaymentMethod::query()
            ->where('company_id', $request->user()->company_id)
            ->orderByDesc('active')
            ->orderBy('name')
            ->get()
            ->map(fn (PaymentMethod $method): array => $this->serialize($method));

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (string) $request->user()->company_id;
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100', Rule::unique('payment_methods')->where('company_id', $companyId)],
            'sri_code' => ['required', Rule::in(self::SRI_CODES)],
            'active' => ['required', 'boolean'],
            'type' => ['sometimes', Rule::in(self::TYPES)],
            'affects_cash' => ['sometimes', 'boolean'],
            'requires_reference' => ['sometimes', 'boolean'],
        ]);

        $data += ['type' => 'other', 'affects_cash' => false, 'requires_reference' => false];

        $method = PaymentMethod::query()->create([...$data, 'company_id' => $companyId]);

        return response()->json(['message' => 'Forma de pago creada.', 'data' => $this->serialize($method)], 201);
    }

    public function update(Request $request, PaymentMethod $paymentMethod): JsonResponse
    {
        abort_unless((string) $paymentMethod->company_id === (string) $request->user()->company_id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:100', Rule::unique('payment_methods')->where('company_id', $paymentMethod->company_id)->ignore($paymentMethod->id)],
            'sri_code' => ['sometimes', Rule::in(self::SRI_CODES)],
            'active' => ['sometimes', 'boolean'],
            'type' => ['sometimes', Rule::in(self::TYPES)],
            'affects_cash' => ['sometimes', 'boolean'],
            'requires_reference' => ['sometimes', 'boolean'],
        ]);
        $paymentMethod->fill($data)->save();

        return response()->json(['message' => 'Forma de pago actualizada.', 'data' => $this->serialize($paymentMethod)]);
    }

    private function serialize(PaymentMethod $method): array
    {
        return [
            'id' => $method->id,
            'company_id' => $method->company_id,
            'name' => $method->name,
            'sri_code' => $method->sri_code,
            'active' => (bool) $method->active,
            'type' => $method->type,
            'affects_cash' => (bool) $method->affects_cash,
            'requires_reference' => (bool) $method->requires_reference,
        ];
    }
}
