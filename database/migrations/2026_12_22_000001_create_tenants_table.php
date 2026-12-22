<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->string('name');
            $table->string('slug', 100)->unique();
            $table->string('legal_name')->nullable();
            $table->string('registration_number', 100)->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 50)->nullable();
            $table->text('address')->nullable();
            $table->string('logo_path', 500)->nullable();
            $table->string('status', 30)->default('active');
            $table->string('timezone', 100)->default('Africa/Cairo');
            $table->string('locale', 10)->default('ar');
            $table->char('currency_code', 3)->default('EGP');
            $table->timestampsTz();
        });

        // The slug is used as a subdomain, so it must be a valid DNS label.
        DB::statement(<<<'SQL'
            ALTER TABLE tenants
                ADD CONSTRAINT tenants_slug_check CHECK (slug ~ '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$'),
                ADD CONSTRAINT tenants_status_check CHECK (status IN ('active', 'inactive', 'suspended')),
                ADD CONSTRAINT tenants_currency_code_check CHECK (currency_code ~ '^[A-Z]{3}$')
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
