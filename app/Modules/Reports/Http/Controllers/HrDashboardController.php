<?php

namespace App\Modules\Reports\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Reports\Application\Summary\BuildDashboardSummary;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\Request;

final class HrDashboardController extends Controller
{
    public function __construct(private readonly BuildDashboardSummary $summary) {}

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
}
