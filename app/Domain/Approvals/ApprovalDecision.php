<?php

namespace App\Domain\Approvals;

/** What an approver can decide at a step. */
enum ApprovalDecision: string
{
    case Approve = 'approve';
    case Reject = 'reject';
    case Return = 'return';
}
