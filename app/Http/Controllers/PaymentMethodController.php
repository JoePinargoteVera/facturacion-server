<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Catalog\SaveCompanyCatalog;
use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use App\Http\Requests\Catalog\SavePaymentMethodRequest;
use App\Http\Resources\PaymentMethodResource;
use App\Models\PaymentMethod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentMethodController extends Controller
{
    public function __construct(private readonly CompanyCatalogStore $catalogs) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->catalogs->all($this->definition(), (string) $request->user()->company_id);

        return response()->json(['data' => PaymentMethodResource::collection($items)->resolve($request)]);
    }

    public function store(SavePaymentMethodRequest $request, SaveCompanyCatalog $save): JsonResponse
    {
        $record = $save->execute($this->definition(), $request->companyId(), $request->validated());

        return response()->json(['message' => 'Forma de pago creada.', 'data' => (new PaymentMethodResource($record))->resolve($request)], 201);
    }

    public function update(SavePaymentMethodRequest $request, PaymentMethod $paymentMethod, SaveCompanyCatalog $save): JsonResponse
    {
        $record = $save->execute($this->definition(), $request->companyId(), $request->validated(), $paymentMethod);

        return response()->json(['message' => 'Forma de pago actualizada.', 'data' => (new PaymentMethodResource($record))->resolve($request)]);
    }

    private function definition(): CatalogDefinition
    {
        return new CatalogDefinition(PaymentMethod::class, ['active' => 'desc', 'name' => 'asc'], ['type' => 'other', 'affects_cash' => false, 'requires_reference' => false]);
    }
}
