<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** Someone who edited a request, and so cannot decide on it. Never changed. */
class RequestEditor extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'assistance_request_editors';

    protected $guarded = ['*'];
}
