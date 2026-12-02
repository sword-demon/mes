<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('mes_equipments', function (Blueprint $table): void {
            $table->string('connection_status', 16)
                ->default('never_connected')
                ->after('status')
                ->comment('连接状态：never_connected 未连接/online 在线/silent 失联');
            $table->dateTime('last_seen_at', 6)
                ->nullable()
                ->after('connection_status')
                ->comment('最后收到设备消息的服务端时间（UTC）');
            $table->unsignedInteger('heartbeat_timeout_seconds')
                ->nullable()
                ->after('last_seen_at')
                ->comment('失联判定阈值（秒），为空时使用全局配置');
            $table->index(['connection_status', 'enabled'], 'mes_equipments_connection_enabled_index');
        });

        DB::table('mes_equipments')->chunkById(100, function ($equipments): void {
            foreach ($equipments as $equipment) {
                $lastSeen = DB::table('mes_equipment_data')
                    ->where('equipment_id', $equipment->id)
                    ->max('created_at');

                if ($lastSeen === null) {
                    continue;
                }

                DB::table('mes_equipments')
                    ->where('id', $equipment->id)
                    ->update([
                        'connection_status' => 'online',
                        'last_seen_at' => $lastSeen,
                    ]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasIndex = collect(Schema::getIndexes('mes_equipments'))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === 'mes_equipments_connection_enabled_index');

        Schema::table('mes_equipments', function (Blueprint $table) use ($hasIndex): void {
            if ($hasIndex) {
                $table->dropIndex('mes_equipments_connection_enabled_index');
            }

            $table->dropColumn(['connection_status', 'last_seen_at', 'heartbeat_timeout_seconds']);
        });
    }
};
