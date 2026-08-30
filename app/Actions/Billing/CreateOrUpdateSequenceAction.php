<?php

namespace App\Actions\Billing;

use App\Models\Company;
use App\Models\Sequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateOrUpdateSequenceAction
{
    public function execute(array $data): Sequence
    {
        return DB::transaction(function () use ($data): Sequence {
            Company::query()->whereKey($data['company_id'])->lockForUpdate()->firstOrFail();

            $sequence = Sequence::query()
                ->where('company_id', $data['company_id'])
                ->where('document_type', $data['document_type'])
                ->orderByDesc('active')
                ->lockForUpdate()
                ->first();

            if (! $sequence) {
                $sequence = new Sequence([
                    'id' => (string) Str::uuid(),
                    'company_id' => $data['company_id'],
                    'document_type' => $data['document_type'],
                    'current_number' => 0,
                ]);
            }

            $sequence->forceFill([
                'establishment' => $data['establishment'],
                'emission_point' => $data['emission_point'],
                'active' => true,
                'current_number' => max(
                    (int) $sequence->current_number,
                    (int) ($data['current_number'] ?? 0),
                ),
            ])->save();

            return $sequence->refresh();
        });
    }
}
