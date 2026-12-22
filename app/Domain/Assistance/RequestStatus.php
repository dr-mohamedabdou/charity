<?php

namespace App\Domain\Assistance;

/** Where a request stands. How much has been delivered is worked out from the deliveries. */
enum RequestStatus: string
{
    case Draft = 'draft';
    case InReview = 'in_review';
    case Returned = 'returned';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Withdrawn = 'withdrawn';
    case Completed = 'completed';
    case Closed = 'closed';

    public function isEditable(): bool
    {
        return $this === self::Draft || $this === self::Returned;
    }
}
