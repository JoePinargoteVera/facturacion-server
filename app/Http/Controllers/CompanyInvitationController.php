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
    public function index(): JsonResponse
    {
        return response()->json(CompanyInvitation::query()
            ->with(['role:id,name', 'company:id,name'])
            ->latest()
            ->paginate(25));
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
            'data' => $created['invitation'],
            'invitation_token' => $created['token'],
            'message' => 'Invitacion creada. Entregue el enlace por un canal seguro.',
        ], 201);
    }

    public function revoke(CompanyInvitation $invitation): JsonResponse
    {
        if ($invitation->accepted_at) {
            return response()->json(['message' => 'Una invitacion aceptada no puede revocarse.'], 409);
        }

        $invitation->forceFill(['revoked_at' => now()])->save();

        return response()->json(['message' => 'Invitacion revocada.']);
    }
}
