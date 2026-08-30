<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Purchase\StorePurchaseAttachmentRequest;
use App\Models\Purchase;
use App\Models\PurchaseAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PurchaseAttachmentController extends Controller
{
    public function store(StorePurchaseAttachmentRequest $request, Purchase $purchase): JsonResponse
    {
        $file = $request->file('file');
        $sha256 = hash_file('sha256', $file->getRealPath());
        $existing = $purchase->attachments()->where('sha256', $sha256)->first();
        if ($existing) {
            return response()->json(['data' => $this->payload($existing), 'duplicate' => true]);
        }

        $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $name = (string) Str::uuid().($extension !== '' ? '.'.$extension : '');
        $path = $file->storeAs("purchases/{$purchase->company_id}/{$purchase->id}", $name, 'local');
        abort_unless(is_string($path), 500, 'No se pudo almacenar el adjunto.');

        try {
            $attachment = PurchaseAttachment::query()->create([
                'company_id' => $purchase->company_id, 'purchase_id' => $purchase->id,
                'uploaded_by' => $request->user()?->getAuthIdentifier(), 'disk' => 'local', 'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(), 'sha256' => $sha256,
            ]);
        } catch (QueryException $exception) {
            Storage::disk('local')->delete($path);
            $existing = $purchase->attachments()->where('sha256', $sha256)->first();
            if (! $existing) {
                throw $exception;
            }

            return response()->json(['data' => $this->payload($existing), 'duplicate' => true]);
        }

        return response()->json(['data' => $this->payload($attachment)], 201);
    }

    public function download(Request $request, Purchase $purchase, PurchaseAttachment $attachment): BinaryFileResponse
    {
        $this->ensureAttachment($purchase, $attachment);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404, 'Adjunto no encontrado.');
        $response = response()->download(Storage::disk($attachment->disk)->path($attachment->path), $attachment->original_name, ['Content-Type' => $attachment->mime_type]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function destroy(Purchase $purchase, PurchaseAttachment $attachment): JsonResponse
    {
        $this->ensureAttachment($purchase, $attachment);
        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json([], 204);
    }

    private function payload(PurchaseAttachment $attachment): array
    {
        return ['id' => $attachment->id, 'original_name' => $attachment->original_name, 'mime_type' => $attachment->mime_type, 'size' => $attachment->size];
    }

    private function ensureAttachment(Purchase $purchase, PurchaseAttachment $attachment): void
    {
        if ((string) $attachment->purchase_id !== (string) $purchase->id || (string) $attachment->company_id !== (string) $purchase->company_id) {
            throw new NotFoundHttpException('Adjunto no encontrado.');
        }
    }
}
