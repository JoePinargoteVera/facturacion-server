<?php

namespace App\Http\Controllers\Billing;

use App\Actions\Billing\CreateCompanyAction;
use App\Actions\Billing\CreateOrUpdateSequenceAction;
use App\Actions\Billing\CreatePartnerAction;
use App\Actions\Billing\CreateProductAction;
use App\Actions\Billing\CreateTaxAction;
use App\Actions\Billing\RegisterDigitalCertificateAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\StoreCompanyRequest;
use App\Http\Requests\Billing\StoreDigitalCertificateRequest;
use App\Http\Requests\Billing\StorePartnerRequest;
use App\Http\Requests\Billing\StoreProductRequest;
use App\Http\Requests\Billing\StoreSequenceRequest;
use App\Http\Requests\Billing\StoreTaxRequest;
use App\Models\Company;
use App\Models\DigitalCertificate;
use App\Models\Partner;
use App\Models\Product;
use App\Models\Sequence;
use App\Models\Tax;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BillingSetupController extends Controller
{
    public function storeCompany(StoreCompanyRequest $request, CreateCompanyAction $action)
    {
        try {
            $data = $request->validated();

            $company = $action->execute($data);

            return response()->json([
                'message' => 'Compañía creada.',
                'data' => $this->serializeCompany($company),
            ], 201);

        } catch (Throwable $th) {
            report($th);

            return response()->json([
                'message' => 'No se pudo crear la compañía.',
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR,
            ], 500);
        }
    }

    public function listCompanies(Request $request): JsonResponse
    {
        $items = Company::query()
            ->whereKey($request->user()->company_id)
            ->orderBy('name')
            ->get()
            ->map(fn (Company $company) => $this->serializeCompany($company));

        return response()->json(['data' => $items]);
    }

    public function storePartner(StorePartnerRequest $request, CreatePartnerAction $action): JsonResponse
    {
        $partner = $action->execute($request->validated());

        return response()->json([
            'message' => 'Cliente/proveedor creado.',
            'data' => $this->serializePartner($partner),
        ], 201);
    }

    public function listPartners(Request $request): JsonResponse
    {
        $query = Partner::query()
            ->where('company_id', $request->user()->company_id)
            ->with('roles')
            ->when($request->filled('role'), fn ($query) => $query->whereHas(
                'roles',
                fn ($roles) => $roles->where('role', $request->query('role'))->where('active', true),
            ))
            ->orderBy('name');

        $items = $query->get()->map(fn (Partner $partner) => $this->serializePartner($partner));

        return response()->json(['data' => $items]);
    }

    public function storeTax(StoreTaxRequest $request, CreateTaxAction $action): JsonResponse
    {
        $tax = $action->execute($request->validated());

        return response()->json([
            'message' => 'Impuesto creado.',
            'data' => $this->serializeTax($tax),
        ], 201);
    }

    public function listTaxes(Request $request): JsonResponse
    {
        $query = Tax::query()
            ->where('company_id', $request->user()->company_id)
            ->orderBy('name');

        $items = $query->get()->map(fn (Tax $tax) => $this->serializeTax($tax));

        return response()->json(['data' => $items]);
    }

    public function storeProduct(StoreProductRequest $request, CreateProductAction $action): JsonResponse
    {
        $product = $action->execute($request->validated());

        return response()->json([
            'message' => 'Producto/servicio creado.',
            'data' => $this->serializeProduct($product),
        ], 201);
    }

    public function listProducts(Request $request): JsonResponse
    {
        $query = Product::query()
            ->with(['category:id,name', 'tax:id,name,percentage,sri_code', 'baseUnit', 'latestPrice', 'latestCost'])
            ->where('company_id', $request->user()->company_id)
            ->orderBy('name');

        $items = $query->get()->map(fn (Product $product) => $this->serializeProduct($product));

        return response()->json(['data' => $items]);
    }

    public function storeSequence(StoreSequenceRequest $request, CreateOrUpdateSequenceAction $action): JsonResponse
    {
        $data = $request->validated();
        if (! Hash::check($data['admin_password'], $request->user()->password)) {
            throw ValidationException::withMessages(['admin_password' => 'La contraseña de administrador no es correcta.']);
        }
        unset($data['admin_password']);
        $sequence = $action->execute($data);

        return response()->json([
            'message' => 'Secuencia configurada.',
            'data' => $this->serializeSequence($sequence),
        ], 201);
    }

    public function listSequences(Request $request): JsonResponse
    {
        $query = Sequence::query()
            ->where('company_id', $request->user()->company_id)
            ->orderBy('document_type');

        $items = $query->get()->map(fn (Sequence $sequence) => $this->serializeSequence($sequence));

        return response()->json(['data' => $items]);
    }

    public function storeCertificate(
        StoreDigitalCertificateRequest $request,
        RegisterDigitalCertificateAction $action
    ): JsonResponse {
        try {
            $certificate = $action->execute($request->validated());

            return response()->json([
                'message' => 'Certificado digital registrado.',
                'data' => $this->serializeCertificate($certificate),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'No se pudo registrar el certificado digital.',
            ], 500);
        }
    }

    public function listCertificates(Request $request): JsonResponse
    {
        $query = DigitalCertificate::query()
            ->where('company_id', $request->user()->company_id)
            ->orderByDesc('created_at');

        $items = $query->get()->map(fn (DigitalCertificate $certificate) => $this->serializeCertificate($certificate));

        return response()->json(['data' => $items]);
    }

    private function serializeCompany(Company $company): array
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
            'allow_credit_sales' => (bool) $company->allow_credit_sales,
            'created_at' => optional($company->created_at)->toDateTimeString(),
            'updated_at' => optional($company->updated_at)->toDateTimeString(),
        ];
    }

    private function serializePartner(Partner $partner): array
    {
        $partner->loadMissing('roles');

        return [
            'id' => $partner->id,
            'company_id' => $partner->company_id,
            'type' => $partner->type,
            'roles' => $partner->roles->where('active', true)->pluck('role')->values()->all(),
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

    private function serializeTax(Tax $tax): array
    {
        return [
            'id' => $tax->id,
            'company_id' => $tax->company_id,
            'name' => $tax->name,
            'percentage' => (float) $tax->percentage,
            'sri_code' => $tax->sri_code,
            'active' => (bool) $tax->active,
            'created_at' => optional($tax->created_at)->toDateTimeString(),
            'updated_at' => optional($tax->updated_at)->toDateTimeString(),
        ];
    }

    private function serializeProduct(Product $product): array
    {
        return [
            'id' => $product->id,
            'company_id' => $product->company_id,
            'name' => $product->name,
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'category_id' => $product->category_id,
            'category_name' => $product->category?->name,
            'type' => $product->type,
            'base_unit_id' => $product->base_unit_id,
            'base_unit' => $product->baseUnit ? [
                'id' => $product->baseUnit->id,
                'code' => $product->baseUnit->code,
                'name' => $product->baseUnit->name,
                'symbol' => $product->baseUnit->symbol,
                'decimal_precision' => (int) $product->baseUnit->decimal_precision,
            ] : null,
            'track_inventory' => (bool) $product->track_inventory,
            'allow_fractional_quantity' => (bool) $product->allow_fractional_quantity,
            'track_batches' => (bool) $product->track_batches,
            'track_expiration' => (bool) $product->track_expiration,
            'track_serial_numbers' => (bool) $product->track_serial_numbers,
            'active' => (bool) $product->active,
            'tax_id' => $product->tax_id,
            'tax_included' => (bool) $product->tax_included,
            'price' => $product->latestPrice?->price !== null ? (string) $product->latestPrice->price : null,
            'cost' => $product->latestCost?->cost !== null ? (string) $product->latestCost->cost : null,
            'currency' => $product->latestPrice?->currency,
            'created_at' => optional($product->created_at)->toDateTimeString(),
            'updated_at' => optional($product->updated_at)->toDateTimeString(),
        ];
    }

    private function serializeSequence(Sequence $sequence): array
    {
        return [
            'id' => $sequence->id,
            'company_id' => $sequence->company_id,
            'document_type' => $sequence->document_type,
            'establishment' => $sequence->establishment,
            'emission_point' => $sequence->emission_point,
            'current_number' => (int) $sequence->current_number,
            'active' => (bool) $sequence->active,
            'created_at' => optional($sequence->created_at)->toDateTimeString(),
            'updated_at' => optional($sequence->updated_at)->toDateTimeString(),
        ];
    }

    private function serializeCertificate(DigitalCertificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'company_id' => $certificate->company_id,
            'alias' => $certificate->alias,
            'keystore_type' => $certificate->keystore_type,
            'fingerprint' => $certificate->fingerprint,
            'serial_number' => $certificate->serial_number,
            'subject' => $certificate->subject,
            'issuer' => $certificate->issuer,
            'issued_at' => optional($certificate->issued_at)->toDateTimeString(),
            'full_chain' => (bool) $certificate->full_chain,
            'is_active' => (bool) $certificate->is_active,
            'expires_at' => optional($certificate->expires_at)->toDateString(),
            'created_at' => optional($certificate->created_at)->toDateTimeString(),
            'updated_at' => optional($certificate->updated_at)->toDateTimeString(),
        ];
    }
}
