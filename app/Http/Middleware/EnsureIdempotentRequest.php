<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\IdempotencyKey;
use App\Support\ApiResponse;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class EnsureIdempotentRequest
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $headerName = (string) config('idempotency.header', 'Idempotency-Key');
        $key = trim((string) $request->header($headerName, ''));

        if (! $this->isValidKey($key)) {
            return ApiResponse::error(
                "Se requiere un {$headerName} valido para esta operacion.",
                null,
                Response::HTTP_BAD_REQUEST,
            );
        }

        $user = $request->user();
        $companyId = (string) ($user?->company_id ?? '');
        $userId = $user ? (string) $user->getAuthIdentifier() : null;

        if ($companyId === '') {
            return ApiResponse::error('No autenticado', null, Response::HTTP_UNAUTHORIZED);
        }

        $operation = $this->operation($request);
        $requestHash = $this->requestHash($request);
        $record = $this->find($companyId, $operation, $key);
        $ownsRecord = false;

        if (! $record) {
            try {
                $record = IdempotencyKey::query()->create([
                    'id' => (string) Str::uuid(),
                    'company_id' => $companyId,
                    'user_id' => $userId,
                    'operation' => $operation,
                    'key' => $key,
                    'request_hash' => $requestHash,
                    'state' => 'processing',
                    'expires_at' => now()->addHours(max(1, (int) config('idempotency.ttl_hours', 24))),
                ]);
                $ownsRecord = true;
            } catch (QueryException $exception) {
                $record = $this->find($companyId, $operation, $key);

                if (! $record) {
                    throw $exception;
                }
            }
        }

        if (! $ownsRecord) {
            return $this->resolveExisting($record, $requestHash, $headerName, $key);
        }

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $record->forceFill(['state' => 'failed'])->save();

            throw $exception;
        }

        $content = $response->getContent();
        $record->forceFill([
            'state' => 'completed',
            'response_status' => $response->getStatusCode(),
            'response_body' => $content === false ? '' : $content,
            'response_headers' => [
                'Content-Type' => (string) $response->headers->get('Content-Type', 'application/json'),
            ],
            'completed_at' => now(),
        ])->save();

        $response->headers->set($headerName, $key);
        $response->headers->set('Idempotency-Replayed', 'false');

        return $response;
    }

    private function resolveExisting(
        IdempotencyKey $record,
        string $requestHash,
        string $headerName,
        string $key,
    ): Response {
        if (! hash_equals((string) $record->request_hash, $requestHash)) {
            return ApiResponse::error(
                'La clave idempotente ya fue utilizada con un payload diferente.',
                null,
                Response::HTTP_CONFLICT,
            );
        }

        if ($record->state !== 'completed') {
            return ApiResponse::error(
                'La operacion con esta clave sigue en proceso o tiene un resultado indeterminado.',
                null,
                Response::HTTP_CONFLICT,
            )->header('Retry-After', '1');
        }

        $headers = is_array($record->response_headers) ? $record->response_headers : [];
        $headers[$headerName] = $key;
        $headers['Idempotency-Replayed'] = 'true';

        return response((string) $record->response_body, (int) $record->response_status, $headers);
    }

    private function find(string $companyId, string $operation, string $key): ?IdempotencyKey
    {
        return IdempotencyKey::query()
            ->where('company_id', $companyId)
            ->where('operation', $operation)
            ->where('key', $key)
            ->first();
    }

    private function operation(Request $request): string
    {
        return (string) ($request->route()?->getName() ?: $request->method().':'.$request->route()?->uri());
    }

    private function requestHash(Request $request): string
    {
        $payload = $this->canonicalize([
            'method' => $request->method(),
            'path' => $request->path(),
            'query' => $request->query(),
            'body' => $request->all(),
        ]);

        return hash('sha256', (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
        }

        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item): mixed => $this->canonicalize($item), $value);
    }

    private function isValidKey(string $key): bool
    {
        $length = strlen($key);

        return $length >= (int) config('idempotency.minimum_key_length', 8)
            && $length <= (int) config('idempotency.maximum_key_length', 128)
            && preg_match('/^[A-Za-z0-9._:-]+$/', $key) === 1;
    }
}
