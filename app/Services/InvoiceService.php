<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Sequence;
use Illuminate\Support\Carbon;
use RuntimeException;

class InvoiceService
{
    public function calculateTotals(Document $doc): Document
    {
        $doc->loadMissing('items.tax');

        if ($doc->items->isEmpty()) {
            throw new RuntimeException('No se puede calcular totales: la factura no tiene items.');
        }

        $subtotal = 0.0;
        $taxTotal = 0.0;

        foreach ($doc->items as $item) {
            $lineSubtotal = $this->calculateItemSubtotal($item);
            $taxRate = $item->tax ? (float) $item->tax->percentage : 12.0;
            $lineTax = round($lineSubtotal * ($taxRate / 100), 2);

            if ((float) $item->subtotal !== $lineSubtotal) {
                $item->forceFill(['subtotal' => $lineSubtotal])->save();
            }

            $subtotal += $lineSubtotal;
            $taxTotal += $lineTax;
        }

        $subtotal = round($subtotal, 2);
        $taxTotal = round($taxTotal, 2);
        $total = round($subtotal + $taxTotal, 2);

        $doc->forceFill([
            'subtotal' => $subtotal,
            'tax_total' => $taxTotal,
            'total' => $total,
        ])->save();

        return $doc->refresh();
    }

    public function reserveInvoiceNumberData(string $companyId): array
    {
        $sequence = Sequence::where('company_id', $companyId)
            ->where('document_type', 'invoice')
            ->lockForUpdate()
            ->first();

        if (!$sequence) {
            throw new RuntimeException("No existe secuencia configurada para facturas en la compania {$companyId}.");
        }

        $nextNumber = (int) $sequence->current_number + 1;
        $sequence->forceFill(['current_number' => $nextNumber])->save();

        return [
            'sequential' => str_pad((string) $nextNumber, 9, '0', STR_PAD_LEFT),
            'establishment' => str_pad((string) $sequence->establishment, 3, '0', STR_PAD_LEFT),
            'emission_point' => str_pad((string) $sequence->emission_point, 3, '0', STR_PAD_LEFT),
        ];
    }

    public function generateAccessKey(
        Document $doc,
        string $establishment,
        string $emissionPoint,
        string $sequential
    ): string
    {
        $doc->loadMissing('company');
        $company = $doc->company;

        if (!$company) {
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
            . '01'
            . $ruc
            . $environmentCode
            . $establishment
            . $emissionPoint
            . $sequential
            . $numericCode
            . $emissionType;

        return $base . $this->modulo11($base);
    }

    private function calculateItemSubtotal(DocumentItem $item): float
    {
        $quantity = (float) $item->quantity;
        $unitPrice = (float) $item->unit_price;
        $discount = (float) ($item->discount ?? 0);

        $lineSubtotal = ($quantity * $unitPrice) - $discount;
        if ($lineSubtotal < 0) {
            $lineSubtotal = 0;
        }

        return round($lineSubtotal, 2);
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
