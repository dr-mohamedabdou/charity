<?php

namespace App\Domain\Finance;

enum TransactionType: string
{
    case OpeningBalance = 'opening_balance';
    case Income = 'income';
    case Expense = 'expense';
    case Transfer = 'transfer';

    /** Income at the counter may be posted by whoever received it. */
    public function needsTwoPeople(): bool
    {
        return $this !== self::Income;
    }
}
