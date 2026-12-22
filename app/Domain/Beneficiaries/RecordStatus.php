<?php

namespace App\Domain\Beneficiaries;

enum RecordStatus: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';
}
