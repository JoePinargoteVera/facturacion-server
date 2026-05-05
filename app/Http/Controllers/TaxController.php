<?php

namespace App\Http\Controllers;

use App\Actions\Tax\CreateTaxAction;
use App\Actions\Tax\UpdateTaxAction;
use App\Http\Requests\Tax\StoreTaxRequest;
use App\Http\Requests\Tax\UpdateTaxRequest;
use App\Models\Tax;
use App\Support\ApiResponse;
use App\support\SerializedData;

class TaxController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $taxes = Tax::ative()->get()
            ->map(fn(Tax $tax) => SerializedData::serializeTax($tax));

        ApiResponse::success('Taxes obtenidos con exito', $taxes);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(StoreTaxRequest $request, CreateTaxAction $action)
    {
        $data = $request->validated();
        $tax = $action->execute($data);

        return ApiResponse::success('Impuesto creado con exito', SerializedData::serializeTax($tax));
    }

    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $tax = Tax::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Impuesto obtenido con exito', SerializedData::serializeTax($tax));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UpdateTaxRequest $request, UpdateTaxAction $action, mixed $id)
    {
        $tax = Tax::active()->where('id', $id)->firstOrFail();
        $data = $request->validated();
        $updatedTax = $action->execute($tax, $data);

        return ApiResponse::success('Impuesto actulizado con exito', SerializedData::serializeTax($updatedTax));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function softDelete(mixed $id)
    {
        $tax = Tax::active()->where('id', $id)->firstOrFail();
        $tax->Update(['active' => false]);

        return ApiResponse::success('Impuesto eliminado con exito');
    }
}
