<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('synthetic_datasets', function (Blueprint $table): void {
            $table->unsignedInteger('expected_notification_count')->default(0)->after('expected_mood_count');
        });

        Schema::create('synthetic_dataset_notifications', function (Blueprint $table): void {
            $table->unsignedBigInteger('notification_id')->primary();
            $table->uuid('dataset_id');
            $table->unsignedBigInteger('user_id');
            $table->timestamps();
            $table->foreign('notification_id')->references('id')->on('notifications')->cascadeOnDelete();
            $table->foreign('dataset_id')->references('id')->on('synthetic_datasets')->cascadeOnDelete();
            $table->index(['dataset_id', 'user_id'], 'synthetic_dataset_notifications_owner_index');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('synthetic_dataset_notifications') && DB::table('synthetic_dataset_notifications')->exists()) {
            throw new \LogicException('Clean all manifested synthetic notifications before removing their ownership table.');
        }

        if (Schema::hasTable('synthetic_datasets')
            && DB::table('synthetic_datasets')->where('status', 'active')->where('expected_notification_count', '>', 0)->exists()) {
            throw new \LogicException('Clean the active synthetic notification dataset before removing its expected count.');
        }

        Schema::dropIfExists('synthetic_dataset_notifications');
        if (Schema::hasColumn('synthetic_datasets', 'expected_notification_count')) {
            Schema::table('synthetic_datasets', function (Blueprint $table): void {
                $table->dropColumn('expected_notification_count');
            });
        }
    }
};
