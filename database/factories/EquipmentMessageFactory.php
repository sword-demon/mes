<?php

namespace Database\Factories;

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EquipmentMessage>
 */
class EquipmentMessageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'equipment_id' => Equipment::factory(),
            'message_key' => 'sha256:'.hash('sha256', fake()->unique()->uuid()),
            'topic' => 'mes/F001/EQ-TEST/data',
            'payload' => json_encode([
                'device_code' => 'EQ-TEST',
                'timestamp' => now()->toIso8601String(),
                'status' => 'running',
                'temperature' => 40,
                'speed' => 1000,
                'pressure' => 0.6,
                'output' => 1,
            ], JSON_THROW_ON_ERROR),
            'status' => EquipmentMessage::PENDING,
            'attempts' => 0,
            'received_at' => now(),
        ];
    }
}
