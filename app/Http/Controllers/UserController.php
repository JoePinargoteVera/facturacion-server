<?php

namespace App\Http\Controllers;

use App\Actions\User\SyncUserRolesAction;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UserController extends Controller
{
    public function index()
    {

        try {
            $user = User::all();

            if ($user->isEmpty()) {

                return response()->json([
                    'message' => 'No existen usuarios registrados',
                    'response' => Response::HTTP_NOT_FOUND
                ], 404);
            }

            return response()->json([
                'data' => $user,
                'message' => 'Usuarios obtenidos con exito',
                'response' => Response::HTTP_OK
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Error al obtener los usuarios',
                'error' => $th->getMessage(),
                'response' => REsponse::HTTP_INTERNAL_SERVER_ERROR
            ], REsponse::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function create(Request $request)
    {

        try {
            $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|string|email|max:255|unique:users,email',
                'password'
            ]);
            //code...
        } catch (\Throwable $th) {
            //throw $th;
        }
    }

    public function drop(Request $request)
    {

        try {
            $request->validate([
                'id' => 'required|exists:users,id'
            ]);

            $user = User::find($request->id);

            if (!$user) {
                return response()->json([
                    'message' => 'Usuario no encontrado',
                    'response' => Response::HTTP_NOT_FOUND
                ], Response::HTTP_NOT_FOUND);
            }

            $user->delete();

            return response()->json([
                'message' => 'Usuario eliminado con exito',
                'response' => Response::HTTP_OK
            ], Response::HTTP_OK);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'Error al eliminar el usuario',
                'error' => $th->getMessage(),
                'response' => Response::HTTP_INTERNAL_SERVER_ERROR
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function syncRoles(mixed $id, Request $request, SyncUserRolesAction $action)
    {
        $user = User::active()->where('id',$id)->firstOrFail();
        $rolesUpdated = $action->execute($user, $request->input('roles', []));

        return ApiResponse::success('Permisos actualizados con exito', $rolesUpdated);
    }
}
