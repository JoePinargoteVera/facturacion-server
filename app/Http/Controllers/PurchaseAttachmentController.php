<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Contracts\ObjectStorage;
use App\Http\Requests\Purchase\StorePurchaseAttachmentRequest;
use App\Models\Purchase;
use App\Models\PurchaseAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PurchaseAttachmentController extends Controller
{
    public function __construct(private readonly ObjectStorage $storage) {}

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
        $path = "purchases/{$purchase->company_id}/{$purchase->id}/{$name}";
        $this->storage->put('private_files', $path, (string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream');

        try {
            $attachment = PurchaseAttachment::query()->create([
                'company_id' => $purchase->company_id, 'purchase_id' => $purchase->id,
                'uploaded_by' => $request->user()?->getAuthIdentifier(), 'disk' => $this->storage->driver(), 'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(), 'sha256' => $sha256,
            ]);
        } catch (QueryException $exception) {
            $this->storage->delete('private_files', $path);
            $existing = $purchase->attachments()->where('sha256', $sha256)->first();
            if (! $existing) {
                throw $exception;
            }

            return response()->json(['data' => $this->payload($existing), 'duplicate' => true]);
        }

        return response()->json(['data' => $this->payload($attachment)], 201);
    }

    public function download(Request $request, Purchase $purchase, PurchaseAttachment $attachment): SymfonyResponse
    {
        $this->ensureAttachment($purchase, $attachment);
        $response = response($this->storage->get('private_files', $attachment->path), 200, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $attachment->original_name),
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function destroy(Purchase $purchase, PurchaseAttachment $attachment): JsonResponse
    {
        $this->ensureAttachment($purchase, $attachment);
        $this->storage->delete('private_files', $attachment->path);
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
