<?php

namespace App\Http\Controllers;

use App\Actions\CancelInvoiceAction;
use App\Actions\CreateInvoiceAction;
use App\Actions\IssueInvoiceAction;
use App\Actions\UpdateInvoiceAction;
use App\Domain\Billing\DocumentStateException;
use App\Http\Requests\Invoice\CancelInvoiceRequest;
use App\Http\Requests\Invoice\PreviewInvoiceRequest;
use App\Http\Requests\Invoice\StoreInvoiceRequest;
use App\Http\Requests\Invoice\UpdateInvoiceRequest;
use App\Http\Resources\InvoicePreviewResource;
use App\Models\Document;
use App\Models\User;
use App\Services\InvoiceCalculationService;
use App\Services\InvoiceDeliveryService;
use App\Services\SriService;
use App\support\SerializedData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class InvoiceWorkflowController extends Controller
{
    public function preview(
        PreviewInvoiceRequest $request,
        InvoiceCalculationService $calculationService,
    ): JsonResponse {
        try {
            $payload = $request->validated();
            $result = $calculationService->calculate(
                (string) $payload['company_id'],
                $payload['items'],
                (string) $payload['currency'],
            );

            return (new InvoicePreviewResource($result))->response();
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $query = Document::query()
            ->where('type', 'invoice')
            ->with(['partner:id,name,identification', 'company:id,name', 'paymentMethod:id,name,sri_code', 'paymentTerm:id,name,days,active', 'items', 'receivables'])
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
            'data' => $documents->map(fn (Document $document) => SerializedData::serializeDocument($document))->values(),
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

            if ($issueNow && ! $request->user()?->hasPermission('documents.issue')) {
                return response()->json([
                    'message' => 'No tienes permisos para emitir facturas',
                ], 403);
            }

            $document = $createInvoiceAction->execute($payload);

            if ($issueNow) {
                $document = $issueInvoiceAction->execute($document);
            } else {
                $document->load(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product', 'sriLogs', 'sriProcess', 'receivables']);
            }

            return response()->json([
                'message' => $issueNow
                    ? 'Factura creada y enviada a flujo SRI.'
                    : 'Factura creada en estado borrador.',
                'data' => SerializedData::serializeDocument($document),
            ], $issueNow ? 202 : 201);
        } catch (DocumentStateException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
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
                'message' => 'Factura aceptada para procesamiento SRI.',
                'data' => SerializedData::serializeDocument($processed),
            ], 202);
        } catch (DocumentStateException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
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

    public function update(
        UpdateInvoiceRequest $request,
        Document $document,
        UpdateInvoiceAction $updateInvoiceAction,
    ): JsonResponse {
        $this->ensureDocumentBelongsToUserCompany($document, $request->user());

        try {
            $updated = $updateInvoiceAction->execute($document, $request->validated());

            return response()->json([
                'message' => 'Borrador actualizado.',
                'data' => SerializedData::serializeDocument($updated),
            ]);
        } catch (DocumentStateException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function cancel(
        CancelInvoiceRequest $request,
        Document $document,
        CancelInvoiceAction $cancelInvoiceAction,
    ): JsonResponse {
        $this->ensureDocumentBelongsToUserCompany($document, $request->user());

        try {
            $cancelled = $cancelInvoiceAction->execute(
                $document,
                (string) $request->validated('reason'),
                $request->user() ? (string) $request->user()->getAuthIdentifier() : null,
            );

            return response()->json([
                'message' => 'Factura anulada.',
                'data' => SerializedData::serializeDocument($cancelled),
            ]);
        } catch (DocumentStateException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function show(Document $document): JsonResponse
    {
        $this->ensureDocumentBelongsToUserCompany($document, request()->user());
        $document->load(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product', 'sriLogs', 'sriProcess', 'receivables']);

        return response()->json([
            'data' => SerializedData::serializeDocument($document),
        ]);
    }

    public function sriStatus(Document $document): JsonResponse
    {
        $this->ensureDocumentBelongsToUserCompany($document, request()->user());
        $document->load(['company', 'partner', 'items.tax', 'items.product', 'sriProcess']);

        return response()->json([
            'data' => [
                'document_id' => $document->id,
                'status' => $document->status,
                'sri_status' => $document->sri_status,
                'sri_process' => SerializedData::serializeDocument($document)['sri_process'],
            ],
        ]);
    }

    public function retrySri(Document $document, IssueInvoiceAction $issueInvoiceAction): JsonResponse
    {
        return $this->issue($document, $issueInvoiceAction);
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

    public function sendEmail(
        Request $request,
        Document $document,
        InvoiceDeliveryService $deliveryService,
    ): JsonResponse {
        $this->ensureDocumentBelongsToUserCompany($document, $request->user());
        $data = $request->validate(['email' => ['nullable', 'email', 'max:255']]);

        try {
            $delivery = $deliveryService->queueManual(
                $document,
                $data['email'] ?? null,
                $request->user(),
            );

            return response()->json([
                'message' => 'El correo fue agregado a la cola de envío.',
                'data' => [
                    'id' => $delivery->id,
                    'recipient' => $delivery->recipient,
                    'status' => $delivery->status,
                ],
            ], 202);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    private function ensureDocumentBelongsToUserCompany(Document $document, ?User $user): void
    {
        $userCompanyId = $user?->company_id;

        if (! $userCompanyId) {
            return;
        }

        if ((string) $document->company_id !== (string) $userCompanyId) {
            throw new NotFoundHttpException('Factura no encontrada.');
        }
    }
}
