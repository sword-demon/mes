<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('mes_equipments', function (Blueprint $table): void {
            $table->json('run_value_map')
                ->nullable()
                ->after('heartbeat_timeout_seconds')
                ->comment('运行值映射；为空时使用默认映射');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mes_equipments', function (Blueprint $table): void {
            $table->dropColumn('run_value_map');
        });
    }
};
