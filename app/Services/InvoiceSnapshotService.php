<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Partner;
use App\Models\PaymentMethod;
use App\Models\PaymentTerm;
use App\Models\Product;
use App\Models\Tax;
use Illuminate\Support\Collection;

final class InvoiceSnapshotService
{
    /** @return array<string, mixed> */
    public function capture(Document $document): array
    {
        $document->loadMissing(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);

        return [
            'version' => 1,
            'captured_at' => now()->toISOString(),
            'document' => $this->only($document, [
                'id', 'company_id', 'partner_id', 'payment_method_id', 'sale_condition', 'payment_term_id', 'is_final_consumer', 'type', 'number', 'access_key', 'establishment',
                'emission_point', 'issue_date', 'due_date', 'payment_terms_days', 'payment_schedule',
                'discount_total', 'subtotal', 'tax_total', 'total', 'currency',
                'original_document_id', 'credit_note_kind', 'credit_note_reason', 'credit_note_reference',
            ]),
            'company' => $document->company ? $this->only($document->company, [
                'id', 'name', 'trade_name', 'ruc', 'email', 'phone', 'address', 'environment',
            ]) : null,
            'partner' => $document->partner ? $this->only($document->partner, [
                'id', 'company_id', 'type', 'name', 'identification_type', 'identification',
                'email', 'phone', 'address',
            ]) : null,
            'payment_method' => $document->paymentMethod ? $this->only($document->paymentMethod, [
                'id', 'company_id', 'name', 'sri_code', 'active',
            ]) : null,
            'payment_term' => $document->paymentTerm ? $this->only($document->paymentTerm, [
                'id', 'company_id', 'name', 'days', 'active',
            ]) : null,
            'items' => $document->items->map(fn (DocumentItem $item): array => [
                ...$this->only($item, [
                    'id', 'document_id', 'product_id', 'tax_id', 'description', 'quantity',
                    'source_unit_price', 'source_discount', 'tax_included', 'unit_price', 'discount',
                    'subtotal', 'tax_rate', 'tax_amount', 'total',
                    'unit_cost_snapshot', 'cost_total_snapshot', 'cost_snapshot_source',
                    'cost_snapshot_estimated', 'cost_snapshot_at',
                ]),
                'product' => $item->product ? $this->only($item->product, ['id', 'name', 'description', 'sku', 'type']) : null,
                'tax' => $item->tax ? $this->only($item->tax, ['id', 'name', 'percentage', 'sri_code']) : null,
            ])->values()->all(),
        ];
    }

    public function forXml(Document $document): Document
    {
        $snapshot = $document->issued_snapshot;

        if (! is_array($snapshot) || ! is_array($snapshot['document'] ?? null)) {
            return $document;
        }

        $xmlDocument = clone $document;
        $xmlDocument->forceFill($snapshot['document']);

        if (is_array($snapshot['company'] ?? null)) {
            $xmlDocument->setRelation('company', (new Company)->forceFill($snapshot['company']));
        }

        if (is_array($snapshot['partner'] ?? null)) {
            $xmlDocument->setRelation('partner', (new Partner)->forceFill($snapshot['partner']));
        }

        if (is_array($snapshot['payment_method'] ?? null)) {
            $xmlDocument->setRelation('paymentMethod', (new PaymentMethod)->forceFill($snapshot['payment_method']));
        }

        if (is_array($snapshot['payment_term'] ?? null)) {
            $xmlDocument->setRelation('paymentTerm', (new PaymentTerm)->forceFill($snapshot['payment_term']));
        }

        $items = collect($snapshot['items'] ?? [])->map(function (mixed $data): DocumentItem {
            $data = is_array($data) ? $data : [];
            $item = (new DocumentItem)->forceFill(collect($data)->except(['product', 'tax'])->all());

            if (is_array($data['product'] ?? null)) {
                $item->setRelation('product', (new Product)->forceFill($data['product']));
            }

            if (is_array($data['tax'] ?? null)) {
                $item->setRelation('tax', (new Tax)->forceFill($data['tax']));
            }

            return $item;
        });

        /** @var Collection<int, DocumentItem> $items */
        $xmlDocument->setRelation('items', $items);

        return $xmlDocument;
    }

    /** @param list<string> $keys
     * @return array<string, mixed>
     */
    private function only(object $model, array $keys): array
    {
        /** @var array<string, mixed> $attributes */
        $attributes = $model->only($keys);

        return $attributes;
    }
}
