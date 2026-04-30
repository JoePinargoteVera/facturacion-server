<?php

namespace App\support;

use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Sequence;
use App\Models\Tax;

Class SerializedData
{
    public static  function serializeCompany(Company $company): array
    {
        return [
            'id' => $company->id,
            'name' => $company->name,
            'trade_name' => $company->trade_name,
            'ruc' => $company->ruc,
            'email' => $company->email,
            'phone' => $company->phone,
            'address' => $company->address,
            'environment' => $company->environment,
            'created_at' => optional($company->created_at)->toDateTimeString(),
            'updated_at' => optional($company->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializePartner(Partner $partner): array
    {
        return [
            'id' => $partner->id,
            'company_id' => $partner->company_id,
            'type' => $partner->type,
            'name' => $partner->name,
            'identification_type' => $partner->identification_type,
            'identification' => $partner->identification,
            'email' => $partner->email,
            'phone' => $partner->phone,
            'address' => $partner->address,
            'created_at' => optional($partner->created_at)->toDateTimeString(),
            'updated_at' => optional($partner->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeTax(Tax $tax): array
    {
        return [
            'id' => $tax->id,
            'company_id' => $tax->company_id,
            'name' => $tax->name,
            'percentage' => (float) $tax->percentage,
            'sri_code' => $tax->sri_code,
            'is_active' => (bool) $tax->is_active,
            'created_at' => optional($tax->created_at)->toDateTimeString(),
            'updated_at' => optional($tax->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'company_id' => $product->company_id,
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $product->sku,
            'category_id' => $product->category_id,
            'price' => $product->price !== null ? (float) $product->price : null,
            'cost' => $product->cost !== null ? (float) $product->cost : null,
            'is_service' => (bool) $product->is_service,
            'created_at' => optional($product->created_at)->toDateTimeString(),
            'updated_at' => optional($product->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeSequence(Sequence $sequence): array
    {
        return [
            'id' => $sequence->id,
            'company_id' => $sequence->company_id,
            'document_type' => $sequence->document_type,
            'establishment' => $sequence->establishment,
            'emission_point' => $sequence->emission_point,
            'current_number' => (int) $sequence->current_number,
            'created_at' => optional($sequence->created_at)->toDateTimeString(),
            'updated_at' => optional($sequence->updated_at)->toDateTimeString(),
        ];
    }

    public static function serializeCertificate(DigitalCertificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'company_id' => $certificate->company_id,
            'alias' => $certificate->alias,
            'keystore_type' => $certificate->keystore_type,
            'full_chain' => (bool) $certificate->full_chain,
            'is_active' => (bool) $certificate->is_active,
            'expires_at' => optional($certificate->expires_at)->toDateString(),
            'created_at' => optional($certificate->created_at)->toDateTimeString(),
            'updated_at' => optional($certificate->updated_at)->toDateTimeString(),
        ];
    }

}
