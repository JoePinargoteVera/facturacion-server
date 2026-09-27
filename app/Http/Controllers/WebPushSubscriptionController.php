<?php

namespace App\Http\Controllers;

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WebPushSubscriptionController extends Controller
{
    public function key()
    {
        return ApiResponse::success('Clave pública de avisos', [
            'public_key' => config('services.web_push.public_key') ?: null,
        ]);
    }

    public function status(Request $request)
    {
        $data = $request->validate(['endpoint' => ['required', 'url', 'max:2048']]);
        $subscribed = DB::table('web_push_subscriptions')
            ->where('company_id', $request->user()->company_id)
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))
            ->exists();

        return ApiResponse::success('Estado de suscripción push', ['subscribed' => $subscribed]);
    }

    public function store(Request $request)
    {
        if (! config('services.web_push.public_key') || ! config('services.web_push.private_key')) {
            throw ValidationException::withMessages(['push' => 'Web Push aún no está configurado en el servidor.']);
        }
        $data = $request->validate([
            'endpoint' => ['required', 'url', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
            'keys.auth' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);
        $host = strtolower((string) parse_url($data['endpoint'], PHP_URL_HOST));
        $allowed = ['googleapis.com', 'mozilla.com', 'push.apple.com', 'notify.windows.com'];
        $trusted = collect($allowed)->contains(fn (string $suffix): bool =>
            $host === $suffix || str_ends_with($host, '.'.$suffix));
        if (parse_url($data['endpoint'], PHP_URL_SCHEME) !== 'https' || ! $trusted) {
            throw ValidationException::withMessages(['endpoint' => 'El servidor de avisos del navegador no es válido.']);
        }
        $hash = hash('sha256', $data['endpoint']);
        $owner = DB::table('web_push_subscriptions')->where('endpoint_hash', $hash)->first(['company_id', 'user_id']);
        if ($owner && ((string) $owner->company_id !== (string) $request->user()->company_id
            || (string) $owner->user_id !== (string) $request->user()->id)) {
            throw ValidationException::withMessages(['endpoint' => 'Este navegador ya está vinculado a otra cuenta.']);
        }
        DB::table('web_push_subscriptions')->upsert([[
            'id' => (string) Str::uuid(), 'company_id' => $request->user()->company_id,
            'user_id' => $request->user()->id, 'endpoint' => $data['endpoint'],
            'endpoint_hash' => $hash, 'p256dh' => $data['keys']['p256dh'],
            'auth' => $data['keys']['auth'], 'created_at' => now(), 'updated_at' => now(),
        ]], ['endpoint_hash'], ['company_id', 'user_id', 'endpoint', 'p256dh', 'auth', 'updated_at']);

        return ApiResponse::success('Este navegador recibirá avisos push.');
    }

    public function destroy(Request $request)
    {
        $data = $request->validate(['endpoint' => ['required', 'url', 'max:2048']]);
        DB::table('web_push_subscriptions')->where('company_id', $request->user()->company_id)
            ->where('user_id', $request->user()->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))->delete();

        return ApiResponse::success('Suscripción push eliminada.');
    }
}
