<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use App\Support\BusinessTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SalesReportController extends Controller
{
    public function __invoke(Request $request, ReportService $reports): JsonResponse
    {
        $user = $request->user();
        $admin = $user->isAdmin();
        $validated = $request->validate([
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
            'employee_id' => $admin ? ['nullable', 'integer', 'exists:users,id'] : ['prohibited'],
        ]);

        $today = BusinessTime::today();
        $from = $validated['from'] ?? $today;
        $to = $validated['to'] ?? $today;
        $creatorId = $admin ? ($validated['employee_id'] ?? null) : $user->id;

        return response()->json([
            'data' => $reports->salesSummary($from, $to, $creatorId),
        ]);
    }
}
