<?php

namespace Database\Factories;

use App\Modules\Process\Model\Process;
use App\Modules\Product\Model\Product;
use App\Modules\Quality\Model\QualityPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QualityPlan>
 */
class QualityPlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => fake()->unique()->bothify('QP-######'),
            'name' => '质检计划',
            'product_id' => Product::factory(),
            'inspection_type' => QualityPlan::IPQC,
            'process_id' => Process::factory(),
            'version' => 'V1',
            'valid_from' => now()->subDay()->toDateString(),
            'valid_to' => null,
            'is_active' => true,
            'remark' => null,
        ];
    }

    public function oqc(): static
    {
        return $this->state(fn (): array => [
            'inspection_type' => QualityPlan::OQC,
            'process_id' => null,
        ]);
    }
}
