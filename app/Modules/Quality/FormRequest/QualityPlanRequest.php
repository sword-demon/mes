<?php

namespace App\Modules\Quality\FormRequest;

use App\Modules\Quality\Model\QualityPlan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class QualityPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function attributeRules(?QualityPlan $ignore = null): array
    {
        return [
            'code' => ['required', 'string', 'max:64', Rule::unique('mes_quality_plans', 'code')->ignore($ignore)],
            'name' => ['required', 'string', 'max:128'],
            'product_id' => ['required', 'integer', Rule::exists('mes_products', 'id')->where('status', true)],
            'inspection_type' => ['required', Rule::in(QualityPlan::TYPES)],
            'process_id' => ['nullable', 'integer', Rule::exists('mes_processes', 'id')->where('status', true)],
            'version' => ['required', 'string', 'max:32'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'is_active' => ['sometimes', 'boolean'],
            'remark' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*' => ['required', 'integer', 'distinct', Rule::exists('mes_inspection_items', 'id')],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function attributeMessages(): array
    {
        return [
            'code.unique' => '质检计划编码已存在',
            'product_id.exists' => '产品不存在或已停用',
            'inspection_type.in' => '检验类型不正确',
            'process_id.exists' => '工序不存在或已停用',
            'valid_to.after_or_equal' => '失效日期不能早于生效日期',
            'items.required' => '质检计划至少需要一个检验项目',
            'items.min' => '质检计划至少需要一个检验项目',
            'items.*.exists' => '检验项目不存在',
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('valid_to') && $this->input('valid_to') === '') {
            $this->merge(['valid_to' => null]);
        }
    }
}
