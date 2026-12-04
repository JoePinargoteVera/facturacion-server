<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Billing\DocumentStateException;
use App\Domain\Billing\DocumentStateMachine;
use App\Domain\Billing\DocumentStatus;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

final readonly class CreditNoteService
{
    public function __construct(
        private CreditNoteCalculationService $calculation,
        private InvoiceService $numbering,
        private InvoiceSnapshotService $snapshots,
        private DocumentStateMachine $states,
        private SriOutbox $outbox,
    ) {}

    public function create(array $data, User $actor): Document
    {
        return DB::transaction(function () use ($data, $actor): Document {
            $invoice = Document::query()->where('company_id', $actor->company_id)
                ->whereKey($data['original_document_id'])->lockForUpdate()->firstOrFail();
            $calculated = $this->calculation->calculate($invoice, $data);
            $reference = [
                'id' => $invoice->id, 'number' => $invoice->number, 'issue_date' => $invoice->issue_date->toDateString(),
                'access_key' => $invoice->access_key,
            ];
            $note = Document::query()->create([
                'company_id' => $invoice->company_id, 'partner_id' => $invoice->partner_id,
                'type' => 'credit_note', 'number' => 'DRAFT-'.Str::uuid(),
                'original_document_id' => $invoice->id, 'pos_refund_id' => $data['pos_refund_id'] ?? null,
                'credit_note_kind' => $data['kind'], 'credit_note_reason' => trim($data['reason']),
                'credit_note_reference' => $reference,
                'credit_note_restock' => empty($data['pos_refund_id']) && ($data['restock'] ?? false),
                'issue_date' => now((string) config('credit_notes.timezone'))->toDateString(),
                'currency' => $invoice->currency, 'status' => 'draft', 'sale_condition' => 'cash',
                'warehouse_id' => $invoice->warehouse_id,
                'subtotal' => $calculated['subtotal'], 'discount_total' => $calculated['discount_total'],
                'tax_total' => $calculated['tax_total'], 'total' => $calculated['total'],
                'balance' => '0.00', 'paid_amount' => '0.00', 'payment_status' => 'paid',
            ]);
            foreach ($calculated['items'] as $line) {
                DocumentItem::query()->create([...$line, 'id' => (string) Str::uuid(), 'document_id' => $note->id]);
            }
            if ($data['issue_now'] ?? true) {
                return $this->issue($note, $actor);
            }

            return $note;
        }, 3);
    }

    public function issue(Document $note, User $actor): Document
    {
        return DB::transaction(function () use ($note, $actor): Document {
            // All note operations lock the original invoice before its notes.
            $original = Document::query()->whereKey($note->original_document_id)->lockForUpdate()->firstOrFail();
            $locked = Document::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
            if ($locked->type !== 'credit_note' || (string) $locked->company_id !== (string) $actor->company_id) {
                throw new RuntimeException('Nota de crédito no disponible.');
            }
            if ($locked->status === 'authorized') {
                return $locked;
            }
            if (! in_array($locked->status, ['draft', 'issued', 'rejected'], true)) {
                throw new DocumentStateException('La nota de crédito no puede emitirse en su estado actual.');
            }
            $locked->load(['company', 'partner', 'items.tax', 'items.product']);
            if ($locked->status === 'draft') {
                $this->calculation->assertSource($original, $locked->credit_note_kind);
                $numbers = $this->numbering->reserveInvoiceNumberData((string) $locked->company_id, 'credit_note');
                $locked->number = implode('-', [$numbers['establishment'], $numbers['emission_point'], $numbers['sequential']]);
                $locked->establishment = $numbers['establishment'];
                $locked->emission_point = $numbers['emission_point'];
                $locked->issue_date = now((string) config('credit_notes.timezone'))->toDateString();
                $locked->access_key = $this->numbering->generateAccessKey(
                    $locked, $numbers['establishment'], $numbers['emission_point'], $numbers['sequential'],
                );
                $snapshot = $this->snapshots->capture($locked);
                if (is_array(data_get($original->issued_snapshot, 'partner'))) {
                    $snapshot['partner'] = $original->issued_snapshot['partner'];
                }
                $locked->issued_snapshot = $snapshot;
            } elseif (! $locked->access_key || $locked->sriEnvironmentCode() === null) {
                throw new DocumentStateException('La nota emitida no tiene una clave de acceso válida para reintentar.');
            }
            $locked->sri_status = 'processing';
            if (in_array($locked->status, ['draft', 'rejected'], true)) {
                $this->states->transition($locked, DocumentStatus::Issued, 'Emisión de nota de crédito.', $actor->id);
            } else {
                $locked->save();
            }
            $this->outbox->enqueue($locked);

            return $locked->refresh();
        }, 3);
    }

    public function discard(Document $note, User $actor): Document
    {
        return DB::transaction(function () use ($note, $actor): Document {
            Document::query()->whereKey($note->original_document_id)->lockForUpdate()->firstOrFail();
            $locked = Document::query()->whereKey($note->id)->lockForUpdate()->firstOrFail();
            $process = $locked->sriProcess;
            $unreceivedRejection = $locked->status === 'rejected' && $process?->state?->value === 'rejected'
                && $process->reception_accepted_at === null;
            if ($locked->status !== 'draft' && ! $unreceivedRejection) {
                throw new DocumentStateException('Solo se puede descartar un borrador o un rechazo que el SRI no recibió.');
            }
            $this->states->transition($locked, DocumentStatus::Cancelled, 'Nota descartada antes de su aceptación fiscal.', $actor->id);

            return $locked->refresh();
        }, 3);
    }
}
