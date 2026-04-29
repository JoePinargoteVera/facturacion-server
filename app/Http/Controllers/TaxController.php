<?php

namespace App\Http\Controllers;

use App\Models\Taxes;
use App\Http\Requests\StoreTaxesRequest;
use App\Http\Requests\UpdateTaxesRequest;

class TaxesController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreTaxesRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Taxes $taxes)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Taxes $taxes)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateTaxesRequest $request, Taxes $taxes)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Taxes $taxes)
    {
        //
    }
}
