<?php

namespace App\Http\Controllers;

use App\Actions\Billing\CreateCompanyAction;
use App\Http\Requests\StoreCompanyRequest;
use App\Http\Requests\UpdateCompanyRequest;
use App\Models\Company;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class CompanyController extends Controller
{
    public function create(StoreCompanyRequest $request, CreateCompanyAction $action)
    {
        try {
            DB::beginTransaction();
            $data = $request->validated();

            $company = $action->execute($data);

            DB::commit();
            return response()->json([
                'message' => 'Compañía creada.',
                'data' => $this->serializeCompany($company),
            ], 201);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'No se pudo crear la compañía.',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR,
            ], 500);
        }
    }

    public function index()
    {
        $items = Company::query()
            ->orderBy('name')
            ->get()
            ->map(fn(Company $company) => $this->serializeCompany($company));

        return response()->json(['data' => $items]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreCompanyRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Company $companies)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Company $companies)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateCompanyRequest $request, Company $companies)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Company $companies)
    {
        //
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
            'created_at' => optional($company->created_at)->toDateTimeString(),
            'updated_at' => optional($company->updated_at)->toDateTimeString(),
        ];
    }
}
