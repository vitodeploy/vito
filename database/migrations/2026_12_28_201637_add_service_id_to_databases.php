<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['databases', 'database_users'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->foreignId('service_id')->nullable()->after('server_id')->constrained()->nullOnDelete();
            });
        }

        $serverIds = DB::table('services')->where('type', 'database')->distinct()->pluck('server_id');

        foreach ($serverIds as $serverId) {
            $services = DB::table('services')
                ->where('server_id', $serverId)
                ->where('type', 'database')
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->get();

            $first = $services->first();

            DB::table('services')->where('id', $first->id)->update(['is_default' => 1]);
            DB::table('services')->whereIn('id', $services->skip(1)->pluck('id'))->update(['is_default' => 0]);

            DB::table('databases')->where('server_id', $serverId)->update(['service_id' => $first->id]);
            DB::table('database_users')->where('server_id', $serverId)->update(['service_id' => $first->id]);

            foreach ($services->skip(1) as $service) {
                if (in_array($service->status, ['installing', 'installation_failed', 'uninstalling', 'failed'], true)) {
                    continue;
                }

                $typeData = json_decode((string) $service->type_data, true);
                $typeData = is_array($typeData) ? $typeData : [];
                $typeData['needs_sync'] = ['databases', 'users'];

                DB::table('services')->where('id', $service->id)->update(['type_data' => json_encode($typeData)]);
            }
        }
    }

    public function down(): void
    {
        foreach (['databases', 'database_users'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('service_id');
            });
        }
    }
};
