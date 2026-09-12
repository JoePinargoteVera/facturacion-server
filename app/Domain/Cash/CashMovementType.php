<?php

declare(strict_types=1);

namespace App\Domain\Cash;

enum CashMovementType: string
{
    case Opening = 'opening';
    case Sale = 'sale';
    case Refund = 'refund';
    case CashIn = 'cash_in';
    case CashOut = 'cash_out';
    case Expense = 'expense';
    case Withdrawal = 'withdrawal';
    case Deposit = 'deposit';
    case Adjustment = 'adjustment';
    case Reversal = 'reversal';

    public function direction(): string
    {
        return match ($this) {
            self::Opening, self::Sale, self::CashIn, self::Adjustment => 'in',
            self::Refund, self::CashOut, self::Expense, self::Withdrawal, self::Deposit, self::Reversal => 'out',
        };
    }

    public function isManual(): bool
    {
        return in_array($this, [self::CashIn, self::CashOut, self::Withdrawal, self::Deposit, self::Adjustment], true);
    }
}
