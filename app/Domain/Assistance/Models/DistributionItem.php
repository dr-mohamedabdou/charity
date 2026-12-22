<?php

namespace App\Domain\Assistance\Models;

use App\Domain\Tenancy\Models\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class DistributionItem extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $table = 'assistance_distribution_items';

    protected $guarded = ['*'];

    protected $visible = ['allocation_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:2'];
    }
}
