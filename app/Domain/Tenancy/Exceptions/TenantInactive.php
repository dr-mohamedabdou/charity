<?php

namespace App\Domain\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** The tenant exists but may not use the platform. */
class TenantInactive extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('This organization is not active.');
    }
}
