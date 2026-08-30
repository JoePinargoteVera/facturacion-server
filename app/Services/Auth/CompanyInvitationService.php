<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\CompanyInvitation;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class CompanyInvitationService
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    /** @return array{invitation: CompanyInvitation, token: string} */
    public function create(string $companyId, string $email, string $roleId, string $inviterId): array
    {
        $role = Role::withoutGlobalScopes()->whereKey($roleId)->where('active', true)->first();
        if (! $role || ($role->company_id !== null && (string) $role->company_id !== $companyId)) {
            throw new InvitationException('El rol no esta disponible para esta empresa.');
        }

        $normalizedEmail = Str::lower(trim($email));
        if (User::withoutGlobalScopes()->where('email', $normalizedEmail)->exists()) {
            throw new InvitationException('Ya existe un usuario con ese correo.');
        }

        $plain = Str::random(64);
        $invitation = CompanyInvitation::query()->create([
            'company_id' => $companyId,
            'role_id' => $role->id,
            'invited_by' => $inviterId,
            'email' => $normalizedEmail,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => now()->addHours((int) config('auth.invitation_ttl_hours', 72)),
        ]);

        return ['invitation' => $invitation->load('role:id,name'), 'token' => $plain];
    }

    public function resolve(string $plainToken): CompanyInvitation
    {
        $invitation = CompanyInvitation::withoutGlobalScopes()
            ->with(['company:id,name', 'role:id,name'])
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        $this->assertUsable($invitation);

        return $invitation;
    }

    public function accept(string $plainToken, string $name, string $password): User
    {
        return DB::transaction(function () use ($plainToken, $name, $password): User {
            $invitation = CompanyInvitation::withoutGlobalScopes()
                ->where('token_hash', hash('sha256', $plainToken))
                ->lockForUpdate()
                ->first();
            $this->assertUsable($invitation);

            if (User::withoutGlobalScopes()->where('email', $invitation->email)->exists()) {
                throw new InvitationException('Ya existe un usuario con el correo invitado.');
            }

            $user = $this->tenantContext->run((string) $invitation->company_id, function () use ($invitation, $name, $password): User {
                $user = User::query()->create([
                    'company_id' => $invitation->company_id,
                    'name' => trim($name),
                    'email' => $invitation->email,
                    'password' => Hash::make($password),
                    'active' => true,
                ]);
                $user->roles()->sync([$invitation->role_id]);

                return $user;
            });

            $invitation->forceFill([
                'accepted_at' => now(),
                'accepted_by' => $user->id,
            ])->save();

            return $user->fresh(['roles.permissions']);
        }, 3);
    }

    private function assertUsable(?CompanyInvitation $invitation): void
    {
        if (! $invitation || $invitation->revoked_at || $invitation->accepted_at) {
            throw new InvitationException('La invitacion no es valida o ya fue utilizada.');
        }

        if ($invitation->expires_at->isPast()) {
            throw new InvitationException('La invitacion ha expirado.');
        }
    }
}
