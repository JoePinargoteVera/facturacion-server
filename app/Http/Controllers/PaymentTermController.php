<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\PaymentTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PaymentTermController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $items = PaymentTerm::query()
            ->where('company_id', $request->user()->company_id)
            ->orderByDesc('active')
            ->orderBy('days')
            ->orderBy('name')
            ->get()
            ->map(fn (PaymentTerm $term): array => $this->serialize($term));

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (string) $request->user()->company_id;
        $data = $request->validate([
            'name' => [
                'required', 'string', 'min:2', 'max:100',
                Rule::unique('payment_terms')->where('company_id', $companyId),
            ],
            'days' => [
                'required', 'integer', 'min:1', 'max:3650',
                Rule::unique('payment_terms')->where('company_id', $companyId),
            ],
            'active' => ['required', 'boolean'],
        ]);

        $term = PaymentTerm::query()->create([...$data, 'company_id' => $companyId]);

        return response()->json([
            'message' => 'Plazo de pago creado.',
            'data' => $this->serialize($term),
        ], 201);
    }

    public function update(Request $request, PaymentTerm $paymentTerm): JsonResponse
    {
        abort_unless((string) $paymentTerm->company_id === (string) $request->user()->company_id, 404);

        $data = $request->validate([
            'name' => [
                'sometimes', 'string', 'min:2', 'max:100',
                Rule::unique('payment_terms')
                    ->where('company_id', $paymentTerm->company_id)
                    ->ignore($paymentTerm->id),
            ],
            'days' => [
                'sometimes', 'integer', 'min:1', 'max:3650',
                Rule::unique('payment_terms')
                    ->where('company_id', $paymentTerm->company_id)
                    ->ignore($paymentTerm->id),
            ],
            'active' => ['sometimes', 'boolean'],
        ]);

        $paymentTerm->fill($data)->save();

        return response()->json([
            'message' => 'Plazo de pago actualizado.',
            'data' => $this->serialize($paymentTerm),
        ]);
    }

    /** @return array{id: string, company_id: string, name: string, days: int, active: bool} */
    private function serialize(PaymentTerm $term): array
    {
        return [
            'id' => (string) $term->id,
            'company_id' => (string) $term->company_id,
            'name' => (string) $term->name,
            'days' => (int) $term->days,
            'active' => (bool) $term->active,
        ];
    }
}
