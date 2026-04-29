<?php

namespace App\Http\Controllers;

use App\Models\Company;
use Illuminate\Http\Request;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        try {
            DB::beginTransaction();
            $request->validate([
                'name' => 'required|string|max:255',
                'email' => 'required|string|email|max:255|unique:users',
                'password' => 'required|string|min:6',
                'role.id' => 'required',
                'company_id' => 'required|exists:companies,id'
            ]);

            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
                'company_id' => $request->company_id, // Asignar la primera empresa por defecto // Asignar el rol de admin por defecto
                'is_active' => true, // Asignar el estado activo por defecto
            ]);

            $user->roles()->attach($request->input('role.id'));

            DB::commit();
            try {
                $token = JWTAuth::fromUser($user);
            } catch (JWTException $e) {
                return response()->json(['error' => 'Could not create token'], 500);
            }

            return response()->json([
                'token' => $token,
                'user' => $user,
            ], 201);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => 'Error al registrar el usuario',
                'error' => $th->getMessage(),
                'response' => 500
            ], 500);
        }
    }

    public function login(Request $request)
    {
        try {
            $credentials = $request->only('email', 'password');

            try {
                if (!$token = JWTAuth::attempt($credentials)) {
                    return response()->json(['error' => 'Credenciales invalidas'], 401);
                }
            } catch (JWTException $e) {
                return response()->json(['error' => 'No se pudo crear el token'], 500);
            }

            $user = JWTAuth::user();

            $refreshToken = $this->generateRefreshToken($user, $request);

            return response()->json([
                'token' => $token,
                'refresh_token' => $refreshToken,
                'user' => $user,
                'expires_in' => JWTAuth::factory()->getTTL() * 60
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => 'hubo un problema al intentar iniciar sesion, intentelo denuevo',
                'error'=> $th->getMessage(),
                'response'=> Response::HTTP_INTERNAL_SERVER_ERROR
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    public function logout(Request $request)
    {
        $userId = null;

        try {
            $token = JWTAuth::parseToken()->getToken();
            if ($token) {
                $authenticatedUser = JWTAuth::setToken($token)->authenticate();
                if ($authenticatedUser) {
                    $userId = $authenticatedUser->id;
                }

                JWTAuth::invalidate($token);
            }
        } catch (\Throwable $th) {
            // Permitir logout idempotente aunque el access token ya haya expirado.
        }

        $refreshToken = $request->input('refresh_token');
        if (is_string($refreshToken) && $refreshToken !== '') {
            $hash = hash('sha256', $refreshToken);

            $refreshRecord = DB::table('refresh_tokens')
                ->where('token', $hash)
                ->where('revoked', false)
                ->first();

            if ($refreshRecord) {
                $userId = $userId ?? $refreshRecord->user_id;

                DB::table('refresh_tokens')
                    ->where('id', $refreshRecord->id)
                    ->update([
                        'revoked' => true,
                        'updated_at' => now(),
                    ]);
            }
        }

        if ($userId) {
            DB::table('refresh_tokens')
                ->where('user_id', $userId)
                ->where('revoked', false)
                ->update([
                    'revoked' => true,
                    'updated_at' => now(),
                ]);
        }

        return response()->json(['message' => 'Sesion cerrada satisfactoriamente']);
    }

    public function getUser()
    {
        try {
            $user = JWTAuth::user();
            if (!$user) {
                return response()->json(['error' => 'User not found'], 404);
            }
            return response()->json($user);
        } catch (JWTException $e) {
            return response()->json(['error' => 'Failed to fetch user profile'], 500);
        }
    }

    public function updateUser(Request $request)
    {
        try {
            $user = JWTAuth::user();
            $user->update($request->only(['name', 'email']));
            return response()->json($user);
        } catch (JWTException $e) {
            return response()->json(['error' => 'Failed to update user'], 500);
        }
    }

    function generateRefreshToken($user, $request)
    {
        $plain = Str::random(64);

        DB::table('refresh_tokens')->insert([
            'id' => Str::uuid(),
            'user_id' => $user->id,
            'token' => hash('sha256', $plain),
            'expires_at' => now()->addDays(7),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $plain;
    }

    public function refresh(Request $request)
    {
        $request->validate([
            'refresh_token' => 'required|string'
        ]);

        $hash = hash('sha256', $request->refresh_token);

        $record = DB::table('refresh_tokens')
            ->where('token', $hash)
            ->where('revoked', false)
            ->first();

        if (!$record) {
            return response()->json(['error' => 'Invalid refresh token'], 401);
        }

        if (now()->gt($record->expires_at)) {
            return response()->json(['error' => 'Refresh token expirado'], 401);
        }

        $user = User::find($record->user_id);

        if (!$user) {
            return response()->json(['error' => 'Usuario no encontrado'], 404);
        }

        DB::table('refresh_tokens')
            ->where('id', $record->id)
            ->update(['revoked' => true]);

        $newRefresh = $this->generateRefreshToken($user, $request);

        $newAccess = JWTAuth::fromUser($user);

        return response()->json([
            'access_token' => $newAccess,
            'refresh_token' => $newRefresh,
            'expires_in' => JWTAuth::factory()->getTTL() * 60
        ]);
    }
}
