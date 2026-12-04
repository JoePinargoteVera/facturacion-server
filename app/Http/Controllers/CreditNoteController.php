<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Billing\DocumentStateException;
use App\Http\Requests\CreditNote\StoreCreditNoteRequest;
use App\Http\Resources\CreditNoteResource;
use App\Models\CashSession;
use App\Models\Document;
use App\Models\PaymentMethod;
use App\Models\Receivable;
use App\Services\AuthorizedInvoiceArtifacts;
use App\Services\CreditNoteCalculationService;
use App\Services\CreditNoteService;
use App\Services\CreditNoteSettlementService;
use App\Support\SerializedData;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

final class CreditNoteController extends Controller
{
    private const RELATIONS = ['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product', 'sriProcess', 'creditSettlements.paymentMethod', 'creditSettlements.receivable.document'];

    public function index(Request $request): JsonResponse
    {
        $notes = Document::query()->where('type', 'credit_note')->where('company_id', $request->user()->company_id)
            ->when($request->filled('status'), fn (Builder $q) => $q->where('status', $request->string('status')->toString()))
            ->when($request->filled('original_document_id'), fn (Builder $q) => $q->where('original_document_id', $request->string('original_document_id')->toString()))
            ->with(self::RELATIONS)->latest()->limit(200)->get();

        return response()->json(['data' => CreditNoteResource::collection($notes)->resolve($request)]);
    }

    public function options(Request $request): JsonResponse
    {
        $term = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $environmentCode = $request->user()->company->environment === 'prod' ? '2' : '1';
        $invoices = Document::query()->where('type', 'invoice')->where('status', 'authorized')
            ->inSriEnvironment($environmentCode)
            ->whereColumn('credited_amount', '<', 'total')
            ->where('sri_status', 'authorized')->where('is_final_consumer', false)->whereNotNull('partner_id')
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('number', 'like', '%'.$term.'%')->orWhereHas('partner', fn (Builder $p) => $p->where('name', 'like', '%'.$term.'%'))))
            ->with('partner:id,company_id,name')->latest('issue_date')->limit(100)->get();
        $sessions = CashSession::query()->where('status', 'open')
            ->when(! $request->user()->isAdmin(), fn (Builder $q) => $q->where('user_id', $request->user()->id))
            ->with('register:id,company_id,name')->get();

        return response()->json(['data' => [
            'invoices' => $invoices->map(fn ($invoice) => ['id' => $invoice->id, 'number' => $invoice->number,
                'partner_name' => $invoice->partner?->name, 'issue_date' => $invoice->issue_date->toDateString()]),
            'payment_methods' => PaymentMethod::query()->where('active', true)->where('type', '!=', 'credit')->get(['id', 'name', 'requires_reference', 'affects_cash']),
            'cash_sessions' => $sessions->map(fn ($session) => ['id' => $session->id, 'name' => $session->register?->name]),
        ]]);
    }

    public function source(Request $request, Document $document, CreditNoteCalculationService $calculation): JsonResponse
    {
        abort_unless((string) $document->company_id === (string) $request->user()->company_id, 404);

        return $this->respond(function () use ($document, $calculation): array {
            $calculation->assertSource($document);
            $document->load(['company', 'partner', 'paymentMethod', 'paymentTerm', 'items.tax', 'items.product']);

            return [
                'invoice' => SerializedData::serializeDocument($document),
                'items' => $calculation->available($document),
                'pending_refunds' => $document->posRefunds()->where('status', 'completed')->where('fiscal_status', 'credit_note_required')
                    ->whereNotIn('id', Document::query()->where('type', 'credit_note')->where('status', '!=', 'cancelled')->whereNotNull('pos_refund_id')->select('pos_refund_id'))
                    ->get(['id', 'company_id', 'total', 'reason', 'processed_at'])
                    ->map(fn ($refund) => ['id' => $refund->id, 'total' => (string) $refund->total, 'reason' => $refund->reason]),
            ];
        });
    }

    public function preview(StoreCreditNoteRequest $request, CreditNoteCalculationService $calculation): JsonResponse
    {
        return $this->respond(fn () => $calculation->calculate(
            Document::query()->where('company_id', $request->user()->company_id)->findOrFail($request->validated('original_document_id')),
            $request->validated(),
        ));
    }

    public function store(StoreCreditNoteRequest $request, CreditNoteService $service): JsonResponse
    {
        $issue = (bool) $request->input('issue_now', true);
        abort_if($issue && ! $request->user()->hasPermission('documents.issue'), 403, 'No tienes permiso para emitir comprobantes.');

        return $this->respond(fn () => $this->resource($service->create($request->validated(), $request->user()), $request), $issue ? 202 : 201);
    }

    public function show(Request $request, Document $document): JsonResponse
    {
        $this->assertNote($document, $request);

        return response()->json(['data' => $this->resource($document, $request)]);
    }

    public function issue(Request $request, Document $document, CreditNoteService $service): JsonResponse
    {
        $this->assertNote($document, $request);

        return $this->respond(fn () => $this->resource($service->issue($document, $request->user()), $request), 202);
    }

    public function discard(Request $request, Document $document, CreditNoteService $service): JsonResponse
    {
        $this->assertNote($document, $request);

        return $this->respond(fn () => $this->resource($service->discard($document, $request->user()), $request));
    }

    public function receivables(Request $request, Document $document): JsonResponse
    {
        $this->assertNote($document, $request);
        $environment = $document->sriEnvironmentCode();
        if ($environment === null) {
            return response()->json(['data' => []]);
        }

        $rows = Receivable::query()->where('partner_id', $document->partner_id)->where('balance', '>', 0)->where('status', '!=', 'cancelled')
            ->whereHas('document', fn (Builder $q) => $q->where('status', 'authorized')
                ->where('currency', $document->currency)->inSriEnvironment($environment))
            ->with('document:id,company_id,number')->orderBy('due_date')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($row) => ['id' => $row->id, 'number' => $row->document->number,
            'installment_number' => $row->installment_number, 'balance' => (string) $row->balance])]);
    }

    public function apply(Request $request, Document $document, CreditNoteSettlementService $service): JsonResponse
    {
        $this->assertNote($document, $request);
        $data = $request->validate(['receivable_id' => ['required', 'uuid'], 'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0']]);

        return $this->respond(function () use ($request, $document, $service, $data): array {
            $service->apply($document, Receivable::query()->findOrFail($data['receivable_id']), $data['amount'], $request->user());

            return $this->resource($document->refresh(), $request);
        });
    }

    public function refund(Request $request, Document $document, CreditNoteSettlementService $service): JsonResponse
    {
        $this->assertNote($document, $request);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'], 'payment_method_id' => ['required', 'uuid'],
            'cash_session_id' => ['nullable', 'uuid'], 'reference' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->respond(function () use ($request, $document, $service, $data): array {
            $service->refund($document, $data, $request->user());

            return $this->resource($document->refresh(), $request);
        }, 201);
    }

    public function xml(Request $request, Document $document, AuthorizedInvoiceArtifacts $artifacts): Response
    {
        $this->assertNote($document, $request);
        abort_unless($document->status === 'authorized' && $document->sri_status === 'authorized', 422, 'El XML autorizado estará disponible después de la autorización del SRI.');

        return response($artifacts->authorizedXml($document), 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="NC-'.$document->number.'.xml"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function resource(Document $note, Request $request): array
    {
        return (new CreditNoteResource($note->load(self::RELATIONS)))->resolve($request);
    }

    private function assertNote(Document $note, Request $request): void
    {
        abort_unless($note->type === 'credit_note' && (string) $note->company_id === (string) $request->user()->company_id, 404);
    }

    private function respond(Closure $operation, int $status = 200): JsonResponse
    {
        try {
            return response()->json(['data' => $operation()], $status);
        } catch (ModelNotFoundException $exception) {
            throw $exception;
        } catch (DocumentStateException $exception) {
            return response()->json(['message' => $exception->getMessage()], 409);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }
}
