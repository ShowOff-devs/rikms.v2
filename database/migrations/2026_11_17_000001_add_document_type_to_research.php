<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->string('document_type', 40)->nullable()->after('category')->index();
        });
    }

    public function down(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->dropIndex(['document_type']);
            $table->dropColumn('document_type');
        });
    }
};
