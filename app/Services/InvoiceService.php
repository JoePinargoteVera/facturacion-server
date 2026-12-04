<?php

namespace App\Services;

use App\Domain\Billing\Calculation\InvoiceCalculator;
use App\Models\Company;
use App\Models\Document;
use App\Models\Sequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class InvoiceService
{
    public function __construct(private readonly InvoiceCalculator $calculator) {}

    public function calculateTotals(Document $doc): Document
    {
        $doc->loadMissing('items.tax');

        if ($doc->items->isEmpty()) {
            throw new RuntimeException('No se puede calcular totales: la factura no tiene items.');
        }

        $calculation = $this->calculator->calculate(
            $doc->items->map(static fn ($item): array => [
                'product_id' => $item->product_id,
                'tax_id' => $item->tax_id,
                'description' => $item->description,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) ($item->source_unit_price ?? $item->unit_price),
                'discount' => (string) ($item->source_discount ?? $item->discount ?? '0'),
                'tax_included' => (bool) $item->tax_included,
                'tax_rate' => (string) ($item->tax_rate ?? $item->tax?->percentage ?? '0'),
                'tax_name' => $item->tax?->name,
                'tax_sri_code' => $item->tax?->sri_code,
            ])->values()->all(),
            (string) $doc->currency,
        );

        foreach ($calculation->lines as $line) {
            $doc->items[$line->index]->forceFill([
                'source_unit_price' => $line->sourceUnitPrice,
                'source_discount' => $line->sourceDiscount,
                'tax_included' => $line->taxIncluded,
                'unit_price' => $line->unitPrice,
                'discount' => $line->discount,
                'subtotal' => $line->subtotal,
                'tax_rate' => $line->taxRate,
                'tax_amount' => $line->taxAmount,
                'total' => $line->total,
            ])->save();
        }

        $doc->forceFill([
            'discount_total' => $calculation->discountTotal,
            'subtotal' => $calculation->subtotal,
            'tax_total' => $calculation->taxTotal,
            'total' => $calculation->total,
        ])->save();

        return $doc->refresh();
    }

    public function reserveInvoiceNumberData(string $companyId, string $documentType = 'invoice'): array
    {
        return DB::transaction(function () use ($companyId, $documentType): array {
            $sequence = $this->resolveOrCreateInvoiceSequenceForUpdate($companyId, $documentType);
            $nextNumber = (int) $sequence->current_number + 1;

            if ($nextNumber > 999999999) {
                throw new RuntimeException('La secuencia de facturas alcanzo el limite de nueve digitos.');
            }

            $sequence->forceFill(['current_number' => $nextNumber])->save();

            return [
                'sequential' => str_pad((string) $nextNumber, 9, '0', STR_PAD_LEFT),
                'establishment' => str_pad((string) $sequence->establishment, 3, '0', STR_PAD_LEFT),
                'emission_point' => str_pad((string) $sequence->emission_point, 3, '0', STR_PAD_LEFT),
            ];
        });
    }

    public function syncAuthorizedInvoiceSequence(Document $doc): void
    {
        if ($doc->type !== 'invoice') {
            return;
        }

        $sequentialNumber = $this->extractSequentialNumber((string) $doc->number);
        if ($sequentialNumber === null) {
            return;
        }

        DB::transaction(function () use ($doc, $sequentialNumber) {
            $sequence = Sequence::query()
                ->where('company_id', $doc->company_id)
                ->where('document_type', 'invoice')
                ->where('establishment', $doc->establishment ?: '001')
                ->where('emission_point', $doc->emission_point ?: '001')
                ->lockForUpdate()
                ->first();
            if (! $sequence) {
                return;
            }
            $currentNumber = (int) $sequence->current_number;

            if ($sequentialNumber > $currentNumber) {
                $sequence->forceFill(['current_number' => $sequentialNumber])->save();
            }
        });
    }

    public function generateAccessKey(
        Document $doc,
        string $establishment,
        string $emissionPoint,
        string $sequential
    ): string {
        $doc->loadMissing('company');
        $company = $doc->company;

        if (! $company) {
            throw new RuntimeException('La factura no tiene compania asociada para generar clave de acceso.');
        }

        $issueDate = $doc->issue_date instanceof Carbon
            ? $doc->issue_date
            : Carbon::parse($doc->issue_date ?? now());

        $ruc = preg_replace('/\D/', '', (string) $company->ruc);
        if (strlen((string) $ruc) !== 13) {
            throw new RuntimeException('La compania debe tener un RUC valido de 13 digitos.');
        }

        $environmentCode = $this->resolveEnvironmentCode($company);
        $numericCode = str_pad((string) random_int(0, 99999999), 8, '0', STR_PAD_LEFT);
        $emissionType = '1';

        $base = $issueDate->format('dmY')
            .match ($doc->type) {
                'invoice' => '01',
                'credit_note' => '04',
                default => throw new RuntimeException('Tipo de comprobante no soportado para clave de acceso.'),
            }
        .$ruc
        .$environmentCode
        .$establishment
        .$emissionPoint
        .$sequential
        .$numericCode
        .$emissionType;

        return $base.$this->modulo11($base);
    }

    private function resolveOrCreateInvoiceSequenceForUpdate(string $companyId, string $documentType = 'invoice'): Sequence
    {
        $company = Company::query()
            ->whereKey($companyId)
            ->lockForUpdate()
            ->first();

        if (! $company) {
            throw new RuntimeException("No existe la compania {$companyId} para crear la secuencia de facturas.");
        }

        $sequence = Sequence::query()
            ->where('company_id', $companyId)
            ->where('document_type', $documentType)
            ->where('active', true)
            ->lockForUpdate()
            ->first();

        if ($sequence) {
            return $sequence;
        }

        if ($company->environment === 'prod') {
            if ($documentType === 'credit_note') {
                throw new RuntimeException('Configura una secuencia activa de notas de crédito antes de emitir en producción.');
            }
            throw new RuntimeException('Configura el establecimiento, punto de emisión y último secuencial antes de emitir facturas en producción.');
        }

        return Sequence::query()->create([
            'id' => (string) Str::uuid(),
            'company_id' => $companyId,
            'document_type' => $documentType,
            'establishment' => '001',
            'emission_point' => '001',
            'active' => true,
            'current_number' => 0,
        ]);
    }

    private function extractSequentialNumber(string $number): ?int
    {
        if (preg_match('/(?:^|-)\d{1,9}$/', $number, $matches) !== 1) {
            return null;
        }

        return (int) ltrim($matches[0], '-');
    }

    private function resolveEnvironmentCode(Company $company): string
    {
        return strtolower((string) $company->environment) === 'prod' ? '2' : '1';
    }

    private function modulo11(string $base): int
    {
        $factor = 2;
        $sum = 0;

        for ($i = strlen($base) - 1; $i >= 0; $i--) {
            $sum += ((int) $base[$i]) * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }

        $digit = 11 - ($sum % 11);

        if ($digit === 11) {
            return 0;
        }

        if ($digit === 10) {
            return 1;
        }

        return $digit;
    }
}
