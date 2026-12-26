<?php

namespace App\Domain\Finance;

/** How income arrived or an expense was paid. */
enum PaymentMethod: string
{
    case Cash = 'cash';
    case BankTransfer = 'bank_transfer';
    case EWallet = 'e_wallet';
    case Cheque = 'cheque';
    case Voucher = 'voucher';
    case Other = 'other';

    /** @return list<self> */
    public static function for(AccountType $type): array
    {
        return match ($type) {
            AccountType::Cashbox => [self::Cash],
            AccountType::Bank => [self::BankTransfer, self::Cheque, self::Other],
            AccountType::EWallet => [self::EWallet],
            AccountType::Voucher => [self::Voucher],
        };
    }
}
