<?php

namespace App\Jobs;

use App\Models\Expense;
use App\Models\ExpenseRecurrence;
use App\Services\PayableService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class GenerateRecurringExpenses implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 3600;

    public function __construct()
    {
        $this->onQueue('maintenance');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'expense-recurrences-daily';
    }

    public function handle(TenantContext $tenantContext, ?PayableService $payableService = null): void
    {
        $payableService ??= app(PayableService::class);
        ExpenseRecurrence::withoutGlobalScopes()
            ->where('active', true)
            ->whereDate('next_run_date', '<=', today())
            ->orderBy('next_run_date')
            ->get(['id', 'company_id'])
            ->each(fn (ExpenseRecurrence $recurrence) => $tenantContext->run(
                (string) $recurrence->company_id,
                fn () => $this->generateFor((string) $recurrence->id, $payableService),
            ));
    }

    private function generateFor(string $recurrenceId, PayableService $payableService): void
    {
        DB::transaction(function () use ($recurrenceId, $payableService): void {
            $recurrence = ExpenseRecurrence::query()->whereKey($recurrenceId)->lockForUpdate()->first();
            if (! $recurrence || ! $recurrence->active) {
                return;
            }

            $generated = 0;
            $nextRun = CarbonImmutable::parse($recurrence->next_run_date)->startOfDay();
            $today = CarbonImmutable::today();

            while ($nextRun->lessThanOrEqualTo($today) && $generated < 120) {
                if ($recurrence->ends_at && $nextRun->isAfter($recurrence->ends_at)) {
                    $recurrence->active = false;
                    break;
                }

                $expense = Expense::query()->firstOrCreate(
                    [
                        'recurrence_id' => $recurrence->id,
                        'recurrence_occurrence_date' => $nextRun->toDateString(),
                    ],
                    [
                        'company_id' => $recurrence->company_id,
                        'expense_category_id' => $recurrence->expense_category_id,
                        'partner_id' => $recurrence->partner_id,
                        'cost_center_id' => $recurrence->cost_center_id,
                        'description' => $recurrence->description,
                        'expense_date' => $nextRun->toDateString(),
                        'due_date' => $nextRun->addDays($recurrence->due_days)->toDateString(),
                        'currency' => $recurrence->currency,
                        'subtotal' => $recurrence->subtotal,
                        'tax_total' => $recurrence->tax_total,
                        'total' => $recurrence->total,
                        'paid_amount' => '0.00',
                        'balance' => $recurrence->total,
                        'status' => $nextRun->addDays($recurrence->due_days)->isBefore($today) ? 'overdue' : 'pending',
                        'notes' => $recurrence->notes,
                    ],
                );
                $payableService->syncExpense($expense);

                $generated++;
                $nextRun = $this->advance($nextRun, $recurrence->frequency, $recurrence->interval);
            }

            $recurrence->forceFill([
                'next_run_date' => $nextRun->toDateString(),
                'generated_count' => $recurrence->generated_count + $generated,
                'active' => $recurrence->active && (! $recurrence->ends_at || ! $nextRun->isAfter($recurrence->ends_at)),
            ])->save();
        });
    }

    private function advance(CarbonImmutable $date, string $frequency, int $interval): CarbonImmutable
    {
        return match ($frequency) {
            'weekly' => $date->addWeeks($interval),
            'monthly' => $date->addMonthsNoOverflow($interval),
            'yearly' => $date->addYearsNoOverflow($interval),
            default => throw new \RuntimeException("Frecuencia de gasto no soportada: {$frequency}."),
        };
    }
}
