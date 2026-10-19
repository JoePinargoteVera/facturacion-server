<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class OperationsStatus extends Command
{
    protected $signature = 'operations:status {--json : Entregar el estado en JSON para monitoreo}';

    protected $description = 'Resume cola, procesos SRI y vencimiento de certificados sin exponer datos sensibles.';

    public function handle(): int
    {
        $metrics = [
            'queue.pending' => $this->count('jobs'),
            'queue.oldest_pending_seconds' => $this->oldestPendingJobSeconds(),
            'queue.failed' => $this->count('failed_jobs'),
            'sri.active' => $this->count('sri_processes', fn ($query) => $query->whereNotIn('state', ['authorized', 'rejected'])),
            'sri.failed' => $this->count('sri_processes', fn ($query) => $query->where('state', 'failed')),
            'certificates.expiring_30_days' => $this->count('digital_certificates', fn ($query) => $query
                ->where('is_active', true)
                ->whereDate('expires_at', '>=', today()->toDateString())
                ->whereDate('expires_at', '<=', today()->addDays(30)->toDateString())),
            'certificates.expired_active' => $this->count('digital_certificates', fn ($query) => $query
                ->where('is_active', true)
                ->whereDate('expires_at', '<', today()->toDateString())),
        ];
        $alerts = array_filter($metrics, static function (int $value, string $name): bool {
            return match ($name) {
                'queue.pending' => $value >= config('operations.queue_pending_alert_threshold'),
                'queue.oldest_pending_seconds' => $value >= config('operations.queue_oldest_job_alert_seconds'),
                default => $value > 0,
            };
        }, ARRAY_FILTER_USE_BOTH);
        $result = ['ok' => $alerts === [], 'metrics' => $metrics, 'alerts' => $alerts];

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Indicador', 'Cantidad'], collect($metrics)->map(
                static fn (int $value, string $name): array => [$name, $value],
            )->values()->all());
            $alerts === [] ? $this->info('Estado operativo sin alertas.') : $this->warn('Se detectaron alertas operativas; consulte el runbook de Fase 8.');
        }

        return $alerts === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @param (callable(Builder): void)|null $constraints */
    private function count(string $table, ?callable $constraints = null): int
    {
        if (! Schema::hasTable($table)) {
            return 0;
        }

        $query = DB::table($table);
        if ($constraints) {
            $constraints($query);
        }

        return $query->count();
    }

    private function oldestPendingJobSeconds(): int
    {
        if (! Schema::hasTable('jobs')) {
            return 0;
        }

        $createdAt = DB::table('jobs')->min('created_at');

        return $createdAt === null ? 0 : max(0, now()->timestamp - (int) $createdAt);
    }
}
