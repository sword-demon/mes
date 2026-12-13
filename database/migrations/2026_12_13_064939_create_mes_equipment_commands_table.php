<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mes_equipment_commands', function (Blueprint $table): void {
            $table->id()->comment('主键');
            $table->uuid('request_id')->unique()->comment('幂等请求标识');
            $table->foreignId('equipment_id')->comment('设备 ID')->constrained('mes_equipments')->restrictOnDelete();
            $table->foreignId('requested_by_id')->comment('操作人 ID')->constrained('sys_users')->restrictOnDelete();
            $table->string('action', 32)->comment('模拟指令：restart/adjust/recover/fault');
            $table->json('parameters')->nullable()->comment('模拟运行参数');
            $table->string('reason', 500)->comment('操作原因');
            $table->string('status', 16)->comment('执行状态：pending/succeeded/failed/timeout');
            $table->text('result_message')->nullable()->comment('设备回执或通信结果');
            $table->dateTime('expires_at', 6)->comment('指令过期时间');
            $table->dateTime('completed_at', 6)->nullable()->comment('执行完成时间');
            $table->timestamp('created_at')->nullable()->comment('创建时间');
            $table->timestamp('updated_at')->nullable()->comment('更新时间');
            $table->index(['equipment_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mes_equipment_commands');
    }
};
