<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_logs')) {
            if (! Schema::hasColumn('audit_logs', 'company_id')) {
                Schema::table('audit_logs', function (Blueprint $table): void {
                    $table->uuid('company_id')->nullable()->after('id');
                    $table->index(['company_id', 'created_at'], 'audit_logs_company_created_idx');
                });
            }

            DB::table('audit_logs')->orderBy('id')->chunkById(500, function ($logs): void {
                $userIds = $logs->pluck('user_id')->filter()->unique()->values();
                $companies = $userIds->isEmpty()
                    ? collect()
                    : DB::table('users')->whereIn('id', $userIds)->pluck('company_id', 'id');

                foreach ($logs as $log) {
                    $updates = [];
                    if (! $log->company_id) {
                        $companyId = $this->companyFromSnapshot($log->new_data)
                            ?? $this->companyFromSnapshot($log->old_data)
                            ?? $companies->get($log->user_id);

                        if ($companyId) {
                            $updates['company_id'] = $companyId;
                        }
                    }

                    foreach (['old_data', 'new_data'] as $column) {
                        $snapshot = $this->decodeSnapshot($log->{$column});
                        if (is_array($snapshot)) {
                            $redacted = $this->redactSnapshot($snapshot);
                            if ($redacted !== $snapshot) {
                                $updates[$column] = json_encode($redacted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                            }
                        }
                    }

                    if ($updates !== []) {
                        DB::table('audit_logs')->where('id', $log->id)->update($updates);
                    }
                }
            }, 'id', 'id');
        }

        if (Schema::hasTable('product_partner')) {
            Schema::table('product_partner', function (Blueprint $table): void {
                $table->dropIndex('product_partner_company_idx');
                $table->dropForeign(['product_id']);
                $table->dropForeign(['partner_id']);
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
                $table->foreign('partner_id')->references('id')->on('partners')->cascadeOnDelete();
            });
        }

        if (Schema::hasTable('production_orders')) {
            Schema::table('production_orders', function (Blueprint $table): void {
                $table->dropForeign(['product_id']);
                $table->dropForeign(['created_by']);
                $table->foreign('product_id')->references('id')->on('products')->restrictOnDelete();
                $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('production_orders')) {
            Schema::table('production_orders', function (Blueprint $table): void {
                $table->dropForeign(['product_id']);
                $table->dropForeign(['created_by']);
                $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
                $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            });
        }

        if (Schema::hasTable('product_partner')) {
            Schema::table('product_partner', function (Blueprint $table): void {
                $table->dropForeign(['product_id']);
                $table->dropForeign(['partner_id']);
                $table->foreign('product_id')->references('id')->on('products')->nullOnDelete();
                $table->foreign('partner_id')->references('id')->on('partners')->nullOnDelete();
                $table->index(['company_id', 'product_id', 'partner_id'], 'product_partner_company_idx');
            });
        }

        if (Schema::hasTable('audit_logs') && Schema::hasColumn('audit_logs', 'company_id')) {
            Schema::table('audit_logs', function (Blueprint $table): void {
                $table->dropIndex('audit_logs_company_created_idx');
                $table->dropColumn('company_id');
            });
        }
    }

    private function companyFromSnapshot(mixed $snapshot): ?string
    {
        $snapshot = $this->decodeSnapshot($snapshot);

        if (! is_array($snapshot)) {
            return null;
        }

        $companyId = $snapshot['company_id'] ?? null;

        return is_string($companyId) && $companyId !== '' ? $companyId : null;
    }

    private function decodeSnapshot(mixed $snapshot): ?array
    {
        if (is_string($snapshot)) {
            $snapshot = json_decode($snapshot, true);
        }

        return is_array($snapshot) ? $snapshot : null;
    }

    /** @param array<string, mixed> $snapshot
     *  @return array<string, mixed>
     */
    private function redactSnapshot(array $snapshot): array
    {
        $sensitive = '/password|token|secret|private.?key|certificate|keystore|credential|authorization|refresh.?token|access.?token|pkcs12|p12|encrypted|ciphertext/i';

        foreach ($snapshot as $key => $value) {
            if (preg_match($sensitive, (string) $key) === 1) {
                $snapshot[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $snapshot[$key] = $this->redactSnapshot($value);
            }
        }

        return $snapshot;
    }
};
