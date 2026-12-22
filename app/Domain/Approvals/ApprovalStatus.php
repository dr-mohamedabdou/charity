<?php

namespace App\Domain\Approvals;

/** Where one round of approval stands. */
enum ApprovalStatus: string
{
    case InProgress = 'in_progress';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
}
