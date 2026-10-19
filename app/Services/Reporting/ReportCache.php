<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use Illuminate\Contracts\Cache\Repository;

final readonly class ReportCache
{
    public function __construct(private Repository $cache) {}

    /** @param array<string, mixed> $filters */
    public function remember(string $report, string $companyId, array $filters, callable $resolve): array
    {
        if (app()->runningUnitTests()
            || (config('database.default') === 'sqlite'
                && config('database.connections.sqlite.database') === ':memory:')) {
            return $resolve();
        }
        ksort($filters);
        $fingerprint = hash('sha256', json_encode($filters, JSON_THROW_ON_ERROR));

        return $this->cache->remember(
            "reports:v1:{$companyId}:{$report}:{$fingerprint}",
            now()->addSeconds(30),
            $resolve,
        );
    }
}
