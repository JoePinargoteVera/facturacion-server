<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'company_id' => ['nullable', 'uuid', 'exists:companies,id'],
            'role_id' => ['nullable', 'uuid', 'exists:roles,id'],
        ]);

        $companyId = $data['company_id'] ?? Company::query()->value('id');

        if (!$companyId) {
            return response()->json([
                'message' => 'No existe una compania disponible para asociar al usuario.',
            ], 422);
        }

        $user = DB::transaction(function () use ($data, $companyId) {
            $user = User::query()->create([
                'id' => (string) Str::uuid(),
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'company_id' => $companyId,
                'active' => true,
            ]);

            $roleId = $data['role_id'] ?? $this->resolveDefaultRoleId();
            if ($roleId) {
                $user->roles()->syncWithoutDetaching([$roleId]);
            }

            return $user->fresh(['roles.permissions']);
        });

        $token = JWTAuth::fromUser($user);
        $refreshToken = $this->generateRefreshToken($user, $request);

        return response()->json([
            'token' => $token,
            'refresh_token' => $refreshToken,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
            'message' => 'Usuario registrado correctamente.',
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        try {
            if (!$token = JWTAuth::attempt($credentials)) {
                return response()->json(['message' => 'Credenciales invalidas'], 401);
            }
        } catch (JWTException) {
            return response()->json(['message' => 'No se pudo crear el token'], 500);
        }

        $user = JWTAuth::user();
        if (!$user || !$user->active) {
            return response()->json(['message' => 'Usuario inactivo o no encontrado'], 403);
        }

        $user->loadMissing('roles.permissions');
        $refreshToken = $this->generateRefreshToken($user, $request);

        return response()->json([
            'token' => $token,
            'refresh_token' => $refreshToken,
            'user' => $this->serializeAuthUser($user),
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'message' => 'Sesion iniciada correctamente.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        $user->loadMissing('roles.permissions');

        return response()->json([
            'data' => $this->serializeAuthUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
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
        } catch (\Throwable) {
            // Logout idempotente aunque el access token no exista/expire.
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

    public function refresh(Request $request): JsonResponse
    {
        $request->validate([
            'refresh_token' => ['required', 'string'],
        ]);

        $hash = hash('sha256', $request->input('refresh_token'));

        $record = DB::table('refresh_tokens')
            ->where('token', $hash)
            ->where('revoked', false)
            ->first();

        if (!$record) {
            return response()->json(['message' => 'Refresh token invalido'], 401);
        }

        if (now()->gt($record->expires_at)) {
            return response()->json(['message' => 'Refresh token expirado'], 401);
        }

        $user = User::query()->find($record->user_id);
        if (!$user || !$user->active) {
            return response()->json(['message' => 'Usuario no encontrado o inactivo'], 404);
        }

        DB::table('refresh_tokens')
            ->where('id', $record->id)
            ->update([
                'revoked' => true,
                'updated_at' => now(),
            ]);

        $newRefresh = $this->generateRefreshToken($user, $request);
        $newAccess = JWTAuth::fromUser($user);
        $user->loadMissing('roles.permissions');

        return response()->json([
            'access_token' => $newAccess,
            'refresh_token' => $newRefresh,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
        ]);
    }

    private function generateRefreshToken(User $user, Request $request): string
    {
        $plain = Str::random(64);

        DB::table('refresh_tokens')->insert([
            'id' => (string) Str::uuid(),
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

    private function resolveDefaultRoleId(): ?string
    {
        $adminRole = Role::query()
            ->whereRaw('LOWER(name) = ?', ['admin'])
            ->first();

        if ($adminRole) {
            return $adminRole->id;
        }

        return Role::query()->value('id');
    }

    private function serializeAuthUser(User $user): array
    {
        $roles = $user->roles
            ->map(fn($role) => [
                'id' => $role->id,
                'name' => $role->name,
            ])
            ->values();

        $permissions = $user->roles
            ->flatMap(fn($role) => $role->permissions->pluck('name'))
            ->filter()
            ->unique()
            ->values();

        $roleNames = $roles->pluck('name')->values();

        return [
            'id' => $user->id,
            'company_id' => $user->company_id,
            'name' => $user->name,
            'email' => $user->email,
            'active' => (bool) $user->active,
            'roles' => $roles,
            'role_names' => $roleNames,
            'permissions' => $permissions,
            'is_admin' => $roleNames
                ->contains(fn($name) => is_string($name) && strtolower($name) === 'admin'),
        ];
    }
}
