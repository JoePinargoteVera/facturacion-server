<?php

namespace App\Actions\Document;

use App\Models\Document;
use Illuminate\Database\Eloquent\Model;

class IssueDocumentAction
{
    public function execute(Document $document): Model
    {
        $document->update([
            'status' => 'issued',
        ]);

        return $document;
    }
}
