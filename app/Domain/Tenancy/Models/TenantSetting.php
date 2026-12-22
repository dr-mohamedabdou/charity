<?php

namespace App\Domain\Tenancy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One setting of the current tenant. Never store passwords, tokens or API keys here. */
class TenantSetting extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = ['setting_key', 'setting_value'];

    /** Values are only exposed deliberately, never by serializing the model. */
    protected $hidden = ['setting_value'];

    protected function casts(): array
    {
        return ['setting_value' => 'array'];
    }

    public static function valueOf(string $key, mixed $default = null): mixed
    {
        $setting = static::query()->firstWhere('setting_key', $key);

        return $setting === null ? $default : $setting->setting_value;
    }

    public static function store(string $key, mixed $value): static
    {
        return static::query()->updateOrCreate(['setting_key' => $key], ['setting_value' => $value]);
    }
}
