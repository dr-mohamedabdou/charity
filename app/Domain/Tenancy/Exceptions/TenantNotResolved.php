<?php

namespace App\Domain\Tenancy\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The request or job does not identify an existing tenant. */
class TenantNotResolved extends NotFoundHttpException
{
    public function __construct()
    {
        parent::__construct('Organization not found.');
    }
}
