<?php

namespace App\Modules\Leave\Infrastructure\Services;

use App\Modules\Leave\Contracts\ApprovedOvertimeDirectory;
use App\Modules\Leave\Contracts\Data\ApprovedOvertime;
use App\Modules\Leave\Infrastructure\Models\AdministrativeRequest;

final class EloquentApprovedOvertimeDirectory implements ApprovedOvertimeDirectory
{
    public function approvedOvertimeFor(int $employeeId, string $fromDate, string $toDate): array
    {
        return AdministrativeRequest::query()
            ->where('employee_id', $employeeId)
            ->where('request_type', AdministrativeRequest::TYPE_LEMBUR)
            ->where('status', AdministrativeRequest::STATUS_APPROVED)
            ->whereBetween('overtime_date', [$fromDate, $toDate])
            ->orderBy('overtime_date')
            ->orderBy('id')
            ->get()
            ->map(fn (AdministrativeRequest $request): ApprovedOvertime => new ApprovedOvertime(
                $request->id,
                $request->overtime_date->toDateString(),
                (float) $request->overtime_hours,
            ))
            ->all();
    }
}
