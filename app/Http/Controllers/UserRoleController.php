<?php

namespace App\Http\Controllers;

use App\Models\UserRoles;
use App\Http\Requests\StoreUserRolesRequest;
use App\Http\Requests\UpdateUserRolesRequest;
use App\Models\UserRole;

class UserRolesController extends Controller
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
    public function store(StoreUserRolesRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(UserRole $userRoles)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(UserRole $userRoles)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateUserRolesRequest $request, UserRole $userRoles)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(UserRole $userRoles)
    {
        //
    }
}
