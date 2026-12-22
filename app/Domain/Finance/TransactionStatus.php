<?php

namespace App\Domain\Finance;

/** Posted is final: a posted transaction never changes. */
enum TransactionStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Cancelled = 'cancelled';
}
