<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('metrics', function (Blueprint $table): void {
            $table->index([
                'server_id',
                'created_at',
                'cpu_usage_percent',
                'memory_used',
                'memory_total',
                'disk_used',
                'disk_total',
                'reboot_required',
            ], 'metrics_dashboard_index');
            $table->dropIndex(['server_id', 'created_at']);
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->index('site_id');
        });
    }

    public function down(): void
    {
        Schema::table('metrics', function (Blueprint $table): void {
            $table->index(['server_id', 'created_at']);
            $table->dropIndex('metrics_dashboard_index');
        });

        Schema::table('deployments', function (Blueprint $table): void {
            $table->dropIndex(['site_id']);
        });
    }
};
