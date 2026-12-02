<?php

use App\Modules\Payroll\Http\Controllers\EmployeeSalaryStatementController;
use App\Modules\Payroll\Http\Controllers\HrPayrollPeriodController;
use App\Modules\Payroll\Http\Controllers\HrSalaryStatementController;
use App\Modules\Payroll\Http\Controllers\SalaryStatementPdfController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'password.changed'])->group(function (): void {
    Route::get('salary-statements', [EmployeeSalaryStatementController::class, 'index']);
    Route::get('salary-statements/{id}', [EmployeeSalaryStatementController::class, 'show'])->whereNumber('id');
    Route::get('salary-statements/{id}/pdf', [EmployeeSalaryStatementController::class, 'pdf'])->whereNumber('id');
});

Route::get('salary-statements/{id}/pdf/download', [SalaryStatementPdfController::class, 'download'])
    ->name('salary-statements.pdf.download')
    ->middleware('signed')
    ->whereNumber('id');

Route::middleware(['auth:sanctum', 'password.changed', 'hr.role'])->prefix('hr')->group(function (): void {
    Route::get('payroll-periods', [HrPayrollPeriodController::class, 'index']);
    Route::post('payroll-periods', [HrPayrollPeriodController::class, 'store']);
    Route::post('payroll-periods/{id}/generate', [HrPayrollPeriodController::class, 'generate'])->whereNumber('id');
    Route::get('payroll-periods/{id}/statements', [HrPayrollPeriodController::class, 'statements'])->whereNumber('id');
    Route::post('payroll-periods/{id}/approve', [HrPayrollPeriodController::class, 'approve'])->whereNumber('id');
    Route::post('payroll-periods/{id}/publish', [HrPayrollPeriodController::class, 'publish'])->whereNumber('id');
    Route::post('salary-statements/{id}/review', [HrSalaryStatementController::class, 'review'])->whereNumber('id');
    Route::post('salary-statements/{id}/adjustments', [HrSalaryStatementController::class, 'adjust'])->whereNumber('id');
    Route::post('salary-statements/{id}/supersede', [HrSalaryStatementController::class, 'supersede'])->whereNumber('id');
    Route::post('salary-statements/{id}/publish', [HrSalaryStatementController::class, 'publish'])->whereNumber('id');
});
