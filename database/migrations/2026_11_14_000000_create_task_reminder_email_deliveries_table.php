<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_reminder_email_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_id')->unique()->constrained('notifications')->cascadeOnDelete();
            $table->date('due_date');
            $table->string('status', 20)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->uuid('claim_token')->nullable();
            $table->timestamp('transport_accepted_at')->nullable();
            $table->string('failure_code', 80)->nullable();
            $table->timestamps();
            $table->index(['status', 'next_attempt_at']);
        });
        // No historical backfill: old notifications may already have been emailed.
    }

    public function down(): void
    {
        Schema::dropIfExists('task_reminder_email_deliveries');
    }
};
