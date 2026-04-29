<?php

namespace App\Actions\Document;

use App\Models\Document;
use Illuminate\Database\Eloquent\Model;

class CreateDocumentAction
{
    public function execute(array $data): Model
    {
        return Document::create([
            'type' => $data['type'],
            'number' => $data['number'],
            'access_key' => $data['access_key'] ?? null,
            'partner_id' => $data['partner_id'] ?? null,
            'issue_date' => $data['issue_date'],
            'status' => $data['status'] ?? 'draft',
            'subtotal' => $data['subtotal'] ?? 0,
            'tax_total' => $data['tax_total'] ?? 0,
            'total' => $data['total'] ?? 0,
            'currency' => $data['currency'] ?? 'USD',
            'active' => $data['active'] ?? true,
        ]);
    }
}
