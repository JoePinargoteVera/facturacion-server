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
use App\Services\Auth\WebAuthCookies;
use App\Services\CompanyDefaultsProvisioner;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthController extends Controller
{
    public function __construct(
        private readonly RefreshTokenService $refreshTokens,
        private readonly CompanyInvitationService $invitations,
        private readonly WebAuthCookies $webCookies,
        private readonly CompanyDefaultsProvisioner $companyDefaults,
    ) {}

    public function desktopSetupStatus(): JsonResponse
    {
        abort_unless(app()->environment('desktop'), 404);

        return response()->json([
            'setup_required' => ! User::withoutGlobalScopes()->exists(),
        ]);
    }

    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = DB::transaction(function () use ($data) {
            abort_if(
                app()->environment('desktop') && User::withoutGlobalScopes()->exists(),
                409,
                'El sistema ya fue configurado. Inicia sesión con el usuario administrador.',
            );

            $company = Company::query()->create([
                'id' => (string) Str::uuid(),
                'name' => $data['company_name'],
                'ruc' => $data['company_ruc'],
                'email' => $data['email'],
                'environment' => (string) config('services.sri.environment', 'test'),
                'active' => true,
            ]);

            $this->companyDefaults->ensureFor($company);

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

        return $this->authResponse($request, [
            'token' => $token,
            'refresh_token' => $refreshToken,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
            'message' => 'Usuario registrado correctamente.',
        ], $token, $refreshToken, 201);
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

        return $this->authResponse($request, [
            'token' => $token,
            'refresh_token' => $refreshToken,
            'user' => $this->serializeAuthUser($user),
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'message' => 'Sesion iniciada correctamente.',
        ], $token, $refreshToken);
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

    public function updateProfile(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'phone' => ['nullable', 'string', 'max:30'],
        ]);

        $user->forceFill([
            'name' => trim($data['name']),
            'email' => Str::lower($data['email']),
            'date_of_birth' => array_key_exists('date_of_birth', $data) ? $data['date_of_birth'] : $user->date_of_birth,
            'phone' => array_key_exists('phone', $data) ? (isset($data['phone']) ? trim($data['phone']) : null) : $user->phone,
        ])->save();
        $user->loadMissing('roles.permissions');

        return response()->json([
            'message' => 'Perfil actualizado correctamente.',
            'data' => $this->serializeAuthUser($user),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json([
                'message' => 'La contrasena actual no es correcta.',
                'errors' => ['current_password' => ['La contrasena actual no es correcta.']],
            ], 422);
        }

        $user->forceFill([
            'password' => $data['password'],
            'remember_token' => Str::random(60),
        ])->save();
        $this->refreshTokens->revokeAllForUser((string) $user->id);

        $response = response()->json([
            'message' => 'Contrasena actualizada. Inicia sesion nuevamente.',
        ]);

        return $this->webCookies->isCookieTransport($request)
            ? $this->webCookies->clearBusinessTokens($response)
            : $response;
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        Password::broker()->sendResetLink(['email' => Str::lower($data['email'])]);

        return response()->json([
            'message' => 'Si el correo esta registrado, recibiras un enlace valido durante 60 minutos.',
        ], 202);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
        ]);

        $status = Password::broker()->reset(
            [
                'email' => Str::lower($data['email']),
                'password' => $data['password'],
                'password_confirmation' => $data['password_confirmation'],
                'token' => $data['token'],
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();
                $this->refreshTokens->revokeAllForUser((string) $user->id);
                event(new PasswordReset($user));
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return response()->json([
                'message' => 'El enlace no es valido o ya expiro. Solicita uno nuevo.',
            ], 422);
        }

        return response()->json(['message' => 'Contrasena restablecida correctamente.']);
    }

    public function logout(Request $request): JsonResponse
    {
        $userId = $request->user()?->id;

        try {
            $plainAccessToken = $request->bearerToken() ?: $this->webCookies->businessAccessToken($request);
            $token = $plainAccessToken ? JWTAuth::setToken($plainAccessToken)->getToken() : null;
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

        $refreshToken = $this->webCookies->businessRefreshToken($request) ?? $request->input('refresh_token');
        if (is_string($refreshToken) && $refreshToken !== '') {
            $this->refreshTokens->revokeFamilyByToken($refreshToken);
        } elseif (is_string($userId) && $userId !== '') {
            $this->refreshTokens->revokeAllForUser($userId);
        }

        $response = response()->json(['message' => 'Sesion cerrada satisfactoriamente']);

        return $this->webCookies->isCookieTransport($request)
            ? $this->webCookies->clearBusinessTokens($response)
            : $response;
    }

    public function refresh(Request $request): JsonResponse
    {
        $webTransport = $this->webCookies->isCookieTransport($request);
        $plainRefreshToken = $webTransport
            ? $this->webCookies->businessRefreshToken($request)
            : $request->validate(['refresh_token' => ['required', 'string']])['refresh_token'];

        if (! is_string($plainRefreshToken) || $plainRefreshToken === '') {
            if ($webTransport) {
                return $this->webCookies->clearBusinessTokens(response()->json(['message' => 'La sesión web expiró. Inicia sesión nuevamente.'], 401));
            }
            return response()->json(['message' => 'La sesión web expiró. Inicia sesión nuevamente.'], 401);
        }

        try {
            $rotated = $this->refreshTokens->rotate($plainRefreshToken, $request);
        } catch (RefreshTokenException $exception) {
            $response = response()->json(['message' => $exception->getMessage()], 401);

            return $webTransport ? $this->webCookies->clearBusinessTokens($response) : $response;
        }

        $user = $rotated['user'];
        $newRefresh = $rotated['plain'];
        $newAccess = JWTAuth::fromUser($user);
        $user->loadMissing('roles.permissions');

        return $this->authResponse($request, [
            'access_token' => $newAccess,
            'refresh_token' => $newRefresh,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
        ], $newAccess, $newRefresh);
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
        $accessToken = JWTAuth::fromUser($user);

        return $this->authResponse($request, [
            'token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => JWTAuth::factory()->getTTL() * 60,
            'user' => $this->serializeAuthUser($user),
            'message' => 'Invitacion aceptada correctamente.',
        ], $accessToken, $refreshToken, 201);
    }

    /** @param array<string, mixed> $payload */
    private function authResponse(
        Request $request,
        array $payload,
        string $accessToken,
        string $refreshToken,
        int $status = 200,
    ): JsonResponse {
        if (! $this->webCookies->isCookieTransport($request)) {
            return response()->json($payload, $status);
        }

        unset($payload['token'], $payload['access_token'], $payload['refresh_token']);
        $response = response()->json($payload, $status);
        $refreshMinutes = max(1, (int) config('auth.refresh_ttl_days', 7) * 1440);

        return $this->webCookies->attachBusinessTokens(
            $response,
            $accessToken,
            $refreshToken,
            max(1, (int) JWTAuth::factory()->getTTL()),
            $refreshMinutes,
        );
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
            'date_of_birth' => $user->date_of_birth?->toDateString(),
            'phone' => $user->phone,
            'created_at' => $user->created_at?->toIso8601String(),
            'active' => (bool) $user->active,
            'roles' => $roles,
            'role_names' => $roleNames,
            'permissions' => $permissions,
            'is_admin' => $roleNames
                ->contains(fn ($name) => is_string($name) && strtolower($name) === 'admin'),
        ];
    }
}
