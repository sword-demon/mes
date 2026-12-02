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
        Schema::table('mes_inspection_task_items', function (Blueprint $table): void {
            $table->decimal('standard_value', 12, 3)
                ->nullable()
                ->after('inspection_item_id')
                ->comment('任务创建时标准值快照');
            $table->decimal('min_value', 12, 3)
                ->nullable()
                ->after('standard_value')
                ->comment('任务创建时最小允许值快照');
            $table->decimal('max_value', 12, 3)
                ->nullable()
                ->after('min_value')
                ->comment('任务创建时最大允许值快照');
        });

        DB::table('mes_inspection_task_items')->chunkById(500, function ($rows): void {
            foreach ($rows as $row) {
                $standard = DB::table('mes_inspection_standards')
                    ->where('inspection_item_id', $row->inspection_item_id)
                    ->first(['standard_value', 'min_value', 'max_value']);

                if ($standard === null) {
                    continue;
                }

                DB::table('mes_inspection_task_items')
                    ->where('id', $row->id)
                    ->update([
                        'standard_value' => $standard->standard_value,
                        'min_value' => $standard->min_value,
                        'max_value' => $standard->max_value,
                    ]);
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mes_inspection_task_items', function (Blueprint $table): void {
            $table->dropColumn(['standard_value', 'min_value', 'max_value']);
        });
    }
};
