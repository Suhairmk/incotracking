<?php

namespace App\Http\Requests\Employee;

use App\Enums\TrackingState;
use App\Rules\Ulid;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class TrackingBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'start_client_id' => ['required', new Ulid],
            'batch_id' => ['nullable', new Ulid],
            'tracking_state' => [
                'required',
                Rule::in([
                    TrackingState::Unknown->value,
                    TrackingState::Moving->value,
                    TrackingState::Stationary->value,
                    TrackingState::Interrupted->value,
                ]),
            ],
            'heartbeat' => ['sometimes', 'boolean'],
            'points' => ['present', 'array', 'max:'.(int) config('tracking.batch_max_points', 500)],
            'points.*.client_point_id' => ['required', new Ulid, 'distinct'],
            'points.*.latitude' => ['required', 'numeric', 'between:-90,90'],
            'points.*.longitude' => ['required', 'numeric', 'between:-180,180'],
            'points.*.accuracy_meters' => ['required', 'numeric', 'between:0,65535'],
            'points.*.speed_kmh' => ['nullable', 'numeric', 'between:0,500'],
            'points.*.heading_degrees' => ['nullable', 'numeric', 'between:0,360'],
            'points.*.recorded_at' => ['required', 'date'],
            'points.*.motion_activity' => ['nullable', Rule::in(['vehicle', 'walking', 'stationary', 'unknown'])],
            'points.*.break_before' => ['sometimes', 'boolean'],
            'points.*.is_mock' => ['sometimes', 'boolean'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        Log::channel('gps')->warning('tracking.upload_invalid', [
            'employee_id' => $this->user()?->id,
            'error_count' => $validator->errors()->count(),
        ]);

        parent::failedValidation($validator);
    }
}
