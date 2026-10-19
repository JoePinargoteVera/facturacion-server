<?php

namespace App\Actions\Billing;

use App\Models\Company;
use App\Models\Document;
use App\Models\Sequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateOrUpdateSequenceAction
{
    public function execute(array $data): Sequence
    {
        return DB::transaction(function () use ($data): Sequence {
            Company::query()->whereKey($data['company_id'])->lockForUpdate()->firstOrFail();

            $sequence = Sequence::query()
                ->where('company_id', $data['company_id'])
                ->where('document_type', $data['document_type'])
                ->where('establishment', $data['establishment'])
                ->where('emission_point', $data['emission_point'])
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

            if ((int) $data['current_number'] < (int) $sequence->current_number) {
                throw ValidationException::withMessages([
                    'current_number' => 'El secuencial no puede ser menor al último número registrado.',
                ]);
            }

            $issuedMaximum = Document::query()
                ->where('company_id', $data['company_id'])
                ->where('type', $data['document_type'])
                ->where('establishment', $data['establishment'])
                ->where('emission_point', $data['emission_point'])
                ->pluck('number')
                ->reduce(static function (int $maximum, mixed $number): int {
                    return preg_match('/(?:^|-)\d{1,9}$/', (string) $number, $matches) === 1
                        ? max($maximum, (int) ltrim($matches[0], '-'))
                        : $maximum;
                }, 0);
            if ((int) $data['current_number'] < $issuedMaximum) {
                throw ValidationException::withMessages([
                    'current_number' => 'El secuencial no puede ser menor al último comprobante registrado.',
                ]);
            }

            Sequence::query()
                ->where('company_id', $data['company_id'])
                ->where('document_type', $data['document_type'])
                ->whereKeyNot($sequence->id)
                ->where('active', true)
                ->lockForUpdate()
                ->get()
                ->each(static fn (Sequence $other) => $other->update(['active' => false]));

            $sequence->forceFill([
                'establishment' => $data['establishment'],
                'emission_point' => $data['emission_point'],
                'active' => true,
                'current_number' => (int) $data['current_number'],
            ])->save();

            return $sequence->refresh();
        });
    }
}
