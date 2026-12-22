<?php

namespace App\Domain\Beneficiaries;

enum ContactType: string
{
    case Mobile = 'mobile';
    case Phone = 'phone';
    case Email = 'email';
    case Other = 'other';
}
