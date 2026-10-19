<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\CashRegister;
use App\Models\Company;
use App\Models\Product;
use Illuminate\Support\Str;

final class CompanyCodeGenerator
{
    public function productSku(string $companyId, string $name): string
    {
        $prefix = strtoupper(trim(substr(Str::slug($name), 0, 24), '-'));

        return $this->next($companyId, 'product', $prefix !== '' ? $prefix : 'PRODUCTO', 3);
    }

    public function cashRegister(string $companyId): string
    {
        return $this->next($companyId, 'cash_register', 'CAJ', 3);
    }

    private function next(string $companyId, string $kind, string $prefix, int $digits): string
    {
        // Both creation paths call this inside a transaction. Serializing on
        // the company row prevents concurrent requests from choosing the same code.
        Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();

        $existingCodes = $kind === 'product'
            ? Product::query()->where('company_id', $companyId)
                ->whereRaw('LOWER(sku) LIKE ?', [strtolower($prefix).'-%'])->pluck('sku')
            : CashRegister::query()->where('company_id', $companyId)
                ->whereRaw('LOWER(code) LIKE ?', [strtolower($prefix).'-%'])->pluck('code');

        $lastNumber = 0;
        foreach ($existingCodes as $code) {
            if (preg_match('/^'.preg_quote($prefix, '/').'-(\d+)$/i', (string) $code, $matches)) {
                $lastNumber = max($lastNumber, (int) $matches[1]);
            }
        }

        return $prefix.'-'.str_pad((string) ($lastNumber + 1), $digits, '0', STR_PAD_LEFT);
    }
}
