<?php

namespace App\Domain\Finance;

enum ReversalKind: string
{
    /** It was recorded wrongly: undone on its own date and in its own account. */
    case Correction = 'correction';

    /** The money really came back, on the day it did and wherever it was put. */
    case Refund = 'refund';
}
