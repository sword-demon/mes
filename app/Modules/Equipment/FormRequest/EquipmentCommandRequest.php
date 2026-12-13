<?php

namespace App\Modules\Equipment\FormRequest;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class EquipmentCommandRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'request_id' => ['required', 'uuid'],
            'action' => ['required', Rule::in(['restart', 'adjust', 'recover', 'fault'])],
            'reason' => ['required', 'string', 'max:500'],
            'parameters' => ['required_if:action,adjust', 'prohibited_unless:action,adjust', 'array:temperature,speed,pressure'],
            'parameters.temperature' => ['required_if:action,adjust', 'numeric', 'between:20,70'],
            'parameters.speed' => ['required_if:action,adjust', 'integer', 'between:0,1500'],
            'parameters.pressure' => ['required_if:action,adjust', 'numeric', 'between:0,0.9'],
        ];
    }

    /** @return array{request_id: string, action: string, reason: string, parameters?: array<string, float|int>} */
    public function commandData(): array
    {
        $data = [
            'request_id' => $this->string('request_id')->toString(),
            'action' => $this->string('action')->toString(),
            'reason' => $this->string('reason')->toString(),
        ];
        if ($data['action'] === 'adjust') {
            $data['parameters'] = [
                'temperature' => $this->float('parameters.temperature'),
                'speed' => $this->integer('parameters.speed'),
                'pressure' => $this->float('parameters.pressure'),
            ];
        }

        return $data;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'reason.required' => '请填写操作原因',
            'action.in' => '不支持的模拟器操作',
            'parameters.required_if' => '调整设备时请填写全部运行参数',
            'parameters.temperature.between' => '温度范围为 20–70 ℃',
            'parameters.speed.between' => '转速范围为 0–1500 rpm',
            'parameters.pressure.between' => '压力范围为 0–0.9 MPa',
        ];
    }
}
