<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->string('par_creation_key_hash', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->dropUnique(['par_creation_key_hash']);
            $table->dropColumn('par_creation_key_hash');
        });
    }
};
