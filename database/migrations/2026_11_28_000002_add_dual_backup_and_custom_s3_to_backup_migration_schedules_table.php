<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_migration_schedules', function (Blueprint $table): void {
            $table->string('target_mode', 32)->default('dual')->after('mode');
            $table->unsignedBigInteger('local_backup_host_id')->nullable()->index()->after('backup_host_id');
            $table->string('local_destination_path', 1024)->nullable()->after('source_path');
            $table->string('s3_profile_source', 32)->default('host')->after('target_mode');
            $table->string('s3_internal_endpoint', 512)->nullable()->after('s3_profile_source');
            $table->string('custom_s3_region', 64)->nullable()->after('s3_internal_endpoint');
            $table->text('custom_s3_key')->nullable()->after('custom_s3_region');
            $table->text('custom_s3_secret')->nullable()->after('custom_s3_key');
            $table->string('custom_s3_bucket', 255)->nullable()->after('custom_s3_secret');
            $table->string('custom_s3_endpoint', 512)->nullable()->after('custom_s3_bucket');
            $table->string('custom_s3_internal_endpoint', 512)->nullable()->after('custom_s3_endpoint');
            $table->boolean('custom_s3_use_path_style')->default(true)->after('custom_s3_internal_endpoint');
            $table->string('custom_s3_prefix', 255)->nullable()->after('custom_s3_use_path_style');
        });
    }

    public function down(): void
    {
        Schema::table('backup_migration_schedules', function (Blueprint $table): void {
            $table->dropColumn([
                'target_mode',
                'local_backup_host_id',
                'local_destination_path',
                's3_profile_source',
                's3_internal_endpoint',
                'custom_s3_region',
                'custom_s3_key',
                'custom_s3_secret',
                'custom_s3_bucket',
                'custom_s3_endpoint',
                'custom_s3_internal_endpoint',
                'custom_s3_use_path_style',
                'custom_s3_prefix',
            ]);
        });
    }
};
