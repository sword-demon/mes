<?php

namespace App\Modules\Quality\FormRequest;

use App\Modules\Quality\Model\QualityPlan;

class UpdateQualityPlanRequest extends QualityPlanRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        /** @var QualityPlan $plan */
        $plan = $this->route('plan');

        return $this->attributeRules($plan);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->attributeMessages();
    }
}
