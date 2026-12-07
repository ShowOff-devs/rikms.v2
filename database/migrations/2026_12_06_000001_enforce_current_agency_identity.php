<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['name', 'short_name'] as $field) {
            $hasDuplicates = DB::table('agencies')
                ->select($field)
                ->whereNull('archived_at')
                ->whereNull('deleted_at')
                ->whereNotNull($field)
                ->groupBy($field)
                ->havingRaw('count(*) > 1')
                ->exists();

            if ($hasDuplicates) {
                throw new RuntimeException("Resolve duplicate current agency {$field} values before migrating.");
            }
        }

        Schema::table('agencies', function (Blueprint $table): void {
            foreach (['name', 'short_name'] as $field) {
                $expression = "case when archived_at is null and deleted_at is null then {$field} else null end";
                $column = $table->string('current_'.$field)->nullable();
                if (DB::getDriverName() === 'pgsql') {
                    $column->storedAs($expression);
                } else {
                    $column->virtualAs($expression);
                }
                $table->unique('current_'.$field);
            }
        });
    }

    public function down(): void
    {
        Schema::table('agencies', function (Blueprint $table): void {
            $table->dropUnique(['current_name']);
            $table->dropUnique(['current_short_name']);
        });
        Schema::table('agencies', function (Blueprint $table): void {
            $table->dropColumn(['current_name', 'current_short_name']);
        });
    }
};
