<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreRolesRequest;
use App\Http\Requests\UpdateRolesRequest;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
        try {
            $roles = Role::all();
            if ($roles->isEmpty()) {
                return response()->json([
                    'message' => 'No existen roles registrados',
                    'response' => Response::HTTP_NOT_FOUND
                ]);
            }
            return response()->json([
                'data' => $roles,
                'message' => 'Roles obtenidos con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Exception $th) {
            return response()->json([
                'message' => 'Error al obtener los roles',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $request->validate([
            'name' => 'required|string|unique:roles,name',
        ]);


        DB::beginTransaction();
        try {
            $role = Role::create([
                'name' => $request->name
            ]);

            DB::commit();
            return response()->json([
                'data' => $role,
                'message' => 'Rol creado con exito',
                'response' => Response::HTTP_CREATED
            ],201);


        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al crear el rol',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ],500);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreRolesRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request)
    {
        //
        try {

          $role = Role::find($request->id);
           if (!$role) {
             return response()->json([
                'messge' => 'No existe el rol con el id proporcionado',
                'response'=> Response::HTTP_NOT_FOUND
             ], Response::HTTP_NOT_FOUND);
           }


            return response()->json([
                'data' => $role,
                'message' => 'Rol obtenido con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Exception $th) {
            return response()->json([
                'message' => 'Error al obtener el rol',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request)
    {
        try {

        DB::beginTransaction();

        $role = Role::find($request->id);
           if (!$role) {
             return response()->json([
                'messge' => 'No existe el rol con el id proporcionado',
                'response'=> Response::HTTP_NOT_FOUND
             ], Response::HTTP_NOT_FOUND);
           }
        $role->name = $request->name;
        $role->save();

        DB::commit();

        return response()->json([
            'data' => $role,
            'message' => 'Rol actualizado con exito',
            'response' => Response::HTTP_OK
        ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al actualizar el rol',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

    }

    /**
     * change status of the especified resource
     */

    public function softDelete(Request $request)
    {
        try {
            DB::beginTransaction();

            $role = Role::find($request->id);
            if (!$role) {
                return response()->json([
                    'message' => 'No existe el rol con el id proporcionado',
                    'response' => Response::HTTP_NOT_FOUND
                ], Response::HTTP_NOT_FOUND);
            }

            $role->updateOrFail('active', false);

            DB::commit();

            return response()->json([
                'message' => 'Rol eliminado con exito',
                'response' => Response::HTTP_OK
            ], Response::HTTP_OK);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al eliminar el rol',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }
}
