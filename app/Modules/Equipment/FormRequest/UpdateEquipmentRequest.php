<?php

namespace App\Modules\Equipment\FormRequest;

use App\Modules\Equipment\Model\Equipment;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateEquipmentRequest extends EquipmentRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $rules = array_map(
            static fn (array $rules): array => ['sometimes', ...$rules],
            $this->attributeRules($this->route('equipment')),
        );

        return [
            ...$rules,
            'status' => ['sometimes', 'required', Rule::in(Equipment::STATUSES)],
            'enabled' => ['sometimes', 'required', 'boolean'],
            'run_value_map' => ['sometimes', 'nullable', 'array'],
            'run_value_map.*.raw' => ['required', 'string', 'max:64'],
            'run_value_map.*.status' => ['required', Rule::in(Equipment::STATUSES)],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rows = $this->input('run_value_map');

            if (! is_array($rows)) {
                return;
            }

            $raws = [];

            foreach ($rows as $row) {
                if (is_array($row) && is_string($row['raw'] ?? null)) {
                    $raws[] = $row['raw'];
                }
            }

            if (count($raws) !== count(array_unique($raws))) {
                $validator->errors()->add('run_value_map', '同一个原始值不能出现两次');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->attributeMessages();
    }
}
