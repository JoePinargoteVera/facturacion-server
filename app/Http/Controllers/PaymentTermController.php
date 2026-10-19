<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Catalog\SaveCompanyCatalog;
use App\Contracts\CompanyCatalogStore;
use App\Domain\Catalog\CatalogDefinition;
use App\Http\Requests\Catalog\SavePaymentTermRequest;
use App\Http\Resources\PaymentTermResource;
use App\Models\PaymentTerm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PaymentTermController extends Controller
{
    public function __construct(private readonly CompanyCatalogStore $catalogs) {}

    public function index(Request $request): JsonResponse
    {
        $items = $this->catalogs->all($this->definition(), (string) $request->user()->company_id);

        return response()->json(['data' => PaymentTermResource::collection($items)->resolve($request)]);
    }

    public function store(SavePaymentTermRequest $request, SaveCompanyCatalog $save): JsonResponse
    {
        $record = $save->execute($this->definition(), $request->companyId(), $request->validated());

        return response()->json(['message' => 'Plazo de pago creado.', 'data' => (new PaymentTermResource($record))->resolve($request)], 201);
    }

    public function update(SavePaymentTermRequest $request, PaymentTerm $paymentTerm, SaveCompanyCatalog $save): JsonResponse
    {
        $record = $save->execute($this->definition(), $request->companyId(), $request->validated(), $paymentTerm);

        return response()->json(['message' => 'Plazo de pago actualizado.', 'data' => (new PaymentTermResource($record))->resolve($request)]);
    }

    private function definition(): CatalogDefinition
    {
        return new CatalogDefinition(PaymentTerm::class, ['active' => 'desc', 'days' => 'asc', 'name' => 'asc'], []);
    }
}
