<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('research_report_details', function (Blueprint $table): void {
            $table->date('period_start_date')->nullable()->after('reporting_period');
            $table->date('period_end_date')->nullable()->after('period_start_date');
            $table->decimal('period_allotted_budget', 15, 2)->nullable()->after('financial_as_of_date');
            $table->decimal('period_released_amount', 15, 2)->nullable()->after('period_allotted_budget');
            $table->decimal('period_obligated_amount', 15, 2)->nullable()->after('period_released_amount');
            $table->decimal('period_utilized_amount', 15, 2)->nullable()->after('period_obligated_amount');
        });

        Schema::table('research_performance_items', function (Blueprint $table): void {
            $table->decimal('cumulative_target_value', 18, 4)->nullable()->after('actual_numeric_value');
            $table->decimal('cumulative_actual_value', 18, 4)->nullable()->after('cumulative_target_value');
            $table->decimal('physical_variance', 18, 4)->nullable()->after('cumulative_actual_value');
            $table->text('variance_explanation')->nullable()->after('physical_variance');
        });

        Schema::create('par_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('research_id')->constrained('research')->cascadeOnDelete();
            $table->text('description');
            $table->text('impact')->nullable();
            $table->string('status', 30)->default('open');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['research_id', 'sort_order']);
        });

        Schema::create('par_corrective_actions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('research_id')->constrained('research')->cascadeOnDelete();
            $table->foreignId('par_issue_id')->nullable()->constrained('par_issues')->nullOnDelete();
            $table->text('description');
            $table->string('owner', 255)->nullable();
            $table->date('due_date')->nullable();
            $table->string('status', 30)->default('planned');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['research_id', 'sort_order']);
        });

        Schema::create('par_next_period_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('research_id')->constrained('research')->cascadeOnDelete();
            $table->text('activity');
            $table->decimal('target_value', 18, 4)->nullable();
            $table->string('target_unit', 80)->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['research_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('par_next_period_activities');
        Schema::dropIfExists('par_corrective_actions');
        Schema::dropIfExists('par_issues');

        Schema::table('research_performance_items', function (Blueprint $table): void {
            $table->dropColumn(['cumulative_target_value', 'cumulative_actual_value', 'physical_variance', 'variance_explanation']);
        });

        Schema::table('research_report_details', function (Blueprint $table): void {
            $table->dropColumn(['period_start_date', 'period_end_date', 'period_allotted_budget', 'period_released_amount', 'period_obligated_amount', 'period_utilized_amount']);
        });
    }
};
