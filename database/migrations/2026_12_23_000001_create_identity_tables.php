<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('tenant_id')->constrained()->restrictOnDelete();
            // The user's home branch. Informational: it grants no access.
            $table->uuid('branch_id')->nullable();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            // The only way to reach every branch; see docs/authorization-model.md.
            $table->boolean('organization_wide_access')->default(false);
            $table->timestampTz('last_login_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'email']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'branch_id']);
            $table->index(['tenant_id', 'is_active']);
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->foreignUuid('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('code', 100);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
        });

        // Platform-wide, so it has no tenant_id.
        Schema::create('permissions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->string('code', 100)->unique();
            $table->string('name');
            $table->string('module', 50)->index();
            $table->text('description')->nullable();
            $table->timestampsTz();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('role_id');
            $table->foreignUuid('permission_id')->index()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'role_id', 'permission_id']);
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->cascadeOnDelete();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->uuid('role_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'user_id', 'role_id']);
            $table->index(['tenant_id', 'role_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            // A role in use cannot be deleted, so nobody loses access as a side effect.
            $table->foreign(['tenant_id', 'role_id'])->references(['tenant_id', 'id'])->on('roles')->restrictOnDelete();
        });

        Schema::create('user_branch_access', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->uuid('branch_id');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['tenant_id', 'user_id', 'branch_id']);
            $table->index(['tenant_id', 'branch_id']);
            $table->foreign(['tenant_id', 'user_id'])->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['tenant_id', 'branch_id'])->references(['tenant_id', 'id'])->on('branches')->restrictOnDelete();
        });

        // Lowercase addresses make the unique key case-insensitive.
        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD CONSTRAINT users_email_check CHECK (email = lower(btrim(email)) AND email <> '');
            ALTER TABLE roles ADD CONSTRAINT roles_code_check CHECK (code ~ '^[a-z0-9]+(-[a-z0-9]+)*$');
            ALTER TABLE permissions ADD CONSTRAINT permissions_code_check CHECK (code ~ '^[a-z_]+\.[a-z_]+$');
            SQL);
    }

    public function down(): void
    {
        foreach (['user_branch_access', 'user_roles', 'role_permissions', 'permissions', 'roles', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
