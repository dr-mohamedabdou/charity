<?php

namespace App\Domain\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A platform-defined capability. Read-only at runtime; defined in PermissionCatalogue. */
class Permission extends Model
{
    use HasUuids;

    protected $fillable = ['code', 'name', 'module', 'description'];
}
