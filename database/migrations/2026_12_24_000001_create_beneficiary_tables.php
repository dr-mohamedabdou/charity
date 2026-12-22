<?php

use App\Domain\Tenancy\Database\SecuresTenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use SecuresTenantTables;

    public function up(): void
    {
        Schema::create('families', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('branch_id');
            $table->string('family_code', 50);
            $table->string('name');
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'family_code']);
            $table->index(['tenant_id', 'branch_id', 'status']);
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('beneficiaries', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('tenant_id')->constrained()->restrictOnDelete();
            $table->uuid('branch_id');
            $table->string('beneficiary_code', 50);
            $table->string('full_name');
            $table->string('national_id', 30)->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('marital_status', 20)->nullable();
            $table->string('occupation')->nullable();
            $table->string('employment_status', 100)->nullable();
            $table->decimal('monthly_income', 14, 2)->nullable();
            $table->string('education_level', 100)->nullable();
            $table->text('health_notes')->nullable();
            $table->text('address')->nullable();
            $table->string('city', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('status', 20)->default('active');
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'beneficiary_code']);
            // Missing numbers do not conflict with each other.
            $table->unique(['tenant_id', 'national_id']);
            $table->index(['tenant_id', 'branch_id', 'status']);
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('family_members', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('family_id');
            $table->uuid('beneficiary_id');
            // To the head of the family, so the head has none.
            $table->string('relationship', 30)->nullable();
            $table->boolean('is_head')->default(false);
            $table->date('started_at');
            $table->date('ended_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'family_id']);
            $table->index(['tenant_id', 'beneficiary_id']);
            $table->foreign(['tenant_id', 'family_id'])->references(['tenant_id', 'id'])->on('families')->restrictOnDelete();
            $table->foreign(['tenant_id', 'beneficiary_id'])->references(['tenant_id', 'id'])->on('beneficiaries')->restrictOnDelete();
        });

        Schema::create('beneficiary_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('beneficiary_id');
            $table->string('contact_type', 20);
            $table->string('contact_value');
            $table->boolean('is_primary')->default(false);
            $table->text('notes')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'beneficiary_id']);
            $table->foreign(['tenant_id', 'beneficiary_id'])->references(['tenant_id', 'id'])->on('beneficiaries')->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE families
                ADD CONSTRAINT families_status_check CHECK (status IN ('active', 'inactive', 'archived'));

            ALTER TABLE beneficiaries
                ADD CONSTRAINT beneficiaries_status_check CHECK (status IN ('active', 'inactive', 'archived')),
                ADD CONSTRAINT beneficiaries_national_id_check CHECK (national_id <> ''),
                ADD CONSTRAINT beneficiaries_gender_check CHECK (gender IN ('male', 'female')),
                ADD CONSTRAINT beneficiaries_marital_status_check CHECK (marital_status IN ('single', 'married', 'divorced', 'widowed')),
                ADD CONSTRAINT beneficiaries_monthly_income_check CHECK (monthly_income >= 0);

            ALTER TABLE family_members
                ADD CONSTRAINT family_members_period_check CHECK (ended_at >= started_at),
                ADD CONSTRAINT family_members_head_check CHECK (NOT is_head OR relationship IS NULL),
                ADD CONSTRAINT family_members_relationship_check CHECK (relationship IN
                    ('spouse', 'child', 'parent', 'sibling', 'grandparent', 'grandchild', 'other_relative', 'non_relative'));

            -- The approved rule: one active family membership per beneficiary.
            CREATE UNIQUE INDEX uq_active_family_membership ON family_members (tenant_id, beneficiary_id)
                WHERE ended_at IS NULL;
            CREATE UNIQUE INDEX uq_active_family_head ON family_members (tenant_id, family_id)
                WHERE is_head AND ended_at IS NULL;

            ALTER TABLE beneficiary_contacts
                ADD CONSTRAINT beneficiary_contacts_type_check CHECK (contact_type IN ('mobile', 'phone', 'email', 'other')),
                ADD CONSTRAINT beneficiary_contacts_value_check CHECK (contact_value <> '');
            CREATE UNIQUE INDEX uq_primary_beneficiary_contact ON beneficiary_contacts (tenant_id, beneficiary_id)
                WHERE is_primary;
            SQL);

        // Records are archived and memberships ended, never deleted. A membership's
        // family, beneficiary and start date cannot be rewritten.
        $this->secureTenantTable('families', 'SELECT, INSERT, UPDATE');
        $this->secureTenantTable('beneficiaries', 'SELECT, INSERT, UPDATE');
        $this->secureTenantTable('family_members', 'SELECT, INSERT, UPDATE (relationship, is_head, ended_at, notes, updated_at)');
        $this->secureTenantTable('beneficiary_contacts', 'SELECT, INSERT, UPDATE, DELETE');

        // Ending a membership is allowed; changing one that has ended is not.
        DB::unprepared(<<<SQL
            CREATE POLICY family_members_protect_history ON family_members AS RESTRICTIVE
                FOR UPDATE TO {$this->runtimeRole()} USING (ended_at IS NULL) WITH CHECK (true);
            SQL);
    }

    public function down(): void
    {
        foreach (['beneficiary_contacts', 'family_members', 'beneficiaries', 'families'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
