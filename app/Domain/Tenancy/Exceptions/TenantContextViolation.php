<?php

namespace App\Domain\Tenancy\Exceptions;

use LogicException;

/** Tenant-owned work was attempted without, or outside, the current tenant context. */
class TenantContextViolation extends LogicException {}
