<?php

namespace App\Domain\Finance;

enum ReversalKind: string
{
    /** It was recorded wrongly: undone in its own account and, unless the books are closed, on its own date. */
    case Correction = 'correction';

    /** The money really came back, on the day it did and wherever it was put. */
    case Refund = 'refund';
}
