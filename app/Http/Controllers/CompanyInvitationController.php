<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\CompanyInvitation;
use App\Services\Auth\CompanyInvitationService;
use App\Services\Auth\InvitationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CompanyInvitationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $invitations = CompanyInvitation::query()
            ->with(['role:id,name', 'company:id,name'])
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->latest()
            ->paginate(min(100, max(1, $request->integer('per_page', 10))));

        $invitations->getCollection()->transform(fn (CompanyInvitation $invitation): array => $this->serialize($invitation));

        return response()->json($invitations);
    }

    public function store(Request $request, CompanyInvitationService $service): JsonResponse
    {
        $payload = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'uuid'],
        ]);
        $user = $request->user();

        try {
            $created = $service->create(
                (string) $user->company_id,
                $payload['email'],
                $payload['role_id'],
                (string) $user->id,
            );
        } catch (InvitationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => $this->serialize($created['invitation']),
            'invitation_token' => $created['token'],
            'message' => 'Invitación creada y enviada por correo.',
        ], 201);
    }

    public function update(Request $request, CompanyInvitation $invitation, CompanyInvitationService $service): JsonResponse
    {
        $payload = $request->validate(['role_id' => ['required', 'uuid']]);

        try {
            $updated = $service->updateRole($invitation, $payload['role_id']);
        } catch (InvitationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $this->serialize($updated), 'message' => 'Rol de la invitación actualizado.']);
    }

    public function resend(CompanyInvitation $invitation, CompanyInvitationService $service): JsonResponse
    {
        try {
            $resent = $service->resend($invitation);
        } catch (InvitationException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['data' => $this->serialize($resent), 'message' => 'Invitación reenviada por correo.']);
    }

    public function revoke(CompanyInvitation $invitation): JsonResponse
    {
        if ($invitation->accepted_at) {
            return response()->json(['message' => 'Una invitacion aceptada no puede revocarse.'], 409);
        }

        $invitation->forceFill(['revoked_at' => now()])->save();

        return response()->json(['message' => 'Invitacion revocada.']);
    }

    /** @return array<string, mixed> */
    private function serialize(CompanyInvitation $invitation): array
    {
        $data = $invitation->toArray();
        $data['invitation_url'] = $invitation->invitation_token
            ? app(CompanyInvitationService::class)->invitationUrl($invitation->invitation_token)
            : null;

        return $data;
    }
}
