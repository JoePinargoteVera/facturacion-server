<?php

namespace App\Actions\Billing;

use App\Models\Sequence;
use Illuminate\Support\Str;

class CreateOrUpdateSequenceAction
{
    public function execute(array $data): Sequence
    {
        return Sequence::query()->updateOrCreate(
            [
                'company_id' => $data['company_id'],
                'document_type' => $data['document_type'],
            ],
            [
                'id' => Sequence::query()
                    ->where('company_id', $data['company_id'])
                    ->where('document_type', $data['document_type'])
                    ->value('id') ?? (string) Str::uuid(),
                'establishment' => $data['establishment'],
                'emission_point' => $data['emission_point'],
                'current_number' => $data['current_number'] ?? 0,
            ]
        );
    }
}
