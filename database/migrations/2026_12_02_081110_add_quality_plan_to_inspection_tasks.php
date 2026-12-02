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
        Schema::table('mes_inspection_tasks', function (Blueprint $table): void {
            $table->foreignId('quality_plan_id')
                ->nullable()
                ->after('production_order_id')
                ->comment('质检计划 ID')
                ->constrained('mes_quality_plans')
                ->nullOnDelete();
            $table->string('source', 16)
                ->default('manual')
                ->after('inspection_type')
                ->comment('来源：plan 计划/fallback 兜底/manual 手工');
            $table->index(['quality_plan_id', 'inspection_type'], 'mes_inspection_tasks_plan_type_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mes_inspection_tasks', function (Blueprint $table): void {
            $table->dropForeign(['quality_plan_id']);
            $table->dropIndex('mes_inspection_tasks_plan_type_index');
            $table->dropColumn('quality_plan_id');
            $table->dropColumn('source');
        });
    }
};
