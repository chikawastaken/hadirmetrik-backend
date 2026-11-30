<?php

use App\Modules\Payroll\Http\Controllers\EmployeeSalaryStatementController;
use App\Modules\Payroll\Http\Controllers\HrPayrollPeriodController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'password.changed'])->group(function (): void {
    Route::get('salary-statements', [EmployeeSalaryStatementController::class, 'index']);
    Route::get('salary-statements/{id}', [EmployeeSalaryStatementController::class, 'show'])->whereNumber('id');
});

Route::middleware(['auth:sanctum', 'password.changed', 'hr.role'])->prefix('hr')->group(function (): void {
    Route::get('payroll-periods', [HrPayrollPeriodController::class, 'index']);
    Route::post('payroll-periods', [HrPayrollPeriodController::class, 'store']);
    Route::post('payroll-periods/{id}/generate', [HrPayrollPeriodController::class, 'generate'])->whereNumber('id');
    Route::get('payroll-periods/{id}/statements', [HrPayrollPeriodController::class, 'statements'])->whereNumber('id');
});
