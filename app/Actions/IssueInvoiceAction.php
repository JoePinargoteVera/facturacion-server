<?php

namespace App\Actions;

use App\Models\Document;
use App\Services\InvoiceService;
use App\Services\SriService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IssueInvoiceAction
{
    public function __construct(
        private InvoiceService $invoiceService,
        private SriService $sriService
    ) {
    }

    public function execute(Document $doc): Document
    {
        $document = DB::transaction(function () use ($doc) {
            /** @var Document|null $document */
            $document = Document::query()
                ->whereKey($doc->getKey())
                ->lockForUpdate()
                ->first();

            if (!$document) {
                throw new RuntimeException('No existe el documento a emitir.');
            }

            $document->load(['company', 'partner', 'items.tax', 'items.product']);

            if ($document->type !== 'invoice') {
                throw new RuntimeException('Solo se pueden emitir documentos de tipo invoice.');
            }

            if ($document->items->isEmpty()) {
                throw new RuntimeException('No se puede emitir una factura sin items.');
            }

            if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
                return $document;
            }

            $this->invoiceService->calculateTotals($document);

            $requiresNumbering = $document->status === 'draft'
                || str_starts_with((string) $document->number, 'DRAFT-')
                || empty($document->access_key)
                || empty($document->establishment)
                || empty($document->emission_point);

            if ($requiresNumbering) {
                $numberData = $this->invoiceService->reserveInvoiceNumberData((string) $document->company_id);

                $document->number = $numberData['sequential'];
                $document->establishment = $numberData['establishment'];
                $document->emission_point = $numberData['emission_point'];
                $document->access_key = $this->invoiceService->generateAccessKey(
                    $document,
                    $numberData['establishment'],
                    $numberData['emission_point'],
                    $numberData['sequential']
                );
            }

            $document->status = 'issued';
            $document->sri_status = 'processing';
            $document->save();

            return $document->fresh(['company', 'partner', 'items.tax', 'items.product']);
        });

        if ($document->sri_status === 'authorized' || $document->status === 'authorized') {
            return $document;
        }

        $this->sriService->process($document);

        return $document->fresh(['company', 'partner', 'items.tax', 'items.product', 'sriLogs']);
    }
}