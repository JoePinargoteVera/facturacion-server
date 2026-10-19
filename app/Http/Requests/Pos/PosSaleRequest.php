<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use App\Http\Requests\Invoice\InvoiceItemsRequest;
use App\Models\Product;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class PosSaleRequest extends InvoiceItemsRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->merge([
            'partner_id' => $this->normalizeNullableString($this->input('partner_id')),
            'payment_term_id' => $this->normalizeNullableString($this->input('payment_term_id')),
            'suspended_document_id' => $this->normalizeNullableString($this->input('suspended_document_id')),
            'suspended_sale_id' => $this->normalizeNullableString($this->input('suspended_sale_id')),
            'is_final_consumer' => $this->boolean('is_final_consumer'),
            'credit_amount' => $this->input('credit_amount', '0'),
            'keep_excess_as_advance' => $this->boolean('keep_excess_as_advance'),
        ]);
    }

    public function rules(): array
    {
        $companyId = (string) $this->input('company_id');

        return [
            ...$this->invoiceItemRules(),
            'cash_session_id' => ['required', 'uuid', Rule::exists('cash_sessions', 'id')->where('company_id', $companyId)],
            'suspended_document_id' => ['nullable', 'uuid', Rule::exists('documents', 'id')->where('company_id', $companyId)],
            'suspended_sale_id' => ['nullable', 'uuid', Rule::exists('pos_suspended_sales', 'id')->where('company_id', $companyId)],
            'is_final_consumer' => ['required', 'boolean'],
            'partner_id' => [
                Rule::requiredIf(fn (): bool => ! $this->boolean('is_final_consumer')),
                Rule::prohibitedIf(fn (): bool => $this->boolean('is_final_consumer')),
                'nullable', 'uuid', Rule::exists('partners', 'id')->where('company_id', $companyId),
            ],
            'payment_term_id' => ['nullable', 'uuid', Rule::exists('payment_terms', 'id')->where('company_id', $companyId)->where('active', true)],
            'credit_amount' => ['required', 'numeric', 'decimal:0,2', 'gte:0', 'max:999999999999.99'],
            'keep_excess_as_advance' => ['required', 'boolean'],
            'advance_allocations' => ['present', 'array', 'max:20'],
            'advance_allocations.*.payment_id' => ['required', 'uuid', 'distinct'],
            'advance_allocations.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'payments' => ['present', 'array', 'max:10'],
            'payments.*.payment_method_id' => ['required', 'uuid', Rule::exists('payment_methods', 'id')->where('company_id', $companyId)->where('active', true)],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'payments.*.received_amount' => ['sometimes', 'numeric', 'decimal:0,2', 'gt:0', 'max:999999999999.99'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
            'installments' => ['nullable', 'array', 'min:1', 'max:60'],
            'installments.*.due_date' => ['required', 'date', 'after_or_equal:today'],
            'installments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ];
    }

    /** @return array<int, Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $credit = (float) $this->input('credit_amount', 0);
            if ($credit > 0 && $this->boolean('is_final_consumer')) {
                $validator->errors()->add('credit_amount', 'Una venta a crédito requiere un cliente identificado.');
            }
            if ($credit > 0 && ! $this->filled('payment_term_id')) {
                $validator->errors()->add('payment_term_id', 'Selecciona un plazo para la parte a crédito.');
            }

            if (($this->boolean('keep_excess_as_advance') || $this->input('advance_allocations', []) !== [])
                && $this->boolean('is_final_consumer')) {
                $validator->errors()->add('partner_id', 'Los saldos a favor requieren un cliente identificado.');
            }

            $products = Product::query()->with('latestPrice')->whereIn('id', collect($this->input('items', []))->pluck('product_id'))->get()->keyBy('id');
            foreach ($this->input('items', []) as $index => $item) {
                $product = $products->get($item['product_id'] ?? null);
                $catalogPrice = $product?->latestPrice?->price;
                if ($product && $product->type !== 'service') {
                    if ($catalogPrice === null
                        || ! is_scalar($item['unit_price'] ?? null)
                        || ! preg_match('/^\d+(?:\.\d+)?$/D', (string) $item['unit_price'])
                        || ! BigDecimal::of((string) $item['unit_price'])->isEqualTo(BigDecimal::of((string) $catalogPrice))) {
                        $validator->errors()->add("items.{$index}.unit_price", 'Solo se puede cambiar el precio de un servicio. Los productos deben conservar su precio de catálogo.');
                    }
                }
                if ($product?->tax_id !== null && (string) ($item['tax_id'] ?? '') !== (string) $product->tax_id) {
                    $validator->errors()->add(
                        "items.{$index}.tax_id",
                        'El impuesto configurado en el producto no se puede reemplazar desde el punto de venta.',
                    );
                }
                if ((float) ($item['discount'] ?? 0) > 0 && ! $this->user()?->hasPermission('pos.discount')) {
                    $validator->errors()->add("items.{$index}.discount", 'No tienes permiso para aplicar descuentos.');
                }
            }
        }];
    }
}
