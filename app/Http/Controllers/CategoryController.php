<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Http\Requests\StorecategoriesRequest;
use App\Http\Requests\UpdatecategoriesRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class CategoriesController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        try {
            $categories = Category::all();
            if ($categories->isEmpty()) {
                return response()->json([
                    'message' => 'No existen categorias registradas',
                    'response' => Response::HTTP_NOT_FOUND
                ]);
            }
            return response()->json([
                'data' => $categories,
                'message' => 'Categorias obtenidas con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Exception $th) {
            return response()->json([
                'message' => 'Error al obtener las categorias',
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
            'name' => 'required|string|unique:categories,name',
            'descripcion' => 'required|string'
        ]);
        try {
            DB::beginTransaction();
            $category = Category::create([
                'name' => $request->name,
                'description' => $request->description
            ]);

            DB::commit();
            return response()->json([
                'data' => $category,
                'message' => 'Categoria creada con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Exception $th) {
            DB::rollback();
            return response()->json([
                'message' => 'Error al crear la categoria',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StorecategoriesRequest $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request)
    {

        try {
            $category = Category::find($request->id);
            if (!$category) {
                return response()->json([
                    'message' => 'No existe la categoria',
                    'response' => Response::HTTP_NOT_FOUND
                ]);
            }

            return response()->json([
                'data' => $category,
                'message' => 'Categoria obtenida con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message'=>'Error al obtener la categoria',
                'error'=>$th->getMessage(),
                'response'=>Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request)
    {
        $request->validate([
            'name' => 'required|string|unique:categories,name',
            'descripcion' => 'required|string'
        ]);
        try {
            $category = Category::find($request->id);
            if (!$category) {
                return response()->json([
                    'message' => 'Noexiste la categoria',
                    'response' => Response::HTTP_NOT_FOUND
                ]);
            }
            $category->update([
                'name' => $request->name,
                'description' => $request->description
            ]);

            return response()->json([
                'data' => $category,
                'message' => 'Categoria actualizada con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message'=>'Error al actualizarla categoria',
                'error'=>$th->getMessage(),
                'response'=>Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }

    public function softDelete(Request $request)
    {
        $request->validate([
            'id' => 'required'
        ]);
        try {
            $category = Category::find($request->id);
            if (!$category) {
                return response()->json([
                    'message' => 'No existe la categoria',
                    'response' => Response::HTTP_NOT_FOUND
                ]);
            }
            $category->updateOrFail('active',false);

            return response()->json([
                'message' => 'Categoria eliminada con exito',
                'response' => Response::HTTP_OK
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message'=>'Error al eliminar categoria',
                'error'=>$th->getMessage(),
                'response'=>Response::HTTP_INTERNAL_SERVER_ERROR
            ]);
        }
    }


}
