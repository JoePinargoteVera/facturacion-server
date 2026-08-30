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

        return new self(
            $from,
            $to,
            $previousTo->subDays($days - 1),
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
            'days' => $this->days(),
        ];
    }
}
