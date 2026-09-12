<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use Carbon\CarbonImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class ReportingPeriod
{
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public CarbonImmutable $previousFrom,
        public CarbonImmutable $previousTo,
        public string $timezone,
    ) {}

    public static function fromFilters(array $filters): self
    {
        $timezone = (string) ($filters['timezone'] ?? config('app.timezone', 'UTC'));
        $zone = new DateTimeZone($timezone);
        $today = CarbonImmutable::now($zone)->startOfDay();
        $from = isset($filters['from'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $filters['from'], $zone)
            : $today->startOfMonth();
        $to = isset($filters['to'])
            ? CarbonImmutable::createFromFormat('!Y-m-d', (string) $filters['to'], $zone)
            : $today;

        if (! $from || ! $to || $to->isBefore($from)) {
            throw new InvalidArgumentException('El período del reporte no es válido.');
        }

        $days = (int) $from->diffInDays($to) + 1;
        if ($days > 366) {
            throw new InvalidArgumentException('El período del reporte no puede superar 366 días.');
        }

        $previousTo = $from->subDay();
        $previousFrom = $previousTo->subDays($days - 1);
        // Calendar comparisons retain the elapsed portion of the selected period.
        $comparison = $filters['comparison'] ?? 'previous';
        if ($comparison === 'week') {
            $previousFrom = $from->subWeek();
            $previousTo = $to->subWeek();
        } elseif (in_array($comparison, ['month', 'quarter', 'year'], true)) {
            $months = ['month' => 1, 'quarter' => 3, 'year' => 12][$comparison];
            $previousFrom = $from->subMonthsNoOverflow($months);
            $previousTo = $to->subMonthsNoOverflow($months);
        }

        return new self(
            $from,
            $to,
            $previousFrom,
            $previousTo,
            $timezone,
        );
    }

    public function days(): int
    {
        return (int) $this->from->diffInDays($this->to) + 1;
    }

    public function databaseStart(CarbonImmutable $date): CarbonImmutable
    {
        return $date->startOfDay()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    public function databaseEnd(CarbonImmutable $date): CarbonImmutable
    {
        return $date->endOfDay()->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /** @return array{from: string, to: string, days: int} */
    public function current(): array
    {
        return ['from' => $this->from->toDateString(), 'to' => $this->to->toDateString(), 'days' => $this->days()];
    }

    /** @return array{from: string, to: string, days: int} */
    public function previous(): array
    {
        return [
            'from' => $this->previousFrom->toDateString(),
            'to' => $this->previousTo->toDateString(),
            'days' => (int) $this->previousFrom->diffInDays($this->previousTo) + 1,
        ];
    }
}
