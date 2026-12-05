<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Application\ApprovalQueue\BuildApprovalQueue;
use App\Modules\Reports\Application\Summary\BuildDashboardSummary;
use App\Modules\Reports\Application\Trend\BuildAttendanceTrend;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;

final class HrDashboardController extends Controller
{
    public function __construct(
        private readonly BuildDashboardSummary $summary,
        private readonly BuildAttendanceTrend $trend,
        private readonly BuildApprovalQueue $queue,
    ) {}

    public function summary(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
        ]);

        return ApiResponse::success($this->summary->execute(
            isset($validated['division_id']) ? (int) $validated['division_id'] : null,
            $validated['date'] ?? null,
        ));
    }

    public function attendanceTrend(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
        ]);

        return ApiResponse::success($this->trend->execute(
            isset($validated['division_id']) ? (int) $validated['division_id'] : null,
            $validated['from'] ?? null,
            $validated['to'] ?? null,
        ));
    }

    public function approvalQueue(Request $request): ApiResponse
    {
        $validated = $request->validate([
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
        ]);

        return ApiResponse::success($this->queue->execute(
            isset($validated['division_id']) ? (int) $validated['division_id'] : null,
        ));
    }
}
