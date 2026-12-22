<?php

namespace App\Domain\Finance;

use App\Domain\Finance\Services\AccountService;

enum TransactionType: string
{
    case OpeningBalance = 'opening_balance';
    case Income = 'income';
    case Expense = 'expense';
    case Transfer = 'transfer';

    public function recordingPermission(): string
    {
        return match ($this) {
            self::OpeningBalance => AccountService::MANAGE,
            self::Income => 'financial_transactions.record_income',
            self::Expense => 'financial_transactions.record_expense',
            self::Transfer => 'financial_transfers.record',
        };
    }
}
