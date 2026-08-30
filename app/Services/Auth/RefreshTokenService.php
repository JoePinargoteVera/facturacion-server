<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RefreshTokenService
{
    /** @return array{plain: string, id: string, family_id: string} */
    public function issue(User $user, Request $request, ?string $familyId = null, ?string $parentId = null): array
    {
        $id = (string) Str::uuid();
        $plain = Str::random(64);
        $familyId ??= $id;

        DB::table('refresh_tokens')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'token' => hash('sha256', $plain),
            'family_id' => $familyId,
            'parent_id' => $parentId,
            'expires_at' => now()->addDays((int) config('auth.refresh_ttl_days', 7)),
            'revoked' => false,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['plain' => $plain, 'id' => $id, 'family_id' => $familyId];
    }

    /** @return array{plain: string, user: User} */
    public function rotate(string $plainToken, Request $request): array
    {
        $result = DB::transaction(function () use ($plainToken, $request): array {
            $record = DB::table('refresh_tokens')
                ->where('token', hash('sha256', $plainToken))
                ->lockForUpdate()
                ->first();

            if (! $record) {
                return ['error' => 'Refresh token invalido.'];
            }

            if ($record->revoked) {
                DB::table('refresh_tokens')->where('family_id', $record->family_id)->update([
                    'revoked' => true,
                    'compromised_at' => now(),
                    'updated_at' => now(),
                ]);

                return ['error' => 'Se detecto reutilizacion del token; la sesion fue revocada.'];
            }

            if (now()->greaterThan($record->expires_at)) {
                DB::table('refresh_tokens')->where('id', $record->id)->update([
                    'revoked' => true,
                    'updated_at' => now(),
                ]);

                return ['error' => 'Refresh token expirado.'];
            }

            $user = User::withoutGlobalScopes()->whereKey($record->user_id)->first();
            if (! $user || ! $user->active) {
                DB::table('refresh_tokens')->where('family_id', $record->family_id)->update([
                    'revoked' => true,
                    'updated_at' => now(),
                ]);

                return ['error' => 'La sesion ya no esta disponible.'];
            }

            $next = $this->issue($user, $request, (string) $record->family_id, (string) $record->id);
            DB::table('refresh_tokens')->where('id', $record->id)->update([
                'revoked' => true,
                'last_used_at' => now(),
                'replaced_by_id' => $next['id'],
                'updated_at' => now(),
            ]);

            return ['plain' => $next['plain'], 'user' => $user];
        }, 3);

        if (isset($result['error'])) {
            throw new RefreshTokenException($result['error']);
        }

        /** @var array{plain: string, user: User} $result */
        return $result;
    }

    public function revokeFamilyByToken(string $plainToken): void
    {
        $record = DB::table('refresh_tokens')
            ->where('token', hash('sha256', $plainToken))
            ->first();

        if ($record) {
            DB::table('refresh_tokens')->where('family_id', $record->family_id)->update([
                'revoked' => true,
                'updated_at' => now(),
            ]);
        }
    }

    public function revokeAllForUser(string $userId): void
    {
        DB::table('refresh_tokens')->where('user_id', $userId)->where('revoked', false)->update([
            'revoked' => true,
            'updated_at' => now(),
        ]);
    }
}
