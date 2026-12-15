<?php

namespace App\Http\Requests\Employee;

use App\Enums\TrackingState;
use App\Rules\Ulid;
use Carbon\CarbonImmutable;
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

    /** @return array<string, int|bool|string> */
    public function recorderDiagnostics(): array
    {
        $data = $this->input('recorder');
        if (! is_array($data)) {
            return [];
        }

        $diagnostics = [];
        foreach (['started_at_ms', 'last_callback_at_ms', 'last_valid_fix_at_ms', 'last_saved_fix_at_ms', 'last_problem_at_ms'] as $key) {
            $value = $data[$key] ?? null;
            if (is_int($value) && $value > 0 && $value <= 4102444800000) {
                $diagnostics[substr($key, 0, -3)] = CarbonImmutable::createFromTimestampMsUTC($value)->toISOString();
            }
        }
        foreach (['callbacks', 'stale_or_duplicate_fixes', 'invalid_fixes', 'poor_accuracy_fixes', 'motion_rejections', 'mock_fixes', 'recovery_attempts', 'provider_fallbacks', 'sqlite_failures', 'pending_writes'] as $key) {
            $value = $data[$key] ?? null;
            if (is_int($value) && $value >= 0 && $value <= 10000000) {
                $diagnostics[$key] = $value;
            }
        }
        foreach (['restored', 'background_location_allowed', 'precise_location_allowed', 'location_enabled', 'wake_lock_held'] as $key) {
            if (is_bool($data[$key] ?? null)) {
                $diagnostics[$key] = $data[$key];
            }
        }
        if (in_array($data['provider_mode'] ?? null, ['fused', 'platform'], true)) {
            $diagnostics['provider_mode'] = $data['provider_mode'];
        }
        if (in_array($data['last_problem'] ?? null, ['gps_timeout', 'provider_failed', 'provider_unavailable', 'permission_removed', 'sqlite_write_failed', 'mock_location'], true)) {
            $diagnostics['last_problem'] = $data['last_problem'];
        }

        return $diagnostics;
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
