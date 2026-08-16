<?php

namespace App\Http\Controllers;

use App\Actions\CreateInvoiceAction;
use App\Actions\IssueInvoiceAction;
use App\Http\Requests\Invoice\StoreInvoiceRequest;
use App\Models\Document;
use App\Models\User;
use App\Services\SriService;
use App\support\SerializedData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use RuntimeException;
use Throwable;

class InvoiceWorkflowController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Document::query()
            ->where('type', 'invoice')
            ->with(['partner:id,name,identification', 'company:id,name', 'items'])
            ->orderByDesc('issue_date')
            ->orderByDesc('created_at');

        if ($request->user()?->company_id) {
            $query->where('company_id', $request->user()->company_id);
        } elseif ($request->filled('company_id')) {
            $query->where('company_id', $request->query('company_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        $documents = $query->limit((int) $request->query('limit', 100))->get();

        return response()->json([
            'data' => $documents->map(fn(Document $document) => SerializedData::serializeDocument($document))->values(),
        ]);
    }

    public function store(
        StoreInvoiceRequest $request,
        CreateInvoiceAction $createInvoiceAction,
        IssueInvoiceAction $issueInvoiceAction
    ): JsonResponse {
        try {
            $payload = $request->validated();
            $issueNow = (bool) ($payload['issue_now'] ?? true);
            unset($payload['issue_now']);

            if ($issueNow && !$request->user()?->hasPermission('documents.issue')) {
                return response()->json([
                    'message' => 'No tienes permisos para emitir facturas',
                ], 403);
            }

            $document = $createInvoiceAction->execute($payload);

            if ($issueNow) {
                $document = $issueInvoiceAction->execute($document);
            } else {
                $document->load(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);
            }

            return response()->json([
                'message' => $issueNow
                    ? 'Factura creada y enviada a flujo SRI.'
                    : 'Factura creada en estado borrador.',
                'data' => SerializedData::serializeDocument($document),
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'No se pudo crear/procesar la factura.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function issue(Document $document, IssueInvoiceAction $issueInvoiceAction): JsonResponse
    {
        $this->ensureDocumentBelongsToUserCompany($document, request()->user());

        try {
            $processed = $issueInvoiceAction->execute($document);

            return response()->json([
                'message' => 'Proceso SRI ejecutado.',
                'data' => SerializedData::serializeDocument($processed),
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage(),
            ], 422);
        } catch (Throwable $e) {
            return response()->json([
                'message' => 'No se pudo ejecutar el proceso SRI.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Document $document): JsonResponse
    {
        $this->ensureDocumentBelongsToUserCompany($document, request()->user());
        $document->load(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);

        return response()->json([
            'data' => SerializedData::serializeDocument($document),
        ]);
    }

    public function xml(Document $document, Request $request, SriService $sriService)
    {
        $this->ensureDocumentBelongsToUserCompany($document, $request->user());
        $document->load(['company', 'partner', 'items.tax', 'items.product']);

        $xml = $sriService->generateXml($document);

        $signed = filter_var((string) $request->query('signed', '0'), FILTER_VALIDATE_BOOL);
        if ($signed) {
            $xml = $sriService->signXml($document, $xml);
        }

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    private function ensureDocumentBelongsToUserCompany(Document $document, ?User $user): void
    {
        $userCompanyId = $user?->company_id;

        if (!$userCompanyId) {
            return;
        }

        if ((string) $document->company_id !== (string) $userCompanyId) {
            throw new NotFoundHttpException('Factura no encontrada.');
        }
    }

    
}
