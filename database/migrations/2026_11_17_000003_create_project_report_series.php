<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_report_series', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained('projects')->restrictOnDelete();
            $table->string('document_type', 40);
            $table->unsignedSmallInteger('reporting_year')->nullable();
            $table->string('reporting_period', 20)->nullable();
            $table->date('period_start_date')->nullable();
            $table->date('period_end_date')->nullable();
            $table->timestamps();

            $table->index(
                ['project_id', 'document_type', 'reporting_year', 'reporting_period'],
                'project_report_series_identity_index',
            );
        });

        Schema::table('research', function (Blueprint $table): void {
            $table->foreignId('project_report_series_id')
                ->nullable()
                ->after('document_type')
                ->constrained('project_report_series')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('research', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('project_report_series_id');
        });

        Schema::dropIfExists('project_report_series');
    }
};
