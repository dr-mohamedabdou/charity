<?php

namespace App\Domain\Documents\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** The record of an uploaded file. PostgreSQL refuses changes to it. */
class Document extends Model
{
    use BelongsToTenant, HasUuids;

    /** Set by PostgreSQL. */
    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** The name often names a person. The rest is nobody's business outside the application. */
    protected $hidden = ['tenant_id', 'original_name', 'storage', 'encryption_key', 'sha256', 'client_reference'];

    protected function casts(): array
    {
        return ['is_sensitive' => 'boolean', 'is_on_hold' => 'boolean', 'is_deletion_requested' => 'boolean', 'is_added_after_closing' => 'boolean', 'decided_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
