<?php

namespace App\Actions\Document;

use App\Models\Document;
use Illuminate\Database\Eloquent\Model;

class UpdateDocumentAction
{
    public function execute(Document $document, array $data): Model
    {
        $document->update([
            'type' => $data['type'] ?? $document->type,
            'number' => $data['number'] ?? $document->number,
            'access_key' => $data['access_key'] ?? $document->access_key,
            'partner_id' => $data['partner_id'] ?? $document->partner_id,
            'issue_date' => $data['issue_date'] ?? $document->issue_date,
            'status' => $data['status'] ?? $document->status,
            'subtotal' => $data['subtotal'] ?? $document->subtotal,
            'tax_total' => $data['tax_total'] ?? $document->tax_total,
            'total' => $data['total'] ?? $document->total,
            'currency' => $data['currency'] ?? $document->currency,
            'active' => $data['active'] ?? $document->active,
        ]);

        return $document;
    }
}
