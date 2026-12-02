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
        Schema::create('mes_quality_plans', function (Blueprint $table): void {
            $table->id()->comment('主键');
            $table->string('code', 64)->unique()->comment('质检计划编码');
            $table->string('name', 128)->comment('质检计划名称');
            $table->foreignId('product_id')->comment('产品 ID')->constrained('mes_products')->restrictOnDelete();
            $table->string('inspection_type', 8)->comment('检验类型：ipqc 过程检验 / oqc 出货检验');
            $table->foreignId('process_id')->nullable()->comment('工序 ID（IPQC 必填，OQC 为空）')->constrained('mes_processes')->restrictOnDelete();
            $table->string('version', 32)->comment('计划版本');
            $table->date('valid_from')->comment('生效日期');
            $table->date('valid_to')->nullable()->comment('失效日期，空为长期有效');
            $table->boolean('is_active')->default(true)->comment('是否启用');
            $table->string('remark', 255)->nullable()->comment('备注');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->index(['product_id', 'inspection_type', 'process_id', 'is_active'], 'mes_quality_plans_scope_index');
            $table->unique(['product_id', 'inspection_type', 'process_id', 'version'], 'mes_quality_plans_scope_version_unique');
            $table->index(['valid_from', 'valid_to'], 'mes_quality_plans_validity_index');
        });

        Schema::create('mes_quality_plan_items', function (Blueprint $table): void {
            $table->id()->comment('主键');
            $table->foreignId('quality_plan_id')->comment('质检计划 ID')->constrained('mes_quality_plans')->cascadeOnDelete();
            $table->foreignId('inspection_item_id')->comment('检验项目 ID')->constrained('mes_inspection_items')->restrictOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0)->comment('显示顺序');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');

            $table->unique(['quality_plan_id', 'inspection_item_id'], 'mes_quality_plan_items_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mes_quality_plan_items');
        Schema::dropIfExists('mes_quality_plans');
    }
};
