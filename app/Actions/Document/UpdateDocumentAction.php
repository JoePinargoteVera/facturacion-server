<?php

namespace App\Actions\Document;

use App\Domain\Billing\DocumentStateMachine;
use App\Models\Document;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class UpdateDocumentAction
{
    public function __construct(private DocumentStateMachine $stateMachine) {}

    public function execute(Document $document, array $data): Model
    {
        if ($document->type === 'invoice') {
            throw new RuntimeException('Las facturas deben modificarse mediante el flujo de borradores.');
        }

        $this->stateMachine->assertEditable($document);

        $document->update([
            'type' => $data['type'] ?? $document->type,
            'number' => $data['number'] ?? $document->number,
            'access_key' => $data['access_key'] ?? $document->access_key,
            'partner_id' => $data['partner_id'] ?? $document->partner_id,
            'issue_date' => $data['issue_date'] ?? $document->issue_date,
            'subtotal' => $data['subtotal'] ?? $document->subtotal,
            'tax_total' => $data['tax_total'] ?? $document->tax_total,
            'total' => $data['total'] ?? $document->total,
            'currency' => $data['currency'] ?? $document->currency,
            'active' => $data['active'] ?? $document->active,
        ]);

        return $document;
    }
}
