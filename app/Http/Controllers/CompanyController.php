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
use Illuminate\Support\Facades\DB;

class CompanyController extends Controller
{
    public function create(StoreCompanyRequest $request, CreateCompanyAction $action)
    {

            $data = $request->validated();
            $company = $action->execute($data);

            return ApiResponse::success('compañia creada con exito', SerializedData::serializeCompany($company));

    }

    public function index()
    {
        $items = Company::query()
            ->orderBy('name')
            ->get()
            ->map(fn(Company $company) => SerializedData::serializeCompany($company));

        return ApiResponse::success('Compañias obtenidas con exito', $items, Response::HTTP_OK);
    }

    /**
     * Display the specified resource.
     */
    public function show(mixed $id)
    {
        $company = Company::findOrFail($id);

        return ApiResponse::success('Compañia obtenida con exito', SerializedData::serializeCompany($company), Response::HTTP_OK);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UpdateCompanyRequest $request, UpdateCompanyAction $action, mixed $id)
    {
        $data = $request->validated();
        // dd($data);
        // dd($request->all());

        $company = Company::findOrFail($id);
        $company = $action->execute($company, $data);


        return ApiResponse::success('compañia actualizada con exito', SerializedData::serializeCompany($company));
    }


    /**
     * Remove the specified resource from storage.
     */
    public function softDelete(mixed $id)
    {


            $compañia = Company::find($id);
            $compañia->updateOrFail('active', false);

            return ApiResponse::success('compañia eliminada con exito');

    }

}
