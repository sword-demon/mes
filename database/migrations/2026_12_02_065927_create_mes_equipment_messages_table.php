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
        Schema::create('mes_equipment_messages', function (Blueprint $table): void {
            $table->id()->comment('主键');
            $table->foreignId('equipment_id')->comment('设备 ID')->constrained('mes_equipments')->restrictOnDelete();
            $table->string('message_key', 128)->comment('幂等键：设备 message_id 或 topic+payload 哈希');
            $table->string('topic', 255)->comment('MQTT 主题');
            $table->longText('payload')->comment('MQTT 原始报文');
            $table->string('status', 16)->default('pending')->comment('状态：pending/processing/processed/failed');
            $table->unsignedSmallInteger('attempts')->default(0)->comment('已尝试处理次数');
            $table->text('last_error')->nullable()->comment('最近一次处理失败信息');
            $table->dateTime('received_at', 6)->comment('服务端接收时间（UTC）');
            $table->dateTime('processed_at', 6)->nullable()->comment('处理成功时间（UTC）');
            $table->dateTime('failed_at', 6)->nullable()->comment('最终失败时间（UTC）');
            $table->timestamp('created_at', 6)->nullable()->comment('创建时间');
            $table->timestamp('updated_at', 6)->nullable()->comment('更新时间');

            $table->unique(['equipment_id', 'message_key'], 'mes_equipment_messages_equipment_key_unique');
            $table->index(['status', 'received_at'], 'mes_equipment_messages_status_received_index');
            $table->index(['status', 'failed_at'], 'mes_equipment_messages_status_failed_index');
            $table->index(['equipment_id', 'received_at'], 'mes_equipment_messages_equipment_received_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mes_equipment_messages');
    }
};
