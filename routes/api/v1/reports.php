<?php

use App\Modules\Reports\Http\Controllers\HrDashboardController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'password.changed', 'hr.role'])
    ->prefix('hr/dashboard')
    ->group(function (): void {
        Route::get('summary', [HrDashboardController::class, 'summary']);
        Route::get('attendance-trend', [HrDashboardController::class, 'attendanceTrend']);
        Route::get('approval-queue', [HrDashboardController::class, 'approvalQueue']);
    });
