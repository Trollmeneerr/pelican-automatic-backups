<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_schedule_runs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('schedule_id')->index();
            $table->string('trigger', 16)->default('manual');
            $table->boolean('dry_run')->default(false);
            $table->string('status', 16)->default('queued')->index();
            $table->string('stage', 128)->nullable();
            $table->unsignedTinyInteger('progress')->nullable();
            $table->unsignedBigInteger('bytes_done')->nullable();
            $table->unsignedBigInteger('bytes_total')->nullable();
            $table->text('message')->nullable();
            $table->unsignedInteger('pid')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_schedule_runs');
    }
};
