<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('synthetic_datasets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('dataset_key')->unique();
            $table->string('name');
            $table->unsignedInteger('seed');
            $table->unsignedInteger('expected_task_count')->default(0);
            $table->unsignedInteger('expected_mood_count')->default(0);
            $table->string('status', 16)->default('active');
            $table->timestamp('applied_at');
            $table->timestamp('cleaned_at')->nullable();
            $table->timestamps();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->uuid('synthetic_dataset_id')->nullable();
            $table->index('synthetic_dataset_id', 'tasks_synthetic_dataset_id_index');
        });
        Schema::table('moods', function (Blueprint $table) {
            $table->uuid('synthetic_dataset_id')->nullable();
            $table->index('synthetic_dataset_id', 'moods_synthetic_dataset_id_index');
        });

        Schema::create('synthetic_dataset_users', function (Blueprint $table) {
            $table->uuid('dataset_id');
            $table->unsignedBigInteger('user_id');
            $table->string('student_id');
            $table->primary(['dataset_id', 'user_id']);
            $table->unique(['dataset_id', 'student_id']);
            $table->foreign('dataset_id')->references('id')->on('synthetic_datasets')->cascadeOnDelete();
        });

        Schema::create('synthetic_dataset_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('dataset_id');
            $table->string('record_type', 8);
            $table->unsignedBigInteger('record_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->unique(['record_type', 'record_id']);
            $table->index(['dataset_id', 'record_type']);
            $table->index(['dataset_id', 'user_id']);
            $table->foreign('dataset_id')->references('id')->on('synthetic_datasets')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('synthetic_datasets') && DB::table('synthetic_datasets')->where('status', 'active')->exists()) {
            throw new LogicException('Clean all active synthetic datasets before removing their ownership manifest.');
        }
        if ((Schema::hasColumn('tasks', 'synthetic_dataset_id') && DB::table('tasks')->whereNotNull('synthetic_dataset_id')->exists())
            || (Schema::hasColumn('moods', 'synthetic_dataset_id') && DB::table('moods')->whereNotNull('synthetic_dataset_id')->exists())) {
            throw new LogicException('Remove all synthetic task and mood records before removing their ownership columns.');
        }

        foreach (['moods', 'tasks'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName): void {
                $table->dropIndex($tableName.'_synthetic_dataset_id_index');
                $table->dropColumn('synthetic_dataset_id');
            });
        }
        Schema::dropIfExists('synthetic_dataset_records');
        Schema::dropIfExists('synthetic_dataset_users');
        Schema::dropIfExists('synthetic_datasets');
    }
};
