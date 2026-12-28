<?php

use Illuminate\Database\Migrations\Migration;

/** Checks the role that signs people in once more, because earlier versions accepted some that others could use. Changes nothing. */
return new class extends Migration
{
    public function up(): void
    {
        (require __DIR__.'/2027_01_13_000001_prove_who_is_signed_in.php')->authRole();
    }

    public function down(): void {}
};
