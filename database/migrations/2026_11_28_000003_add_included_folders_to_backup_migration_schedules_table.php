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
            $table->json('included_folders')->nullable()->after('source_path');
            $table->json('excluded_patterns')->nullable()->after('included_folders');
        });
    }

    public function down(): void
    {
        Schema::table('backup_migration_schedules', function (Blueprint $table): void {
            $table->dropColumn([
                'included_folders',
                'excluded_patterns',
            ]);
        });
    }
};
