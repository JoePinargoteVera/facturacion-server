<?php

namespace App\Http\Controllers;

use App\Actions\Partner\CreatePartnerAction;
use App\Actions\Partner\UpdatePartnerAction;
use App\Http\Requests\Partner\StorePartnerRequest;
use App\Http\Requests\Partner\UpdatePartnerRequest;
use App\Models\Partner;
use App\Support\ApiResponse;
use App\support\SerializedData;

class PartnerController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $partners = Partner::active()
            ->get()->map(fn(Partner $partner) => SerializedData::serializePartner($partner));

        return ApiResponse::success('Partners obtenidos con exito', $partners);
    }

    /**
     * Show the form for creating a new resource.
     */

    public function create(StorePartnerRequest $request, CreatePartnerAction $action)
    {
        $data = $request->validated();
        $partner = $action->execute($data);

        return ApiResponse::success('Partner creado con exito', SerializedData::serializePartner($partner));
    }

    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $partner = Partner::active()->where('id', $id)->firstOrFail();

        return ApiResponse::success('Partner obtenido con exito', SerializedData::serializePartner($partner));
    }

    /**
     * Show the form for editing the specified resource.
     */

    public function edit(UpdatePartnerRequest $request, UpdatePartnerAction $action, mixed $id)
    {
        $data = $request->validated();
        $partner = Partner::active()->where('id', $id)->firstOrFail();
        $updatedPartner = $action->execute($partner, $data);

        return ApiResponse::success('Partner actualizado con exito', SerializedData::serializePartner($updatedPartner));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function softDelete(mixed $id)
    {
        $partner = Partner::active()->where('id', $id)->firstOrFail();
        $partner->Update(['active' => false]);

        return ApiResponse::success('Partner eliminado con exito');
    }
}
