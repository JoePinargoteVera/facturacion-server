<?php

namespace App\Http\Controllers;

use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\Auth\CompanyInvitationService;
use App\Services\Auth\InvitationException;
use App\Services\Auth\RefreshTokenException;
use App\Services\Auth\RefreshTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function __construct(
        private readonly RefreshTokenService $refreshTokens,
        private readonly CompanyInvitationService $invitations,
    ) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data) {
            $company = Company::query()->create([
                'id' => (string) Str::uuid(),
                'name' => $data['company_name'],
                'ruc' => $data['company_ruc'],
                'email' => $data['email'],
                'environment' => (string) config('services.sri.environment', 'test'),
                'active' => true,
            ]);

            $user = User::query()->create([
                'id' => (string) Str::uuid(),
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'company_id' => $company->id,
                'active' => true,
            ]);

            $user->roles()->syncWithoutDetaching([$this->resolveAdminRoleId()]);

            return $user->fresh(['roles.permissions']);
        });

        $token = JWTAuth::fromUser($user);
        $refreshToken = $this->refreshTokens->issue($user, $request)['plain'];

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

        $user = User::withoutGlobalScopes()->where('email', Str::lower($credentials['email']))->first();
        if (! $user || ! $user->active || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Credenciales invalidas'], 401);
        }

        try {
            $token = JWTAuth::fromUser($user);
        } catch (JWTException) {
            return response()->json(['message' => 'No se pudo crear el token'], 500);
        }

        $user->loadMissing('roles.permissions');
        $refreshToken = $this->refreshTokens->issue($user, $request)['plain'];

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

        if (! $user) {
            return response()->json(['message' => 'No autenticado'], 401);
        }

        $user->loadMissing('roles.permissions');

        return response()->json([
            'data' => $this->serializeAuthUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $userId = $request->user()?->id;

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
            $this->refreshTokens->revokeFamilyByToken($refreshToken);
        } elseif (is_string($userId) && $userId !== '') {
            $this->refreshTokens->revokeAllForUser($userId);
        }

        return response()->json(['message' => 'Sesion cerrada satisfactoriamente']);
    }

    public function refresh(Request $request): JsonResponse
    {
        $request->validate([
            'refresh_token' => ['required', 'string'],
        ]);

        try {
            $rotated = $this->refreshTokens->rotate((string) $request->input('refresh_token'), $request);
        } catch (RefreshTokenException $exception) {
            return response()->json(['message' => $exception->getMessage()], 401);
        }

        $user = $rotated['user'];
        $newRefresh = $rotated['plain'];
        $newAccess = JWTAuth::fromUser($user);
        $user->loadMissing('roles.permissions');

        return response()->json([
            'access_token' => $newAccess,
            'refresh_token' => $newRefresh,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
        ]);
    }

    public function invitation(string $token): JsonResponse
    {
        try {
            $invitation = $this->invitations->resolve($token);
        } catch (InvitationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 410);
        }

        return response()->json(['data' => [
            'email' => $invitation->email,
            'company' => $invitation->company,
            'role' => $invitation->role,
            'expires_at' => $invitation->expires_at?->toIso8601String(),
        ]]);
    }

    public function acceptInvitation(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        try {
            $user = $this->invitations->accept($payload['token'], $payload['name'], $payload['password']);
        } catch (InvitationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        $refreshToken = $this->refreshTokens->issue($user, $request)['plain'];

        return response()->json([
            'token' => JWTAuth::fromUser($user),
            'refresh_token' => $refreshToken,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
            'message' => 'Invitacion aceptada correctamente.',
        ], 201);
    }

    private function resolveAdminRoleId(): string
    {
        return Role::query()->firstOrCreate(
            ['company_id' => null, 'name' => 'Admin'],
            [
                'id' => (string) Str::uuid(),
                'description' => 'Administrador de empresa',
                'active' => true,
                'is_system' => true,
            ]
        )->id;
    }

    private function serializeAuthUser(User $user): array
    {
        $roles = $user->roles
            ->map(fn ($role) => [
                'id' => $role->id,
                'name' => $role->name,
            ])
            ->values();

        $permissions = $user->roles
            ->flatMap(fn ($role) => $role->permissions->pluck('name'))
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
                ->contains(fn ($name) => is_string($name) && strtolower($name) === 'admin'),
        ];
    }
}
