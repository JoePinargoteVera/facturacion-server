<?php

namespace App\Http\Controllers;

use App\Http\Requests\Expense\StoreExpenseAttachmentRequest;
use App\Models\Expense;
use App\Models\ExpenseAttachment;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseAttachmentController extends Controller
{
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
        $directory = "expenses/{$expense->company_id}/{$expense->id}";
        $path = $file->storeAs($directory, $name, 'local');
        abort_unless(is_string($path), 500, 'No se pudo almacenar el adjunto.');

        try {
            $attachment = ExpenseAttachment::query()->create([
                'company_id' => $expense->company_id,
                'expense_id' => $expense->id,
                'uploaded_by' => $request->user()?->getAuthIdentifier(),
                'disk' => 'local',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(),
                'sha256' => $sha256,
            ]);
        } catch (QueryException $exception) {
            Storage::disk('local')->delete($path);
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

    public function download(Request $request, Expense $expense, ExpenseAttachment $attachment): BinaryFileResponse
    {
        $this->ensureAttachment($expense, $attachment, $request);
        abort_unless(Storage::disk($attachment->disk)->exists($attachment->path), 404, 'Adjunto no encontrado.');

        $response = response()->download(
            Storage::disk($attachment->disk)->path($attachment->path),
            $attachment->original_name,
            ['Content-Type' => $attachment->mime_type],
        );
        $response->setPrivate();
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function destroy(Request $request, Expense $expense, ExpenseAttachment $attachment): JsonResponse
    {
        $this->ensureAttachment($expense, $attachment, $request);
        Storage::disk($attachment->disk)->delete($attachment->path);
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
