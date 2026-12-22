<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextViolation;
use App\Domain\Tenancy\Models\Branch;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;

/** Required tests 1 to 5: schema, relationships and constraints. */
class SchemaTest extends TenancyTestCase
{
    private const UNIQUE_VIOLATION = '23505';

    private const FOREIGN_KEY_VIOLATION = '23503';

    private const CHECK_VIOLATION = '23514';

    public function test_tenants_are_created_with_uuid_keys_and_defaults(): void
    {
        $this->assertSame(2, $this->owner()->table('tenants')->count());

        foreach ([$this->tenantA, $this->tenantB] as $tenant) {
            $this->assertTrue(Str::isUuid($tenant->id));
        }

        // Inserted without the model, to prove the database's own defaults.
        $this->owner()->insert("insert into tenants (name, slug) values ('Raw', 'raw')");
        $row = $this->owner()->table('tenants')->where('slug', 'raw')->first();

        $this->assertTrue(Str::isUuid($row->id));
        $this->assertSame(
            ['active', 'Africa/Cairo', 'ar', 'EGP'],
            [$row->status, $row->timezone, $row->locale, $row->currency_code],
        );
    }

    public function test_column_types_match_the_design(): void
    {
        $types = $this->owner()->table('information_schema.columns')
            ->where('table_schema', 'public')
            ->whereIn('table_name', ['tenants', 'branches', 'tenant_settings'])
            ->get()
            ->mapWithKeys(fn ($c) => ["{$c->table_name}.{$c->column_name}" => $c->data_type]);

        foreach (['tenants', 'branches', 'tenant_settings'] as $table) {
            $this->assertSame('uuid', $types["{$table}.id"]);
            $this->assertSame('timestamp with time zone', $types["{$table}.created_at"]);
            $this->assertSame('timestamp with time zone', $types["{$table}.updated_at"]);
        }

        $this->assertSame('jsonb', $types['tenant_settings.setting_value']);
    }

    #[DataProvider('invalidTenants')]
    public function test_invalid_tenant_values_are_rejected(string $state, array $attributes): void
    {
        $this->assertSqlState($state, fn () => $this->owner()->table('tenants')->insert([
            'name' => 'Invalid', 'slug' => 'invalid', ...$attributes,
        ]));
    }

    public static function invalidTenants(): array
    {
        return [
            'duplicate slug' => [self::UNIQUE_VIOLATION, ['slug' => 'charity-a']],
            'slug that is not a DNS label' => [self::CHECK_VIOLATION, ['slug' => 'Not_A_Label']],
            'slug longer than a DNS label' => [self::CHECK_VIOLATION, ['slug' => str_repeat('a', 64)]],
            'unknown status' => [self::CHECK_VIOLATION, ['status' => 'unknown']],
            'lowercase currency' => [self::CHECK_VIOLATION, ['currency_code' => 'egp']],
        ];
    }

    public function test_branches_and_settings_belong_to_their_tenant(): void
    {
        $this->asTenant($this->tenantA, function (Tenant $tenant) {
            $this->assertEqualsCanonicalizing(['A1', 'A2'], $tenant->branches->pluck('code')->all());
            $this->assertSame(['theme'], $tenant->settings->pluck('setting_key')->all());
            $this->assertTrue(Branch::firstWhere('code', 'A1')->tenant->is($tenant));
        });

        $this->asTenant($this->tenantB, function (Tenant $tenant) {
            $this->assertSame(['B1'], $tenant->branches->pluck('code')->all());
        });
    }

    public function test_active_scope_excludes_inactive_branches(): void
    {
        $this->asTenant($this->tenantA, function () {
            Branch::firstWhere('code', 'A2')->update(['is_active' => false]);

            $this->assertSame(['A1'], Branch::active()->pluck('code')->all());
        });
    }

    public function test_branch_code_is_unique_within_a_tenant_only(): void
    {
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->asTenant(
            $this->tenantA, fn () => Branch::create(['code' => 'A1', 'name' => 'Duplicate']),
        ));

        $this->asTenant($this->tenantB, fn () => Branch::create(['code' => 'A1', 'name' => 'Allowed']));

        $this->assertSame(['A1', 'B1'], $this->branchCodesOf($this->tenantB));
    }

    public function test_setting_key_is_unique_within_a_tenant_only(): void
    {
        // The fixtures already store "theme" for both tenants.
        $this->assertSqlState(self::UNIQUE_VIOLATION, fn () => $this->asTenant(
            $this->tenantA, fn () => TenantSetting::create(['setting_key' => 'theme', 'setting_value' => []]),
        ));

        $this->asTenant($this->tenantA, fn () => $this->assertSame('green', TenantSetting::valueOf('theme')['color']));
        $this->asTenant($this->tenantB, fn () => $this->assertSame('blue', TenantSetting::valueOf('theme')['color']));
    }

    public function test_settings_are_updated_in_place_and_fall_back_to_a_default(): void
    {
        $this->asTenant($this->tenantA, function () {
            TenantSetting::store('theme', 'plain');

            $this->assertSame('plain', TenantSetting::valueOf('theme'));
            $this->assertSame(1, TenantSetting::count());
            $this->assertSame('fallback', TenantSetting::valueOf('missing', 'fallback'));
        });
    }

    public function test_private_attributes_are_not_serialized(): void
    {
        $this->tenantA->fill(['registration_number' => 'REG-1', 'email' => 'a@example.test']);

        $this->assertArrayNotHasKey('registration_number', $this->tenantA->toArray());
        $this->assertArrayNotHasKey('email', $this->tenantA->toArray());

        $this->asTenant($this->tenantA, function () {
            $this->assertArrayNotHasKey('setting_value', TenantSetting::first()->toArray());
        });
    }

    public function test_composite_foreign_key_rejects_a_branch_of_another_tenant(): void
    {
        // No Milestone 1 table references a branch, so the convention is proven on a temporary one.
        $this->owner()->unprepared(<<<'SQL'
            DROP TABLE IF EXISTS composite_key_probe;
            CREATE TABLE composite_key_probe (
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                branch_id uuid,
                FOREIGN KEY (tenant_id, branch_id) REFERENCES branches (tenant_id, id)
            );
            SQL);
        $this->owner()->statement('GRANT INSERT ON composite_key_probe TO '.DB::getConfig('username'));

        try {
            $insert = fn (?string $branchId) => $this->withDatabaseTenant($this->tenantA, fn () => DB::table('composite_key_probe')
                ->insert(['tenant_id' => $this->tenantA->id, 'branch_id' => $branchId]));

            $this->assertTrue($insert($this->branches['A1']));
            $this->assertSqlState(self::FOREIGN_KEY_VIOLATION, fn () => $insert($this->branches['B1']));

            // MATCH SIMPLE: a null branch means "organization-wide" and is not checked.
            $this->assertTrue($insert(null));
        } finally {
            $this->owner()->statement('DROP TABLE composite_key_probe');
        }
    }

    public function test_models_refuse_records_of_another_tenant(): void
    {
        $this->expectException(TenantContextViolation::class);

        $this->asTenant($this->tenantA, function () {
            (new Branch)->forceFill(['tenant_id' => $this->tenantB->id, 'code' => 'X', 'name' => 'X'])->save();
        });
    }
}
