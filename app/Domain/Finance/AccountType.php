<?php

namespace App\Domain\Finance;

enum AccountType: string
{
    case Cashbox = 'cashbox';
    case Bank = 'bank';
    case EWallet = 'e_wallet';

    /** Vouchers bought in advance, by their value. */
    case Voucher = 'voucher';
}
