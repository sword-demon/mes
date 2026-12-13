<?php

namespace Database\Factories;

use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentCommand;
use App\Modules\System\Model\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<EquipmentCommand> */
class EquipmentCommandFactory extends Factory
{
    protected $model = EquipmentCommand::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'request_id' => (string) Str::uuid(), 'equipment_id' => Equipment::factory(),
            'requested_by_id' => User::factory(), 'action' => 'restart',
            'reason' => '测试模拟器重启', 'status' => 'pending',
            'expires_at' => now()->addSeconds(15),
        ];
    }
}
