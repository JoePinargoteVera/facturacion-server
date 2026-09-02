<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_terms', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('company_id');
            $table->string('name', 100);
            $table->unsignedSmallInteger('days');
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->unique(['company_id', 'name']);
            $table->unique(['company_id', 'days']);
            $table->index(['company_id', 'active', 'days']);
        });

        Schema::table('documents', function (Blueprint $table): void {
            $table->string('sale_condition', 10)->default('cash')->after('payment_method_id');
            $table->uuid('payment_term_id')->nullable()->after('sale_condition');
            $table->foreign('payment_term_id')->references('id')->on('payment_terms')->nullOnDelete();
            $table->index(['company_id', 'sale_condition']);
        });

        $legacyDocuments = DB::table('documents')
            ->select(['id', 'company_id', 'issue_date', 'due_date', 'payment_terms_days', 'payment_schedule'])
            ->where(function ($query): void {
                $query->where('payment_terms_days', '>', 0)
                    ->orWhereNotNull('payment_schedule')
                    ->orWhereColumn('due_date', '>', 'issue_date');
            })
            ->get();

        /** @var array<string, string> $termIds */
        $termIds = [];

        foreach ($legacyDocuments as $document) {
            $issuedOn = CarbonImmutable::parse($document->issue_date)->startOfDay();
            $days = (int) $document->payment_terms_days;

            if ($days <= 0 && $document->due_date) {
                $dueOn = CarbonImmutable::parse($document->due_date)->startOfDay();
                $days = $dueOn->gt($issuedOn) ? (int) $issuedOn->diffInDays($dueOn) : 0;
            }

            if ($days <= 0 && $document->payment_schedule) {
                $schedule = json_decode((string) $document->payment_schedule, true);
                $lastDueDate = collect(is_array($schedule) ? $schedule : [])
                    ->pluck('due_date')
                    ->filter()
                    ->max();

                if ($lastDueDate) {
                    $dueOn = CarbonImmutable::parse((string) $lastDueDate)->startOfDay();
                    $days = $dueOn->gt($issuedOn) ? (int) $issuedOn->diffInDays($dueOn) : 0;
                }
            }

            if ($days <= 0) {
                continue;
            }

            $termKey = "{$document->company_id}:{$days}";
            if (! isset($termIds[$termKey])) {
                $termIds[$termKey] = (string) Str::uuid();

                DB::table('payment_terms')->insert([
                    'id' => $termIds[$termKey],
                    'company_id' => $document->company_id,
                    'name' => "Plazo migrado de {$days} dias",
                    'days' => $days,
                    'active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('documents')->where('id', $document->id)->update([
                'sale_condition' => 'credit',
                'payment_term_id' => $termIds[$termKey],
                'payment_terms_days' => $days,
                'due_date' => $document->due_date ?: $issuedOn->addDays($days)->toDateString(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'sale_condition']);
            $table->dropForeign(['payment_term_id']);
            $table->dropColumn(['sale_condition', 'payment_term_id']);
        });

        Schema::dropIfExists('payment_terms');
    }
};
