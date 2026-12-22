<?php

namespace App\Domain\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** The authenticated user does not belong to the resolved tenant. */
class TenantAccessDenied extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('You do not have access to this organization.');
    }
}
