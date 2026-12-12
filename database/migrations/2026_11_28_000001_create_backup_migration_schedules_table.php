<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_migration_schedules', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('backup_host_id')->nullable()->index();
            $table->unsignedInteger('server_id')->nullable()->index();
            $table->string('mode', 32)->default('custom_path');
            $table->string('source_path')->nullable();
            $table->string('cron_expression', 64)->default('0 * * * *');
            $table->boolean('only_when_online')->default(false);
            $table->boolean('dry_run')->default(false);
            $table->boolean('delete_source_after_success')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->string('last_status', 32)->nullable();
            $table->text('last_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_migration_schedules');
    }
};
