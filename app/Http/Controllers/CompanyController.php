<?php

namespace App\Http\Controllers;

use App\Actions\Billing\CreateCompanyAction;
use App\Actions\Company\UpdateCompanyAction;
use App\Http\Requests\Company\StoreCompanyRequest;
use App\Http\Requests\Company\UpdateCompanyRequest;
use App\Models\Company;
use App\Support\ApiResponse;
use App\support\SerializedData;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CompanyController extends Controller
{
    public function create(StoreCompanyRequest $request, CreateCompanyAction $action)
    {
        $data = $request->validated();
        $company = $action->execute($data);

        return ApiResponse::success('compañia creada con exito', SerializedData::serializeCompany($company));
    }

    public function index(Request $request)
    {
        $items = Company::query()
            ->whereKey($request->user()->company_id)
            ->orderBy('name', 'asc')
            ->get()
            ->map(fn (Company $company) => SerializedData::serializeCompany($company));

        return ApiResponse::success('Compañias obtenidas con exito', $items, Response::HTTP_OK);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, mixed $id)
    {
        $company = Company::query()->whereKey($request->user()->company_id)->whereKey($id)->firstOrFail();

        return ApiResponse::success('Compañia obtenida con exito', SerializedData::serializeCompany($company), Response::HTTP_OK);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UpdateCompanyRequest $request, UpdateCompanyAction $action, mixed $id)
    {
        $data = $request->validated();
        $company = Company::query()->whereKey($request->user()->company_id)->whereKey($id)->firstOrFail();
        $companyUpdated = $action->execute($company, $data);

        return ApiResponse::success('compañia actualizada con exito', SerializedData::serializeCompany($companyUpdated));
    }

    public function softDelete(mixed $id)
    {
        $compañia = Company::active()->where('id', $id)->firstOrFail();
        $compañia->updateOrFail('active', false);

        return ApiResponse::success('compañia eliminada con exito');
    }
}
