<?php

namespace App\Http\Controllers;

use App\Contracts\ObjectStorage;
use App\Http\Requests\Expense\StoreExpenseAttachmentRequest;
use App\Models\Expense;
use App\Models\ExpenseAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseAttachmentController extends Controller
{
    public function __construct(private readonly ObjectStorage $storage) {}

    public function store(StoreExpenseAttachmentRequest $request, Expense $expense): JsonResponse
    {
        $this->ensureTenant($expense, $request);
        $file = $request->file('file');
        $sha256 = hash_file('sha256', $file->getRealPath());
        $existing = ExpenseAttachment::query()
            ->where('expense_id', $expense->id)
            ->where('sha256', $sha256)
            ->first();
        if ($existing) {
            return response()->json(['data' => $this->payload($existing), 'duplicate' => true]);
        }

        $extension = strtolower((string) ($file->guessExtension() ?: $file->getClientOriginalExtension()));
        $name = (string) Str::uuid().($extension !== '' ? '.'.$extension : '');
        $path = "expenses/{$expense->company_id}/{$expense->id}/{$name}";
        $this->storage->put('private_files', $path, (string) file_get_contents($file->getRealPath()), $file->getMimeType() ?: 'application/octet-stream');

        try {
            $attachment = ExpenseAttachment::query()->create([
                'company_id' => $expense->company_id,
                'expense_id' => $expense->id,
                'uploaded_by' => $request->user()?->getAuthIdentifier(),
                'disk' => $this->storage->driver(),
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(),
                'sha256' => $sha256,
            ]);
        } catch (QueryException $exception) {
            $this->storage->delete('private_files', $path);
            $existing = ExpenseAttachment::query()
                ->where('expense_id', $expense->id)
                ->where('sha256', $sha256)
                ->first();
            if (! $existing) {
                throw $exception;
            }

            return response()->json(['data' => $this->payload($existing), 'duplicate' => true]);
        }

        return response()->json(['data' => $this->payload($attachment)], 201);
    }

    /** @return array{id: string, original_name: string, mime_type: string, size: int} */
    private function payload(ExpenseAttachment $attachment): array
    {
        return [
            'id' => $attachment->id,
            'original_name' => $attachment->original_name,
            'mime_type' => $attachment->mime_type,
            'size' => $attachment->size,
        ];
    }

    public function download(Request $request, Expense $expense, ExpenseAttachment $attachment): SymfonyResponse
    {
        $this->ensureAttachment($expense, $attachment, $request);
        $response = response($this->storage->get('private_files', $attachment->path), 200, [
            'Content-Type' => $attachment->mime_type,
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $attachment->original_name),
        ]);
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function destroy(Request $request, Expense $expense, ExpenseAttachment $attachment): JsonResponse
    {
        $this->ensureAttachment($expense, $attachment, $request);
        $this->storage->delete('private_files', $attachment->path);
        $attachment->delete();

        return response()->json([], 204);
    }

    private function ensureAttachment(Expense $expense, ExpenseAttachment $attachment, Request $request): void
    {
        $this->ensureTenant($expense, $request);
        if ((string) $attachment->expense_id !== (string) $expense->id || (string) $attachment->company_id !== (string) $expense->company_id) {
            throw new NotFoundHttpException('Adjunto no encontrado.');
        }
    }

    private function ensureTenant(Expense $expense, Request $request): void
    {
        if (! $request->user()?->company_id || (string) $expense->company_id !== (string) $request->user()->company_id) {
            throw new NotFoundHttpException('Gasto no encontrado.');
        }
    }
}
