<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('documents')
            ->where('type', 'invoice')
            ->whereNotNull('establishment')
            ->whereNotNull('emission_point')
            ->orderBy('id')
            ->chunk(200, function ($documents): void {
                foreach ($documents as $document) {
                    $number = trim((string) $document->number);
                    if (preg_match('/^\d{1,9}$/', $number) !== 1) {
                        continue;
                    }

                    DB::table('documents')->where('id', $document->id)->update([
                        'number' => sprintf(
                            '%03d-%03d-%09d',
                            $document->establishment,
                            $document->emission_point,
                            $number,
                        ),
                    ]);
                }
            });
    }

    public function down(): void
    {
        DB::table('documents')
            ->where('type', 'invoice')
            ->orderBy('id')
            ->chunk(200, function ($documents): void {
                foreach ($documents as $document) {
                    if (preg_match('/^\d{3}-\d{3}-(\d{9})$/', (string) $document->number, $matches) !== 1) {
                        continue;
                    }

                    DB::table('documents')->where('id', $document->id)->update(['number' => $matches[1]]);
                }
            });
    }
};
