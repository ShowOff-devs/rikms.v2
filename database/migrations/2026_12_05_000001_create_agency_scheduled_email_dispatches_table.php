<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_scheduled_email_dispatches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agency_id')->constrained()->cascadeOnDelete();
            $table->string('frequency', 7);
            $table->date('period_start');
            $table->unique(['user_id', 'agency_id', 'frequency', 'period_start'], 'agency_scheduled_email_period_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_scheduled_email_dispatches');
    }
};
