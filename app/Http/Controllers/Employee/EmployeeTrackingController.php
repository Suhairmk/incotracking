<?php

namespace App\Http\Controllers\Employee;

use App\Enums\TrackingState;
use App\Http\Controllers\Controller;
use App\Http\Requests\Employee\TrackingBatchRequest;
use App\Http\Resources\AttendanceResource;
use App\Models\Attendance;
use App\Services\LocationBatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class EmployeeTrackingController extends Controller
{
    public function __construct(private readonly LocationBatchService $batchService) {}

    public function batch(TrackingBatchRequest $request): JsonResponse
    {
        $data = $request->validated();
        $context = [
            'employee_id' => $request->user()->id,
            'start_client_id' => Str::upper($data['start_client_id']),
            'batch_id' => isset($data['batch_id']) ? Str::upper($data['batch_id']) : null,
            'received_points' => count($data['points']),
        ];

        if (! config('tracking.enabled', true)) {
            Log::channel('gps')->warning('tracking.upload_disabled', $context);

            return response()->json([
                'message' => 'Tracking ingestion is temporarily disabled.',
            ], 503);
        }

        $attendance = Attendance::query()
            ->where('employee_id', $context['employee_id'])
            ->where('start_client_id', $context['start_client_id'])
            ->first();

        if (! $attendance) {
            Log::channel('gps')->warning('tracking.attendance_not_found', $context);

            return response()->json([
                'message' => 'Attendance session not found for this tracking batch.',
            ], 404);
        }

        $this->authorize('view', $attendance);

        try {
            $result = $this->batchService->ingest(
                $attendance,
                $data['points'],
                TrackingState::from($data['tracking_state']),
                $context['batch_id'],
                (bool) ($data['heartbeat'] ?? false),
                $request->recorderDiagnostics(),
            );
        } catch (Throwable $exception) {
            Log::channel('gps')->error('tracking.upload_failed', $context + [
                'attendance_id' => $attendance->id,
                'exception_type' => $exception::class,
            ]);

            throw $exception;
        }

        return response()->json([
            'data' => [
                'acknowledged_ids' => $result['acknowledged_ids'],
                'duplicate_count' => $result['duplicate_count'],
                'rejected' => $result['rejected'],
                'accepted_count' => $result['accepted_count'],
                'server_time' => $result['server_time']->toIso8601String(),
                'batch_id' => $result['batch_id'],
                'attendance' => new AttendanceResource($result['attendance']),
            ],
        ]);
    }
}
