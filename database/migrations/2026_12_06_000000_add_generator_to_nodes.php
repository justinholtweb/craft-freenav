<?php

declare(strict_types=1);

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nodes can list a section's entries as generated children. FreeNav 5.4 adds the same column, so
 * a site upgrading from it already has one.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('freenav_nodes') && ! Schema::hasColumn('freenav_nodes', 'generator')) {
            Schema::table('freenav_nodes', function (Blueprint $table) {
                $table->text('generator')->nullable()->after('visibilityRules');
            });
        }
    }

    public function down(): void {}
};
