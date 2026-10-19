<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class MailTestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'email' => ['required', 'email', 'max:255'],
        ]);

        if (config('mail.default') !== 'smtp') {
            return response()->json([
                'message' => 'El correo SMTP no está configurado en este equipo.',
            ], 503);
        }

        try {
            Mail::raw('Este es un mensaje de prueba del sistema de facturación.', function ($message) use ($payload): void {
                $message->to($payload['email'])->subject('Prueba de correo del sistema');
            });
        } catch (\Throwable $exception) {
            Log::error('Falló la prueba de correo SMTP.', [
                'recipient' => $payload['email'],
                'exception' => $exception::class,
                'message' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            return response()->json([
                'message' => 'No se pudo enviar. Revisa servidor, puerto, cifrado, usuario y contraseña SMTP.',
            ], 502);
        }

        return response()->json(['message' => 'Correo de prueba enviado. Revisa la bandeja de entrada y spam.']);
    }
}
