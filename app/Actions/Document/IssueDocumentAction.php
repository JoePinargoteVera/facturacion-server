<?php

namespace App\Actions\Document;

use App\Actions\IssueInvoiceAction;
use App\Models\Document;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

class IssueDocumentAction
{
    public function __construct(private IssueInvoiceAction $issueInvoiceAction) {}

    public function execute(Document $document): Model
    {
        if ($document->type !== 'invoice') {
            throw new RuntimeException('El flujo de emision aun no admite este tipo de documento.');
        }

        return $this->issueInvoiceAction->execute($document);
    }
}
