<?php

namespace App\Domain\Beneficiaries;

/** A member's relationship to the head of the family. */
enum Relationship: string
{
    case Spouse = 'spouse';
    case Child = 'child';
    case Parent = 'parent';
    case Sibling = 'sibling';
    case Grandparent = 'grandparent';
    case Grandchild = 'grandchild';
    case OtherRelative = 'other_relative';
    case NonRelative = 'non_relative';
}
