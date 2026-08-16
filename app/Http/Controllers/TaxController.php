<?php

namespace App\Http\Controllers;

use App\Actions\Tax\CreateTaxAction;
use App\Actions\Tax\UpdateTaxAction;
use App\Http\Requests\Tax\StoreTaxRequest;
use App\Http\Requests\Tax\UpdateTaxRequest;
use App\Models\Tax;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\Request;

class TaxController extends Controller
{
    public function index()
    {
        $taxes = Tax::active()->get()
            ->map(fn(Tax $tax) => SerializedData::serializeTax($tax));

        return ApiResponse::success('Impuestos obtenidos con exito', $taxes);
    }

    public function create(StoreTaxRequest $request, CreateTaxAction $action)
    {
        $data = $request->validated();
        $tax = $action->execute($data);

        return ApiResponse::success('Impuesto creado con exito', SerializedData::serializeTax($tax), 201);
    }

    public function show(mixed $id)
    {
        $tax = Tax::active()
            ->where('id', $id)
            ->firstOrFail();

        return ApiResponse::success('Impuesto obtenido con exito', SerializedData::serializeTax($tax));
    }

    public function edit(mixed $id, UpdateTaxRequest $request, UpdateTaxAction $action)
    {
        $tax = Tax::active()->where('id', $id)
            ->firstOrFail();

        $updatedTax = $action->execute($tax, $request->validated());

        return ApiResponse::success('Impuesto actualizado con exito', SerializedData::serializeTax($updatedTax));
    }

    public function softDelete(mixed $id)
    {
        $tax = Tax::query()
            ->where('active', true)
            ->whereKey($id)
            ->firstOrFail();

        $tax->update(['active' => false]);

        return ApiResponse::success('Impuesto eliminado con exito');
    }
}
