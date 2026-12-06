<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->longText('par_supplementary_metadata')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->dropColumn('par_supplementary_metadata');
        });
    }
};
