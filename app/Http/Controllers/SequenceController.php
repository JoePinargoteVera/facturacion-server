<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreSequencesRequest;
use App\Http\Requests\UpdateSequencesRequest;
use App\Models\Sequences;

class SequencesController extends Controller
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
    public function store(StoreSequencesRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Sequences $sequences)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Sequences $sequences)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateSequencesRequest $request, Sequences $sequences)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Sequences $sequences)
    {
        //
    }
}
