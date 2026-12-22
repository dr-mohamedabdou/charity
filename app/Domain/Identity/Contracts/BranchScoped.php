<?php

namespace App\Domain\Identity\Contracts;

/** A tenant-owned record whose access depends on a branch. */
interface BranchScoped
{
    /** Null means the record belongs to the whole organization. */
    public function branchId(): ?string;

    public function tenantId(): string;
}
