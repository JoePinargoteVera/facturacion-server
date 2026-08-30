<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->deactivateDuplicateSequences();
        $this->backfillReservedNumbers();

        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX sequences_one_active_per_type ON sequences (company_id, document_type) WHERE active = true');
        } elseif ($driver === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX sequences_one_active_per_type ON sequences (company_id, document_type) WHERE active = 1');
        } else {
            DB::statement('CREATE UNIQUE INDEX sequences_one_active_per_type ON sequences (company_id, document_type, active)');
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('DROP INDEX sequences_one_active_per_type ON sequences');
        } else {
            DB::statement('DROP INDEX IF EXISTS sequences_one_active_per_type');
        }
    }

    private function deactivateDuplicateSequences(): void
    {
        $groups = DB::table('sequences')
            ->select(['company_id', 'document_type'])
            ->selectRaw('COUNT(*) AS aggregate')
            ->where('active', true)
            ->groupBy('company_id', 'document_type')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($groups as $group) {
            $sequences = DB::table('sequences')
                ->where('company_id', $group->company_id)
                ->where('document_type', $group->document_type)
                ->where('active', true)
                ->orderByDesc('current_number')
                ->orderBy('created_at')
                ->get();

            $winner = $sequences->first();

            if (! $winner) {
                continue;
            }

            DB::table('sequences')
                ->whereIn('id', $sequences->skip(1)->pluck('id')->all())
                ->update(['active' => false, 'updated_at' => now()]);
        }
    }

    private function backfillReservedNumbers(): void
    {
        DB::table('sequences')
            ->where('active', true)
            ->orderBy('id')
            ->chunkById(100, function ($sequences): void {
                foreach ($sequences as $sequence) {
                    $documentMaximum = DB::table('documents')
                        ->where('company_id', $sequence->company_id)
                        ->where('type', $sequence->document_type)
                        ->pluck('number')
                        ->reduce(static function (int $maximum, mixed $number): int {
                            return preg_match('/^\d{1,9}$/', (string) $number) === 1
                                ? max($maximum, (int) $number)
                                : $maximum;
                        }, 0);

                    $reserved = max((int) $sequence->current_number, $documentMaximum);

                    DB::table('sequences')->where('id', $sequence->id)->update([
                        'current_number' => $reserved,
                        'updated_at' => now(),
                    ]);
                }
            }, 'id');
    }
};
