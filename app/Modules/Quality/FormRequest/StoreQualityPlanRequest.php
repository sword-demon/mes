<?php

namespace App\Modules\Quality\FormRequest;

class StoreQualityPlanRequest extends QualityPlanRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return $this->attributeRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->attributeMessages();
    }
}
